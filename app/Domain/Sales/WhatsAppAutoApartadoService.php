<?php

namespace App\Domain\Sales;

use App\Domain\Business\StoreContext;
use App\Http\Controllers\Api\V1\ReservationSettingsController;
use App\Models\BusinessProfile;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SalesOrder;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class WhatsAppAutoApartadoService
{
    public function __construct(
        private WhatsAppTemplateDispatcher $dispatcher,
        private WhatsAppInboxService $inbox,
        private BasketService $baskets,
    ) {}

    public function isEnabled(int $storeId): bool
    {
        $automations = $this->dispatcher->getAutomations($storeId);

        return (bool) ($automations['rules']['auto_apartado']['enabled'] ?? false);
    }

    /**
     * Parses an inbound WhatsApp message for an auto-apartado command:
     *  - Interactive reply: AUTO_ADD:{variantId}:{qty}
     *  - Short product code: K-42, K42, #42, P-42, COD 42 (with optional variant text + qty like "K-42 M x2")
     *  - Exact SKU or barcode: BRZ-01, VESTIDO-M (must contain at least one letter or hyphen, min 3 chars)
     *
     * @return array{kind: 'variant_id'|'product_id'|'sku', value: int|string, qualifier: string, quantity: int}|null
     */
    public static function parseInboundCommand(array $msg): ?array
    {
        $type = (string) ($msg['type'] ?? '');

        if ($type === 'interactive') {
            $replyId = (string) ($msg['interactive']['button_reply']['id'] ?? $msg['interactive']['list_reply']['id'] ?? '');
            if (preg_match('/^AUTO_ADD:(\d+):(\d+)$/', $replyId, $m)) {
                return [
                    'kind' => 'variant_id',
                    'value' => (int) $m[1],
                    'qualifier' => '',
                    'quantity' => max(1, min(20, (int) $m[2])),
                ];
            }

            return null;
        }

        if ($type !== 'text') {
            return null;
        }

        $raw = trim((string) ($msg['text']['body'] ?? ''));
        if ($raw === '' || mb_strlen($raw) > 120) {
            return null;
        }

        // Normalize whitespace
        $clean = preg_replace('/\s+/u', ' ', $raw) ?? $raw;

        // Strip common polite lead-ins (e.g. "Quiero K-42 M", "Apártame BRZ-01")
        $clean = preg_replace(
            '/^(?:hola[,!.\s]+)?(?:por\s+favor[,.\s]+|porfa[,.\s]+)?(?:quiero|ap[aá]rtame|aparta|agr[eé]game|agrega|dame|ponme|me\s+interesa|rese[rv]a(?:me)?)\s+/iu',
            '',
            $clean
        ) ?? $clean;
        $clean = trim($clean, " \t\n\r\0\x0B.,!?");
        if ($clean === '') {
            return null;
        }

        // Strip common bullet prefixes (•, -, *) from public catalog "Mi lista" lines
        $clean = preg_replace('/^[•·\-\*]\s+/u', '', $clean) ?? $clean;

        // Strip trailing estimated price tags like "(US$ 30.00)" or "($45.00)"
        $clean = preg_replace('/\s*\((?:US\$|\$|RD\$|DOP)?\s*[\d.,]+\)\s*$/iu', '', $clean) ?? $clean;

        // Extract optional quantity suffix: "x2", "×2", "x 2", "*2", "cant 2", "cantidad 2"
        $qty = 1;
        if (preg_match('/(?:^|\s)(?:x|×|\*|cant(?:idad)?\.?)\s*(\d{1,2})\s*$/iu', $clean, $qm)) {
            $qty = max(1, min(20, (int) $qm[1]));
            $clean = trim(substr($clean, 0, -strlen($qm[0])));
        }

        // Handle public catalog bullet format: "K-390 Product Name · Talla Blanco / Unitalla"
        if (preg_match('/^K-(\d{1,7})\b(.*)$/iu', $clean, $cm)) {
            $rest = trim((string) ($cm[2] ?? ''));
            $qualifier = '';
            if (preg_match('/·\s*Talla\s+(.+)$/iu', $rest, $tm)) {
                $qualifier = trim($tm[1]);
            } elseif (preg_match('/^([A-Za-z0-9\/ ]{1,20})$/u', $rest) && $rest !== '') {
                $qualifier = trim($rest);
            }

            return [
                'kind' => 'product_id',
                'value' => (int) $cm[1],
                'qualifier' => $qualifier,
                'quantity' => $qty,
            ];
        }

        // Pattern A: explicit short product code (K-42, K42, #42, P-42, COD 42, CODIGO 42)
        if (preg_match('/^(?:(?:K|P|COD(?:IGO|IGO)?|C[ÓO]DIGO)[-\s#]?|#)(\d{1,7})(?:\s+(.*))?$/iu', $clean, $pm)) {
            return [
                'kind' => 'product_id',
                'value' => (int) $pm[1],
                'qualifier' => trim((string) ($pm[2] ?? '')),
                'quantity' => $qty,
            ];
        }

        // Pattern B: explicit SKU / barcode token (first token >= 3 chars, must contain at least one letter or hyphen)
        $parts = preg_split('/\s+/u', $clean, 2);
        $token = trim((string) ($parts[0] ?? ''), ".,!?#");
        $rest = trim((string) ($parts[1] ?? ''));
        if (
            strlen($token) >= 3
            && strlen($token) <= 64
            && preg_match('/^[A-Za-z0-9._\/-]+$/', $token)
            && preg_match('/[A-Za-z-]/', $token)
        ) {
            return [
                'kind' => 'sku',
                'value' => $token,
                'qualifier' => $rest,
                'quantity' => $qty,
            ];
        }

        return null;
    }

    /**
     * Handles a newly recorded inbound WhatsApp message if auto-apartado is enabled for $storeId.
     *
     * @param  array{inserted: bool, conversation_id: int, wa_phone: string, profile_name: ?string, message_id: ?int}  $recorded
     */
    public function handleInbound(int $storeId, array $msg, array $recorded): void
    {
        if (! ($recorded['inserted'] ?? false)) {
            return;
        }
        if (! $this->isEnabled($storeId)) {
            return;
        }

        // Support multi-code messages from Public Catalog cart (including Aleixa-style "Mi lista" bullets)
        if (($msg['type'] ?? '') === 'text') {
            $rawText = trim((string) ($msg['text']['body'] ?? ''));
            if (preg_match('/[,\n;]/', $rawText)) {
                $lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $rawText) ?: [])));
                $bulletSegments = [];
                foreach ($lines as $line) {
                    if (preg_match('/^[•·\-\*]\s*K-\d+/iu', $line)) {
                        $bulletSegments[] = $line;
                    }
                }
                if (count($bulletSegments) >= 1 && count($bulletSegments) <= 15) {
                    foreach ($bulletSegments as $idx => $seg) {
                        $subMsg = $msg;
                        $subMsg['id'] = (string) ($msg['id'] ?? 'list').':'.$idx;
                        $subMsg['text'] = ['body' => $seg];
                        $this->handleSingleCommand($storeId, $subMsg, $recorded);
                    }

                    return;
                }

                $segments = array_values(array_filter(array_map('trim', preg_split('/[,\n;]+/', $rawText) ?: [])));
                if (count($segments) >= 2 && count($segments) <= 10) {
                    $parsedMulti = array_values(array_filter(array_map(
                        fn ($seg) => self::parseInboundCommand(['type' => 'text', 'text' => ['body' => $seg]]),
                        $segments
                    )));
                    if (count($parsedMulti) >= 2) {
                        foreach ($segments as $idx => $seg) {
                            $subMsg = $msg;
                            $subMsg['id'] = (string) ($msg['id'] ?? 'multi').':'.$idx;
                            $subMsg['text'] = ['body' => $seg];
                            $this->handleSingleCommand($storeId, $subMsg, $recorded);
                        }

                        return;
                    }
                }
            }
        }

        $this->handleSingleCommand($storeId, $msg, $recorded);
    }

    private function handleSingleCommand(int $storeId, array $msg, array $recorded): void
    {
        $cmd = self::parseInboundCommand($msg);
        if (! $cmd) {
            return;
        }

        $store = Store::whereKey($storeId)->where('is_active', true)->first();
        if (! $store) {
            return;
        }

        $warehouse = Warehouse::where('store_id', $storeId)->where('is_active', true)->orderBy('id')->first();
        if (! $warehouse) {
            return;
        }

        $conversationId = (int) $recorded['conversation_id'];
        $waPhone = (string) $recorded['wa_phone'];
        $profileName = $recorded['profile_name'] ?? null;
        $providerMsgId = (string) ($msg['id'] ?? Str::uuid()->toString());
        $qty = $cmd['quantity'];

        // Resolve candidate product / variant strictly scoped to $storeId
        $resolvedVariant = null;
        $product = null;

        if ($cmd['kind'] === 'variant_id') {
            $resolvedVariant = ProductVariant::with(['product', 'attributeValues.attribute'])
                ->where('id', (int) $cmd['value'])
                ->where('is_active', true)
                ->whereHas('product', fn ($q) => $q->where('store_id', $storeId)->where('status', 'active'))
                ->first();
            if (! $resolvedVariant) {
                $this->inbox->sendAutomatedReply($storeId, $conversationId, $waPhone, 'Esa opción ya no está disponible en el catálogo.');

                return;
            }
            $product = $resolvedVariant->product;
        } elseif ($cmd['kind'] === 'product_id') {
            $product = Product::where('store_id', $storeId)
                ->where('status', 'active')
                ->where('id', (int) $cmd['value'])
                ->first();
            if (! $product) {
                $this->inbox->sendAutomatedReply(
                    $storeId,
                    $conversationId,
                    $waPhone,
                    'No encontré el código K-'.$cmd['value'].' en el catálogo activo. Verifica el número e inténtalo de nuevo.'
                );

                return;
            }
        } elseif ($cmd['kind'] === 'sku') {
            $needle = mb_strtolower((string) $cmd['value']);
            $resolvedVariant = ProductVariant::with(['product', 'attributeValues.attribute'])
                ->where('is_active', true)
                ->whereHas('product', fn ($q) => $q->where('store_id', $storeId)->where('status', 'active'))
                ->where(function ($q) use ($needle) {
                    $q->whereRaw('LOWER(sku) = ?', [$needle])
                        ->orWhereRaw('LOWER(barcode) = ?', [$needle]);
                })
                ->first();
            if (! $resolvedVariant) {
                // Silent ignore for arbitrary words (e.g. "Hola", "Gracias", "Brazalete")
                return;
            }
            $product = $resolvedVariant->product;
        }

        if (! $product) {
            return;
        }

        // If matched by product_id, resolve which variant to add (or ask interactively)
        if (! $resolvedVariant) {
            $variants = ProductVariant::with(['attributeValues.attribute'])
                ->where('product_id', $product->id)
                ->where('is_active', true)
                ->orderBy('id')
                ->get();

            if ($variants->isEmpty()) {
                $this->inbox->sendAutomatedReply($storeId, $conversationId, $waPhone, "Lo siento, *{$product->name}* no tiene variantes activas en este momento.");

                return;
            }

            $stockMap = $this->availableStockMap($warehouse->id, $variants, (bool) $product->track_stock);

            // Narrow by qualifier if customer typed e.g. "K-42 M" or "K-42 Rojo"
            if ($cmd['qualifier'] !== '') {
                $qNorm = $this->normalizeText($cmd['qualifier']);
                $matched = $variants->filter(function (ProductVariant $v) use ($qNorm) {
                    $label = $this->normalizeText($this->variantLabel($v));
                    $sku = $this->normalizeText($v->sku);

                    return $label === $qNorm
                        || str_contains($label, $qNorm)
                        || $sku === $qNorm
                        || $v->attributeValues->contains(fn ($av) => $this->normalizeText($av->value) === $qNorm);
                })->values();

                if ($matched->count() === 1) {
                    $resolvedVariant = $matched->first();
                } elseif ($matched->count() > 1) {
                    $variants = $matched;
                }
            }

            if (! $resolvedVariant) {
                $inStock = $variants->filter(fn (ProductVariant $v) => $stockMap[$v->id] >= $qty)->values();

                if ($inStock->isEmpty()) {
                    $this->inbox->sendAutomatedReply(
                        $storeId,
                        $conversationId,
                        $waPhone,
                        "Lo siento, *{$product->name}* (K-{$product->id}) se acaba de agotar 😔."
                    );

                    return;
                }

                if ($inStock->count() === 1) {
                    $resolvedVariant = $inStock->first();
                } else {
                    $this->sendVariantPicker($storeId, $conversationId, $waPhone, $product, $inStock, $qty);

                    return;
                }
            }
        }

        // Check stock before touching the basket
        $avail = $this->availableStockMap($warehouse->id, collect([$resolvedVariant]), (bool) $product->track_stock)[$resolvedVariant->id] ?? 0;
        if ($product->track_stock && $avail < $qty) {
            $label = $this->variantLabel($resolvedVariant);
            $variantText = $label !== '' ? " ({$label})" : '';
            $otherInStock = ProductVariant::with(['attributeValues.attribute'])
                ->where('product_id', $product->id)
                ->where('is_active', true)
                ->where('id', '!=', $resolvedVariant->id)
                ->get();
            $otherMap = $this->availableStockMap($warehouse->id, $otherInStock, true);
            $alts = $otherInStock->filter(fn ($v) => ($otherMap[$v->id] ?? 0) >= 1)->values();

            if ($alts->isNotEmpty()) {
                $this->sendVariantPicker(
                    $storeId,
                    $conversationId,
                    $waPhone,
                    $product,
                    $alts,
                    1,
                    "Lo siento, *{$product->name}*{$variantText} ya se agotó. Estas opciones aún están disponibles:"
                );
            } else {
                $this->inbox->sendAutomatedReply(
                    $storeId,
                    $conversationId,
                    $waPhone,
                    "Lo siento, *{$product->name}*{$variantText} se acaba de agotar 😔."
                );
            }

            return;
        }

        // Reserve inside the customer's open Apartado (creating customer & apartado if needed)
        $actor = $this->resolveStoreActor($storeId);
        if (! $actor) {
            return;
        }

        $customer = $this->findOrCreateCustomer($storeId, $conversationId, $waPhone, $profileName);

        // Option 1: Untrusted/new customer -> create pending deposit request WITHOUT locking stock!
        $depositPolicy = ReservationSettingsController::depositPolicy();
        $isTrusted = (bool) ($customer->allow_reservation_without_deposit ?? false);
        if ($depositPolicy['require_deposit_for_new'] && ! $isTrusted && Schema::hasTable('whatsapp_reservation_requests')) {
            $unitPriceFloat = (float) $resolvedVariant->sale_price;
            $lineTotalFloat = round($unitPriceFloat * $qty, 2);
            $policyVal = (float) $depositPolicy['deposit_value'];
            $requiredDeposit = $depositPolicy['deposit_mode'] === 'percent'
                ? round($lineTotalFloat * ($policyVal / 100), 2)
                : min($lineTotalFloat, $policyVal);
            $currencyCode = BusinessProfile::current()->default_currency ?: 'USD';
            $currencyPrefix = $currencyCode === 'USD' ? 'US$' : $currencyCode;
            $vLabel = $this->variantLabel($resolvedVariant);

            DB::table('whatsapp_reservation_requests')->insert([
                'store_id' => $storeId,
                'customer_id' => $customer->id,
                'conversation_id' => $conversationId,
                'wa_phone' => $waPhone,
                'customer_name' => $customer->full_name,
                'product_id' => $product->id,
                'variant_id' => $resolvedVariant->id,
                'product_name' => $product->name,
                'variant_label' => $vLabel !== '' ? $vLabel : null,
                'quantity' => $qty,
                'unit_price' => number_format($unitPriceFloat, 4, '.', ''),
                'line_total' => number_format($lineTotalFloat, 4, '.', ''),
                'required_deposit' => number_format($requiredDeposit, 4, '.', ''),
                'currency' => $currencyCode,
                'status' => 'pending_deposit',
                'provider_message_id' => $providerMsgId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if (Schema::hasColumn('whatsapp_conversations', 'crm_stage')) {
                DB::table('whatsapp_conversations')
                    ->where('id', $conversationId)
                    ->where('crm_stage', 'new')
                    ->update(['crm_stage' => 'quoting', 'updated_at' => now()]);
            }

            $itemTitle = $product->name.($vLabel !== '' ? " ({$vLabel})" : '');
            $pendingReply = "⏳ *Tu solicitud está pendiente de depósito.*\n"
                ."• {$itemTitle} × {$qty} — {$currencyPrefix} ".number_format($lineTotalFloat, 2, '.', ',')."\n\n"
                ."💳 Para confirmar tu apartado, deposita *{$currencyPrefix} ".number_format($requiredDeposit, 2, '.', ',')."*.\n"
                ."⚠️ Los artículos siguen disponibles para otras clientas hasta que confirmemos tu pago.\n\n"
                .$depositPolicy['deposit_instructions'];

            $this->inbox->sendAutomatedReply($storeId, $conversationId, $waPhone, $pendingReply);

            return;
        }

        $context = new StoreContext;
        $context->useStore($store);

        try {
            $order = $this->findOrCreateOpenBasket($context, $storeId, $warehouse->id, $customer->id, $actor, $providerMsgId);
            $updated = $this->addVariantToBasket($context, $order, $resolvedVariant->id, $qty, $actor, $providerMsgId);
        } catch (HttpExceptionInterface $e) {
            $msgText = $e->getMessage() ?: 'No se pudo reservar el artículo en este momento.';
            $this->inbox->sendAutomatedReply($storeId, $conversationId, $waPhone, "No pudimos agregar *{$product->name}*: {$msgText}");

            return;
        } catch (\Throwable) {
            $this->inbox->sendAutomatedReply($storeId, $conversationId, $waPhone, "Ocurrió un inconveniente al apartar *{$product->name}*. Nuestro equipo revisará tu mensaje enseguida.");

            return;
        }

        $currency = ($updated['currency'] ?? 'USD') === 'USD' ? 'US$' : (string) ($updated['currency'] ?? 'USD');
        $unitPrice = number_format((float) $resolvedVariant->sale_price, 2, '.', ',');
        $grandTotal = number_format((float) ($updated['grand_total'] ?? 0), 2, '.', ',');
        $basketNo = $updated['basket_number'] ?: ('#'.$updated['id']);
        $vLabel = $this->variantLabel($resolvedVariant);
        $itemTitle = $product->name.($vLabel !== '' ? " ({$vLabel})" : '');

        $confirm = "✅ ¡Listo! Agregado a tu *Apartado #{$basketNo}*:\n"
            ."• {$itemTitle} × {$qty} — {$currency} {$unitPrice}\n\n"
            ."🧾 Total de tu apartado: *{$currency} {$grandTotal}*\n"
            .'Si deseas agregar otra prenda, solo envía su código.';

        $this->inbox->sendAutomatedReply($storeId, $conversationId, $waPhone, $confirm);

        // Auto-advance CRM pipeline stage to 'reserved' when an item is auto-added
        if (\Illuminate\Support\Facades\Schema::hasColumn('whatsapp_conversations', 'crm_stage')) {
            DB::table('whatsapp_conversations')
                ->where('id', $conversationId)
                ->whereIn('crm_stage', ['new', 'quoting'])
                ->update(['crm_stage' => 'reserved', 'updated_at' => now()]);
        }
    }

    /**
     * @param  Collection<int, ProductVariant>  $variants
     * @return array<int, float>
     */
    private function availableStockMap(int $warehouseId, Collection $variants, bool $trackStock): array
    {
        $map = [];
        if (! $trackStock) {
            foreach ($variants as $v) {
                $map[$v->id] = 999999.0;
            }

            return $map;
        }

        $rows = DB::table('stock_balances')
            ->where('warehouse_id', $warehouseId)
            ->whereIn('variant_id', $variants->pluck('id')->all())
            ->get(['variant_id', 'on_hand', 'reserved'])
            ->keyBy('variant_id');

        foreach ($variants as $v) {
            $b = $rows->get($v->id);
            $avail = $b ? (float) bcsub((string) $b->on_hand, (string) $b->reserved, 4) : 0.0;
            $map[$v->id] = max(0.0, $avail);
        }

        return $map;
    }

    private function sendVariantPicker(
        int $storeId,
        int $conversationId,
        string $waPhone,
        Product $product,
        Collection $variants,
        int $qty,
        ?string $customIntro = null,
    ): void {
        $currency = 'US$';
        $intro = $customIntro ?: "✨ *{$product->name}* (Código K-{$product->id})\nElige la opción que deseas apartar:";
        $limited = $variants->take(10)->values();

        if ($limited->count() <= 3) {
            $buttons = [];
            foreach ($limited as $v) {
                $label = $this->variantLabel($v) ?: $v->sku;
                $buttons[] = [
                    'type' => 'reply',
                    'reply' => [
                        'id' => "AUTO_ADD:{$v->id}:{$qty}",
                        'title' => Str::limit($label, 20, ''),
                    ],
                ];
            }
            $interactive = [
                'type' => 'button',
                'body' => ['text' => $intro],
                'action' => ['buttons' => $buttons],
            ];
        } else {
            $rows = [];
            foreach ($limited as $v) {
                $label = $this->variantLabel($v) ?: $v->sku;
                $price = number_format((float) $v->sale_price, 2, '.', ',');
                $rows[] = [
                    'id' => "AUTO_ADD:{$v->id}:{$qty}",
                    'title' => Str::limit($label, 24, ''),
                    'description' => "{$currency} {$price}",
                ];
            }
            $interactive = [
                'type' => 'list',
                'body' => ['text' => $intro],
                'action' => [
                    'button' => 'Elegir opción',
                    'sections' => [[
                        'title' => 'Disponibles',
                        'rows' => $rows,
                    ]],
                ],
            ];
        }

        $fallbackSummary = $intro."\n".$limited->map(fn ($v) => '• '.($this->variantLabel($v) ?: $v->sku))->implode("\n");
        $this->inbox->sendAutomatedReply($storeId, $conversationId, $waPhone, $fallbackSummary, $interactive);
    }

    private function findOrCreateCustomer(int $storeId, int $conversationId, string $waPhone, ?string $profileName): Customer
    {
        $convCustId = DB::table('whatsapp_conversations')->where('id', $conversationId)->value('customer_id');
        if ($convCustId) {
            $existing = Customer::where('store_id', $storeId)->where('status', 'active')->find($convCustId);
            if ($existing) {
                return $existing;
            }
        }

        $digits = ltrim($waPhone, '+');
        $last10 = strlen($digits) >= 10 ? substr($digits, -10) : $digits;
        $candidates = Customer::where('store_id', $storeId)
            ->where('status', 'active')
            ->whereNotNull('phone')
            ->where('phone', 'like', '%'.substr($last10, -4).'%')
            ->get();
        foreach ($candidates as $cust) {
            $cDigits = preg_replace('/\D+/', '', (string) $cust->phone);
            if ($cDigits === $digits || (strlen($last10) === 10 && strlen($cDigits) >= 10 && substr($cDigits, -10) === $last10)) {
                DB::table('whatsapp_conversations')->where('id', $conversationId)->update(['customer_id' => $cust->id, 'updated_at' => now()]);

                return $cust;
            }
        }

        $name = trim((string) ($profileName ?: ''));
        if ($name === '') {
            $name = 'Cliente '.$waPhone;
        }

        $customer = Customer::create([
            'store_id' => $storeId,
            'full_name' => Str::limit($name, 120, ''),
            'phone' => $waPhone,
            'status' => 'active',
        ]);

        DB::table('whatsapp_conversations')->where('id', $conversationId)->update([
            'customer_id' => $customer->id,
            'updated_at' => now(),
        ]);

        return $customer;
    }

    private function resolveStoreActor(int $storeId): ?User
    {
        $userIds = DB::table('store_user')->where('store_id', $storeId)->orderBy('user_id')->pluck('user_id');
        foreach ($userIds as $uid) {
            $u = User::find($uid);
            if ($u && $u->is_active && $u->permits('sales.create')) {
                return $u;
            }
        }

        return User::where('is_active', true)->orderBy('id')->first();
    }

    private function findOrCreateOpenBasket(
        StoreContext $context,
        int $storeId,
        int $warehouseId,
        int $customerId,
        User $actor,
        string $providerMsgId,
    ): SalesOrder {
        $existing = SalesOrder::where('store_id', $storeId)
            ->where('customer_id', $customerId)
            ->where('order_kind', 'reservation')
            ->whereNull('closed_at')
            ->whereIn('status', ['draft', 'reserved'])
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('invoice_orders')->whereColumn('invoice_orders.order_id', 'orders.id'))
            ->orderByDesc('id')
            ->first();

        if ($existing) {
            return $existing;
        }

        $created = $this->baskets->create($context, [
            'request_key' => $this->deterministicUuid('wa-basket-create:'.$storeId.':'.$providerMsgId),
            'customer_id' => $customerId,
            'warehouse_id' => $warehouseId,
        ], $actor);

        return SalesOrder::where('store_id', $storeId)->findOrFail($created['order']['id']);
    }

    private function addVariantToBasket(
        StoreContext $context,
        SalesOrder $order,
        int $variantId,
        int $qty,
        User $actor,
        string $providerMsgId,
        ?string $shippingOverride = null,
    ): array {
        $order->refresh();
        $existingItems = $order->items()->orderBy('id')->get();
        $lines = [];
        $found = false;

        foreach ($existingItems as $item) {
            $q = (string) $item->quantity;
            if ((int) $item->variant_id === $variantId) {
                $q = bcadd($q, (string) $qty, 4);
                $found = true;
            }
            $lines[] = [
                'id' => (int) $item->id,
                'variant_id' => (int) $item->variant_id,
                'quantity' => $q,
            ];
        }

        if (! $found) {
            $lines[] = [
                'variant_id' => $variantId,
                'quantity' => (string) $qty,
            ];
        }

        $baseInput = [
            'version' => (int) $order->lock_version,
            'lines' => $lines,
            'shipping' => $shippingOverride !== null ? $shippingOverride : (string) $order->shipping_total,
            'discount' => (string) $order->discount_total,
        ];

        $preview = $this->baskets->preview($context, $order->id, $baseInput, $actor);

        $saved = $this->baskets->save($context, $order->id, [
            ...$baseInput,
            'request_key' => $this->deterministicUuid('wa-basket-save:'.$order->id.':'.$providerMsgId),
            'quote_hash' => $preview['quote_hash'],
        ], $actor);

        return $saved['order'];
    }

    private function variantLabel(ProductVariant $v): string
    {
        if (! $v->relationLoaded('attributeValues') || $v->attributeValues->isEmpty()) {
            return '';
        }

        return $v->attributeValues
            ->map(fn ($av) => trim((string) $av->value))
            ->filter()
            ->implode(' / ');
    }

    private function normalizeText(string $s): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s) ?? $s));
    }

    /**
     * Lists pending deposit reservation requests for $storeId with live stock availability.
     */
    public function listPendingRequests(int $storeId, ?int $conversationId = null): array
    {
        if (! Schema::hasTable('whatsapp_reservation_requests')) {
            return [];
        }

        $q = DB::table('whatsapp_reservation_requests as r')
            ->leftJoin('customers as c', 'c.id', '=', 'r.customer_id')
            ->where('r.store_id', $storeId)
            ->where('r.status', 'pending_deposit')
            ->orderByDesc('r.id')
            ->limit(100);

        if ($conversationId !== null) {
            $q->where('r.conversation_id', $conversationId);
        }

        $rows = $q->get([
            'r.*',
            'c.allow_reservation_without_deposit',
        ]);

        $warehouse = Warehouse::where('store_id', $storeId)->where('is_active', true)->orderBy('id')->first();
        $variantIds = $rows->pluck('variant_id')->unique()->values()->all();
        $stockRows = ($warehouse && $variantIds)
            ? DB::table('stock_balances')->where('warehouse_id', $warehouse->id)->whereIn('variant_id', $variantIds)->get(['variant_id', 'on_hand', 'reserved'])->keyBy('variant_id')
            : collect();

        $productIds = $rows->pluck('product_id')->filter()->unique()->values()->all();
        $imagesByProduct = [];
        if ($productIds) {
            $storage = app(\App\Domain\Media\ObjectStorage::class);
            $productsWithImgs = Product::whereIn('id', $productIds)
                ->with(['images.asset.renditions'])
                ->get(['id']);
            foreach ($productsWithImgs as $prod) {
                $sortedImgs = $prod->images->sortBy(fn ($im) => [$im->is_primary ? 0 : 1, $im->sort_order, $im->id]);
                foreach ($sortedImgs as $im) {
                    $renditions = $im->asset?->renditions?->keyBy('rendition');
                    $r = $renditions?->get('card') ?: $renditions?->get('thumb') ?: $renditions?->get('detail');
                    if ($r) {
                        $imagesByProduct[(int) $prod->id] = $storage->url($r);
                        break;
                    }
                }
            }
        }

        return $rows->map(function ($r) use ($stockRows, $imagesByProduct) {
            $b = $stockRows->get($r->variant_id);
            $avail = $b ? max(0, (int) floor((float) bcsub((string) $b->on_hand, (string) $b->reserved, 4))) : 0;

            return [
                'id' => (int) $r->id,
                'customer_id' => $r->customer_id ? (int) $r->customer_id : null,
                'conversation_id' => $r->conversation_id ? (int) $r->conversation_id : null,
                'wa_phone' => $r->wa_phone,
                'customer_name' => $r->customer_name,
                'customer_trusted' => (bool) ($r->allow_reservation_without_deposit ?? false),
                'product_id' => (int) $r->product_id,
                'variant_id' => (int) $r->variant_id,
                'product_name' => $r->product_name,
                'variant_label' => $r->variant_label,
                'image_url' => $imagesByProduct[(int) $r->product_id] ?? null,
                'quantity' => (int) $r->quantity,
                'unit_price' => bcadd((string) $r->unit_price, '0', 2),
                'line_total' => bcadd((string) $r->line_total, '0', 2),
                'required_deposit' => bcadd((string) $r->required_deposit, '0', 2),
                'currency' => $r->currency ?: 'USD',
                'available_stock' => $avail,
                'in_stock' => $avail >= (int) $r->quantity,
                'created_at' => $r->created_at ? \Carbon\CarbonImmutable::parse($r->created_at, 'UTC')->toIso8601String() : null,
            ];
        })->all();
    }

    /**
     * Confirms a pending deposit request: re-verifies stock atomically via BasketService,
     * optionally records the deposit payment, optionally marks customer as trusted, and notifies via WhatsApp.
     */
    public function confirmPendingRequest(
        StoreContext $context,
        int $requestId,
        User $actor,
        ?string $depositAmount = null,
        string $paymentMethod = 'zelle',
        bool $markTrusted = false,
    ): array {
        $storeId = $context->store()->id;
        $req = DB::table('whatsapp_reservation_requests')
            ->where('store_id', $storeId)
            ->where('id', $requestId)
            ->first();
        abort_unless($req !== null, 404);
        abort_unless($req->status === 'pending_deposit', 409, 'Esta solicitud ya fue procesada.');

        $warehouse = Warehouse::where('store_id', $storeId)->where('is_active', true)->orderBy('id')->first();
        abort_unless($warehouse !== null, 409, 'No hay almacén activo en esta sucursal.');

        $variant = ProductVariant::with('product')->where('id', $req->variant_id)->where('is_active', true)->first();
        abort_unless($variant && $variant->product && $variant->product->status === 'active', 409, 'El artículo ya no está activo en el catálogo.');

        $avail = $this->availableStockMap($warehouse->id, collect([$variant]), (bool) $variant->product->track_stock)[$variant->id] ?? 0;
        if ($variant->product->track_stock && $avail < (int) $req->quantity) {
            DB::table('whatsapp_reservation_requests')->where('id', $req->id)->update([
                'status' => 'out_of_stock',
                'updated_at' => now(),
            ]);
            abort(409, 'Stock insuficiente: esta prenda ya fue apartada por otra clienta.');
        }

        $customer = $req->customer_id
            ? Customer::where('store_id', $storeId)->find($req->customer_id)
            : null;
        if (! $customer) {
            $customer = $this->findOrCreateCustomer($storeId, (int) $req->conversation_id, $req->wa_phone, $req->customer_name);
        }

        if ($markTrusted && ! $customer->allow_reservation_without_deposit) {
            $customer->allow_reservation_without_deposit = true;
            $customer->lock_version++;
            $customer->save();
        }

        $seed = 'confirm-req:'.$req->id;
        $order = $this->findOrCreateOpenBasket($context, $storeId, $warehouse->id, $customer->id, $actor, $seed);
        $updated = $this->addVariantToBasket($context, $order, (int) $req->variant_id, (int) $req->quantity, $actor, $seed);

        // Record deposit payment if store confirmed a deposit amount > 0
        $paidFloat = $depositAmount !== null ? (float) $depositAmount : 0.0;
        if ($paidFloat > 0) {
            $normalizedMethod = $paymentMethod === 'transfer' ? 'bank_transfer' : ($paymentMethod ?: 'zelle');
            try {
                app(SalesService::class)->change($context, (int) $updated['id'], 'payment', [
                    'request_key' => $this->deterministicUuid('confirm-req-pay:'.$req->id),
                    'version' => (int) $updated['lock_version'],
                    'amount' => number_format($paidFloat, 2, '.', ''),
                    'payment_method' => $normalizedMethod,
                ], $actor);
            } catch (\Throwable) {
                // Reservation already succeeded; payment can be adjusted manually if needed.
            }
        }

        DB::table('whatsapp_reservation_requests')->where('id', $req->id)->update([
            'status' => 'confirmed',
            'confirmed_order_id' => (int) $updated['id'],
            'confirmed_by_user_id' => $actor->id,
            'confirmed_at' => now(),
            'updated_at' => now(),
        ]);

        if ($req->conversation_id && Schema::hasColumn('whatsapp_conversations', 'crm_stage')) {
            DB::table('whatsapp_conversations')
                ->where('id', $req->conversation_id)
                ->whereIn('crm_stage', ['new', 'quoting'])
                ->update(['crm_stage' => 'reserved', 'updated_at' => now()]);
        }

        if ($req->conversation_id) {
            $currency = ($updated['currency'] ?? 'USD') === 'USD' ? 'US$' : (string) ($updated['currency'] ?? 'USD');
            $grandTotal = number_format((float) ($updated['grand_total'] ?? 0), 2, '.', ',');
            $basketNo = $updated['basket_number'] ?: ('#'.$updated['id']);
            $itemTitle = $req->product_name.($req->variant_label ? " ({$req->variant_label})" : '');
            $confirmMsg = "✅ *¡Depósito confirmado!* Tu artículo ya quedó reservado en tu *Apartado #{$basketNo}*:\n"
                ."• {$itemTitle} × {$req->quantity}\n\n"
                ."🧾 Total de tu apartado: *{$currency} {$grandTotal}*";
            $this->inbox->sendAutomatedReply($storeId, (int) $req->conversation_id, $req->wa_phone, $confirmMsg);
        }

        return [
            'request_id' => (int) $req->id,
            'order_id' => (int) $updated['id'],
            'basket_number' => $updated['basket_number'] ?: (string) $updated['id'],
        ];
    }

    /**
     * Converts a WhatsApp catalog message containing K-XXX lines directly into the customer's
     * active weekly Apartado (one click from the inbox).
     *
     * @return array{order_id: int, basket_number: string, customer_name: string, shipping_total: string, added: array<int, string>, skipped: array<int, string>}
     */
    public function createApartadoFromMessage(
        StoreContext $context,
        int $conversationId,
        int $messageId,
        User $actor,
        ?string $shipping = null,
    ): array {
        $storeId = $context->store()->id;
        $conv = DB::table('whatsapp_conversations')
            ->where('store_id', $storeId)
            ->where('id', $conversationId)
            ->first();
        abort_unless($conv !== null, 404, 'Conversación no encontrada.');

        $msgRow = DB::table('whatsapp_messages')
            ->where('conversation_id', $conversationId)
            ->where('id', $messageId)
            ->first();
        abort_unless($msgRow !== null, 404, 'Mensaje no encontrado.');

        $warehouse = Warehouse::where('store_id', $storeId)->where('is_active', true)->orderBy('id')->first();
        abort_unless($warehouse !== null, 409, 'No hay almacén activo en esta sucursal.');

        $rawBody = (string) ($msgRow->body ?? '');
        $lines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $rawBody) ?: [])));
        $parsedItems = [];
        foreach ($lines as $line) {
            if (! preg_match('/\bK-(\d+)\b/i', $line)) {
                continue;
            }
            $cmd = self::parseInboundCommand(['type' => 'text', 'text' => ['body' => $line]]);
            if ($cmd && $cmd['kind'] === 'product_id') {
                $parsedItems[] = $cmd;
            }
        }

        if (! $parsedItems) {
            // Fallback: extract bare K-XXX codes if message had unusual formatting
            preg_match_all('/\bK-(\d+)\b/i', $rawBody, $m);
            foreach (array_unique(array_map('intval', $m[1] ?? [])) as $pid) {
                $parsedItems[] = ['kind' => 'product_id', 'value' => $pid, 'qualifier' => '', 'quantity' => 1];
            }
        }
        abort_unless(count($parsedItems) > 0, 422, 'No se encontraron códigos K-XXX en este mensaje.');

        $customer = $this->findOrCreateCustomer($storeId, $conversationId, (string) $conv->wa_phone, $conv->profile_name ?: null);
        $seed = 'msg-apartado:'.$messageId;
        $orderModel = $this->findOrCreateOpenBasket($context, $storeId, $warehouse->id, $customer->id, $actor, $seed);
        $savedOrder = null;
        $shippingValue = $shipping !== null && is_numeric($shipping)
            ? number_format(max(0, (float) $shipping), 2, '.', '')
            : '10.00';

        $added = [];
        $skipped = [];

        foreach ($parsedItems as $idx => $cmd) {
            $product = Product::where('store_id', $storeId)
                ->with(['variants' => fn ($q) => $q->where('is_active', true)->orderBy('id'), 'variants.attributeValues'])
                ->find((int) $cmd['value']);
            if (! $product || $product->variants->isEmpty()) {
                $skipped[] = "K-{$cmd['value']} (no encontrado)";

                continue;
            }

            $stockMap = $this->availableStockMap($warehouse->id, $product->variants, (bool) $product->track_stock);
            $variant = null;
            $qNorm = $this->normalizeText((string) $cmd['qualifier']);
            if ($qNorm !== '') {
                $variant = $product->variants->first(function (ProductVariant $v) use ($qNorm) {
                    $lbl = $this->normalizeText($this->variantLabel($v));
                    $sku = $this->normalizeText((string) $v->sku);

                    return $lbl === $qNorm || $sku === $qNorm || ($lbl !== '' && str_contains($lbl, $qNorm));
                });
            }
            if (! $variant) {
                $variant = $product->variants->first(fn (ProductVariant $v) => ($stockMap[$v->id] ?? 0) >= 1)
                    ?: $product->variants->first();
            }

            $avail = $stockMap[$variant->id] ?? 0;
            $qty = max(1, min(20, (int) $cmd['quantity']));
            if ($product->track_stock && $avail < $qty) {
                $skipped[] = "K-{$product->id} {$product->name} (sin stock)";

                continue;
            }

            try {
                $savedOrder = $this->addVariantToBasket($context, $orderModel, $variant->id, $qty, $actor, "{$seed}:{$idx}", $shippingValue);
                $lbl = $this->variantLabel($variant);
                $added[] = "K-{$product->id} {$product->name}".($lbl ? " ({$lbl})" : '');
            } catch (\Throwable $e) {
                $skipped[] = "K-{$product->id} {$product->name} ({$e->getMessage()})";
            }
        }

        if ($added && Schema::hasColumn('whatsapp_conversations', 'crm_stage')) {
            DB::table('whatsapp_conversations')
                ->where('id', $conversationId)
                ->whereIn('crm_stage', ['new', 'quoting'])
                ->update(['crm_stage' => 'reserved', 'updated_at' => now()]);
        }

        $orderModel->refresh();

        return [
            'order_id' => (int) ($savedOrder['id'] ?? $orderModel->id),
            'basket_number' => (string) (($savedOrder['basket_number'] ?? null) ?: ($orderModel->basket_number ?: $orderModel->id)),
            'customer_name' => (string) $customer->name,
            'shipping_total' => number_format((float) ($savedOrder['shipping_total'] ?? $orderModel->shipping_total), 2, '.', ''),
            'added' => $added,
            'skipped' => $skipped,
        ];
    }

    /**
     * Confirms multiple pending deposit requests together in a single Apartado with one shipping fee,
     * one deposit payment, and one consolidated WhatsApp confirmation message.
     *
     * @param  array<int, int>  $requestIds
     * @return array{order_id: int, basket_number: string, shipping_total: string, confirmed: array<int, string>, skipped: array<int, string>}
     */
    public function confirmPendingRequestsBatch(
        StoreContext $context,
        int $conversationId,
        array $requestIds,
        User $actor,
        ?string $depositAmount = null,
        ?string $shipping = '10.00',
        string $paymentMethod = 'zelle',
        bool $markTrusted = false,
    ): array {
        $storeId = $context->store()->id;
        $ids = array_values(array_unique(array_filter(array_map('intval', $requestIds))));
        abort_unless(count($ids) > 0, 422, 'Selecciona al menos una solicitud para confirmar.');

        $rows = DB::table('whatsapp_reservation_requests')
            ->where('store_id', $storeId)
            ->where('conversation_id', $conversationId)
            ->whereIn('id', $ids)
            ->where('status', 'pending_deposit')
            ->orderBy('id')
            ->get();
        abort_unless($rows->isNotEmpty(), 409, 'No hay solicitudes pendientes válidas para confirmar.');

        $warehouse = Warehouse::where('store_id', $storeId)->where('is_active', true)->orderBy('id')->first();
        abort_unless($warehouse !== null, 409, 'No hay almacén activo en esta sucursal.');

        $first = $rows->first();
        $customer = $first->customer_id
            ? Customer::where('store_id', $storeId)->find($first->customer_id)
            : null;
        if (! $customer) {
            $customer = $this->findOrCreateCustomer($storeId, $conversationId, (string) $first->wa_phone, $first->customer_name);
        }

        if ($markTrusted && ! $customer->allow_reservation_without_deposit) {
            $customer->allow_reservation_without_deposit = true;
            $customer->lock_version++;
            $customer->save();
        }

        $seed = 'confirm-batch:'.$conversationId.':'.implode('-', $rows->pluck('id')->all());
        $orderModel = $this->findOrCreateOpenBasket($context, $storeId, $warehouse->id, $customer->id, $actor, $seed);
        $shippingValue = $shipping !== null && is_numeric($shipping)
            ? number_format(max(0, (float) $shipping), 2, '.', '')
            : '10.00';

        $confirmed = [];
        $skipped = [];
        $savedOrder = null;

        foreach ($rows as $req) {
            $variant = ProductVariant::with('product')->where('id', $req->variant_id)->where('is_active', true)->first();
            if (! $variant || ! $variant->product || $variant->product->status !== 'active') {
                $skipped[] = "{$req->product_name} (inactivo)";

                continue;
            }

            $avail = $this->availableStockMap($warehouse->id, collect([$variant]), (bool) $variant->product->track_stock)[$variant->id] ?? 0;
            if ($variant->product->track_stock && $avail < (int) $req->quantity) {
                DB::table('whatsapp_reservation_requests')->where('id', $req->id)->update([
                    'status' => 'out_of_stock',
                    'updated_at' => now(),
                ]);
                $skipped[] = "{$req->product_name} (sin stock)";

                continue;
            }

            try {
                $savedOrder = $this->addVariantToBasket($context, $orderModel, (int) $req->variant_id, (int) $req->quantity, $actor, "{$seed}:{$req->id}", $shippingValue);
                DB::table('whatsapp_reservation_requests')->where('id', $req->id)->update([
                    'status' => 'confirmed',
                    'confirmed_order_id' => (int) $savedOrder['id'],
                    'confirmed_by_user_id' => $actor->id,
                    'confirmed_at' => now(),
                    'updated_at' => now(),
                ]);
                $confirmed[] = $req->product_name.($req->variant_label ? " ({$req->variant_label})" : '')." × {$req->quantity}";
            } catch (\Throwable $e) {
                $skipped[] = "{$req->product_name} ({$e->getMessage()})";
            }
        }

        if ($confirmed && $savedOrder) {
            $paidFloat = $depositAmount !== null && is_numeric($depositAmount) ? (float) $depositAmount : 0.0;
            if ($paidFloat > 0) {
                $normalizedMethod = $paymentMethod === 'transfer' ? 'bank_transfer' : ($paymentMethod ?: 'zelle');
                try {
                    app(SalesService::class)->change($context, (int) $savedOrder['id'], 'payment', [
                        'request_key' => $this->deterministicUuid('confirm-batch-pay:'.$seed),
                        'version' => (int) $savedOrder['lock_version'],
                        'amount' => number_format($paidFloat, 2, '.', ''),
                        'payment_method' => $normalizedMethod,
                    ], $actor);
                } catch (\Throwable) {
                    // Payment can be adjusted manually if needed.
                }
            }

            if (Schema::hasColumn('whatsapp_conversations', 'crm_stage')) {
                DB::table('whatsapp_conversations')
                    ->where('id', $conversationId)
                    ->whereIn('crm_stage', ['new', 'quoting'])
                    ->update(['crm_stage' => 'reserved', 'updated_at' => now()]);
            }

            $currency = ($savedOrder['currency'] ?? 'USD') === 'USD' ? 'US$' : (string) ($savedOrder['currency'] ?? 'USD');
            $grandTotal = number_format((float) ($savedOrder['grand_total'] ?? 0), 2, '.', ',');
            $basketNo = $savedOrder['basket_number'] ?: ('#'.$savedOrder['id']);
            $bullets = implode("\n", array_map(fn ($line) => "• {$line}", $confirmed));
            $shipLine = (float) $shippingValue > 0 ? "\n🚚 Shipping: *{$currency} ".number_format((float) $shippingValue, 2, '.', ',').'*' : '';
            $confirmMsg = "✅ *¡Pedido confirmado!* Tus artículos ya quedaron reservados en tu *Apartado #{$basketNo}*:\n{$bullets}{$shipLine}\n\n🧾 Total de tu apartado: *{$currency} {$grandTotal}*";
            $this->inbox->sendAutomatedReply($storeId, $conversationId, (string) $first->wa_phone, $confirmMsg);
        }

        $orderModel->refresh();

        return [
            'order_id' => (int) ($savedOrder['id'] ?? $orderModel->id),
            'basket_number' => (string) (($savedOrder['basket_number'] ?? null) ?: ($orderModel->basket_number ?: $orderModel->id)),
            'shipping_total' => number_format((float) ($savedOrder['shipping_total'] ?? $orderModel->shipping_total), 2, '.', ''),
            'confirmed' => $confirmed,
            'skipped' => $skipped,
        ];
    }

    public function cancelPendingRequest(int $storeId, int $requestId): void
    {
        $updated = DB::table('whatsapp_reservation_requests')
            ->where('store_id', $storeId)
            ->where('id', $requestId)
            ->where('status', 'pending_deposit')
            ->update(['status' => 'cancelled', 'updated_at' => now()]);
        abort_unless($updated > 0, 404);
    }

    private function deterministicUuid(string $seed): string
    {
        $hex = md5($seed);

        return sprintf(
            '%s-%s-4%s-a%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 13, 3),
            substr($hex, 17, 3),
            substr($hex, 20, 12)
        );
    }
}
