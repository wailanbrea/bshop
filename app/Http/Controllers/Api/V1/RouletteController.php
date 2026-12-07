<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Business\AuditTrailService;
use App\Domain\Business\StoreContext;
use App\Domain\Inventory\StockLedger;
use App\Domain\Media\VariantPhoto;
use App\Domain\Sales\OperationalWeek;
use App\Domain\Sales\OrderInvoice;
use App\Domain\Sales\OrderSettlement;
use App\Domain\Sales\ReservationExpiry;
use App\Domain\Sales\SalesService;
use App\Http\Controllers\Controller;
use App\Models\BusinessProfile;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\RouletteDraw;
use App\Models\SalesOrder;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RouletteController extends Controller
{
    public function participants(Request $request, StoreContext $context)
    {
        $storeId = $context->store()->id;
        $mode = in_array($request->query('mode'), ['baskets', 'top_customers'], true)
            ? (string) $request->query('mode')
            : 'baskets';
        $period = in_array($request->query('period'), ['week', 'prev_week', 'month', 'year', 'custom', 'all'], true)
            ? (string) $request->query('period')
            : 'week';
        $basketFilter = in_array($request->query('basket_filter'), ['all', 'paid', 'pending'], true)
            ? (string) $request->query('basket_filter')
            : 'all';
        $limit = max(2, min(100, (int) $request->query('limit', $mode === 'top_customers' ? 15 : 60)));

        $tz = OperationalWeek::timezone();
        $currency = BusinessProfile::current()->default_currency ?: 'USD';
        $range = $this->resolveRange($period, $request, $tz);

        if ($mode === 'top_customers') {
            $participants = $this->topCustomerParticipants($storeId, $range, $limit, $currency);
        } else {
            $participants = $this->basketParticipants($storeId, $range, $basketFilter, $limit, $currency);
        }

        $totalAmount = '0.00';
        foreach ($participants as $p) {
            $totalAmount = bcadd($totalAmount, (string) ($p['amount'] ?? '0'), 2);
        }

        return response()->json([
            'data' => [
                'mode' => $mode,
                'period' => $period,
                'period_label' => $range['label'],
                'from' => $range['from'],
                'to' => $range['to'],
                'timezone' => $tz,
                'currency' => $currency,
                'participants' => $participants,
                'summary' => [
                    'total_participants' => count($participants),
                    'total_amount' => $totalAmount,
                ],
            ],
        ]);
    }

    public function draws(StoreContext $context)
    {
        $draws = RouletteDraw::where('store_id', $context->store()->id)
            ->orderByDesc('drawn_at')
            ->orderByDesc('id')
            ->limit(40)
            ->get();

        return response()->json(['data' => $draws]);
    }

    public function catalog(Request $request, StoreContext $context)
    {
        $storeId = $context->store()->id;
        $warehouse = Warehouse::where('store_id', $storeId)->where('is_active', true)->orderBy('id')->first()
            ?? Warehouse::where('store_id', $storeId)->orderBy('id')->first();

        $products = Product::with([
            'category:id,name',
            'brand:id,name',
            'images.asset.renditions',
            'variants' => fn ($q) => $q->where('is_active', true)->with('attributeValues.attribute')->orderBy('id'),
        ])
            ->where('store_id', $storeId)
            ->where('status', 'active')
            ->whereHas('variants', fn ($q) => $q->where('is_active', true))
            ->orderByDesc('id')
            ->limit(250)
            ->get();

        $variantIds = $products->flatMap(fn (Product $p) => $p->variants->pluck('id'))->all();
        $balances = ($warehouse && $variantIds !== [])
            ? DB::table('stock_balances')
                ->where('warehouse_id', $warehouse->id)
                ->whereIn('variant_id', $variantIds)
                ->get()
                ->keyBy('variant_id')
            : collect();

        $photo = app(VariantPhoto::class);
        $items = [];
        $categoriesMap = [];
        $brandsMap = [];

        foreach ($products as $prod) {
            if ($prod->category) {
                $categoriesMap[$prod->category->id] = $prod->category->name;
            }
            if ($prod->brand) {
                $brandsMap[$prod->brand->id] = $prod->brand->name;
            }
            foreach ($prod->variants as $v) {
                $bal = $balances->get($v->id);
                $avail = $prod->track_stock
                    ? ($bal ? bcsub((string) $bal->on_hand, (string) $bal->reserved, 4) : '0.0000')
                    : null;
                $attrs = $v->attributeValues
                    ->map(fn ($av) => ($av->attribute?->name ? $av->attribute->name.': ' : '').$av->value)
                    ->implode(' · ');
                $thumbUrl = $photo->url($prod, $v, 'thumb') ?: $photo->url($prod, $v, 'card');
                $items[] = [
                    'variant_id' => $v->id,
                    'product_id' => $prod->id,
                    'product_name' => $prod->name,
                    'category_id' => $prod->category_id,
                    'category_name' => $prod->category?->name ?? '',
                    'brand_id' => $prod->brand_id,
                    'brand_name' => $prod->brand?->name ?? '',
                    'variant_label' => $attrs,
                    'sku' => (string) ($v->sku ?? ''),
                    'price' => (string) ($v->sale_price ?? '0.0000'),
                    'thumb' => $thumbUrl,
                    'available' => $avail,
                    'track_stock' => (bool) $prod->track_stock,
                ];
            }
        }

        asort($categoriesMap);
        asort($brandsMap);

        return response()->json([
            'data' => [
                'items' => $items,
                'categories' => collect($categoriesMap)->map(fn ($name, $id) => ['id' => (int) $id, 'name' => $name])->values()->all(),
                'brands' => collect($brandsMap)->map(fn ($name, $id) => ['id' => (int) $id, 'name' => $name])->values()->all(),
            ],
        ]);
    }

    public function storeDraw(Request $request, StoreContext $context, AuditTrailService $audit, SalesService $sales, StockLedger $ledger)
    {
        $data = $request->validate([
            'mode' => ['required', 'in:baskets,top_customers'],
            'period_type' => ['required', 'in:week,prev_week,month,year,custom,all'],
            'period_label' => ['nullable', 'string', 'max:120'],
            'prize_type' => ['required', 'in:full_basket,free_shipping,physical_gift,coupon_amount,coupon_percent,custom'],
            'prize_title' => ['required', 'string', 'max:160'],
            'prize_value' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'prize_description' => ['nullable', 'string', 'max:500'],
            'prize_variant_id' => ['nullable', 'integer', 'min:1'],
            'winner_type' => ['required', 'in:basket,customer'],
            'winner_order_id' => ['nullable', 'integer', 'min:1'],
            'winner_customer_id' => ['nullable', 'integer', 'min:1'],
            'winner_label' => ['required', 'string', 'max:180'],
            'winner_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            'winner_meta' => ['nullable', 'array'],
            'participants_count' => ['required', 'integer', 'min:1', 'max:500'],
            'participants_snapshot' => ['nullable', 'array', 'max:100'],
        ]);

        $storeId = $context->store()->id;
        $winnerMeta = is_array($data['winner_meta'] ?? null) ? $data['winner_meta'] : [];
        $winnerOrderId = $data['winner_order_id'] ?? null;
        $winnerCustomerId = $data['winner_customer_id'] ?? null;

        if ($data['prize_type'] === 'physical_gift' && ! empty($data['prize_variant_id']) && $winnerCustomerId) {
            $attached = $this->attachPhysicalPrizeToCustomerBasket(
                $context,
                $storeId,
                (int) $winnerCustomerId,
                $winnerOrderId ? (int) $winnerOrderId : null,
                (int) $data['prize_variant_id'],
                $request->user(),
                $sales,
                $ledger,
                $audit,
            );
            if ($attached) {
                $winnerOrderId = $attached['order_id'];
                $winnerMeta = array_merge($winnerMeta, $attached);
            }
        }

        $draw = RouletteDraw::create([
            'store_id' => $storeId,
            'created_by_user_id' => $request->user()?->id,
            'mode' => $data['mode'],
            'period_type' => $data['period_type'],
            'period_label' => $data['period_label'] ?? null,
            'prize_type' => $data['prize_type'],
            'prize_title' => trim($data['prize_title']),
            'prize_value' => $data['prize_value'] ?? null,
            'prize_description' => isset($data['prize_description']) ? trim((string) $data['prize_description']) : null,
            'winner_type' => $data['winner_type'],
            'winner_order_id' => $winnerOrderId,
            'winner_customer_id' => $winnerCustomerId,
            'winner_label' => trim($data['winner_label']),
            'winner_amount' => $data['winner_amount'] ?? 0,
            'winner_meta' => $winnerMeta !== [] ? $winnerMeta : null,
            'participants_count' => $data['participants_count'],
            'participants_snapshot' => $data['participants_snapshot'] ?? null,
            'drawn_at' => now(),
        ]);

        $audit->record('roulette.draw.created', $draw, after: [
            'mode' => $draw->mode,
            'prize_title' => $draw->prize_title,
            'winner_label' => $draw->winner_label,
            'assigned_order_id' => $winnerMeta['assigned_order_id'] ?? null,
        ], actor: $request->user());

        return response()->json(['data' => $draw], 201);
    }

    public function destroyDraw(Request $request, StoreContext $context, AuditTrailService $audit)
    {
        $draw = RouletteDraw::where('store_id', $context->store()->id)
            ->findOrFail($request->route('draw'));

        $audit->record('roulette.draw.deleted', $draw, before: [
            'winner_label' => $draw->winner_label,
            'prize_title' => $draw->prize_title,
        ], actor: $request->user());

        $draw->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    /**
     * @return array{start_db: ?CarbonImmutable, end_db: ?CarbonImmutable, from: ?string, to: ?string, label: string}
     */
    private function resolveRange(string $period, Request $request, string $tz): array
    {
        $dbTz = (string) config('app.timezone', 'UTC');
        $nowLocal = CarbonImmutable::now($tz);
        $monthsEs = [
            1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril',
            5 => 'Mayo', 6 => 'Junio', 7 => 'Julio', 8 => 'Agosto',
            9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre',
        ];

        if ($period === 'all') {
            return [
                'start_db' => null,
                'end_db' => null,
                'from' => null,
                'to' => null,
                'label' => 'Todo el historial',
            ];
        }

        if ($period === 'week' || $period === 'prev_week') {
            $weekKey = trim((string) $request->query('week_key', ''));
            if ($weekKey !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $weekKey)) {
                $wk = OperationalWeek::fromWeekKey($weekKey, $tz);
            } else {
                $base = $period === 'prev_week' ? $nowLocal->subDays(7) : $nowLocal;
                $wk = OperationalWeek::forDate($base, $tz);
            }

            return [
                'start_db' => $wk['start_db'],
                'end_db' => $wk['end_db'],
                'from' => $wk['from'],
                'to' => $wk['to'],
                'label' => $wk['label'],
            ];
        }

        if ($period === 'month') {
            $monthStr = trim((string) $request->query('month', ''));
            $base = preg_match('/^\d{4}-\d{2}$/', $monthStr)
                ? CarbonImmutable::createFromFormat('!Y-m', $monthStr, $tz)
                : $nowLocal->startOfMonth();
            $startLocal = $base->startOfMonth()->startOfDay();
            $endLocal = $base->endOfMonth()->endOfDay();

            return [
                'start_db' => $startLocal->setTimezone($dbTz),
                'end_db' => $endLocal->setTimezone($dbTz),
                'from' => $startLocal->format('Y-m-d'),
                'to' => $endLocal->format('Y-m-d'),
                'label' => ($monthsEs[$startLocal->month] ?? $startLocal->format('F')).' '.$startLocal->year,
            ];
        }

        if ($period === 'year') {
            $yearInt = (int) $request->query('year', $nowLocal->year);
            if ($yearInt < 2020 || $yearInt > 2100) {
                $yearInt = $nowLocal->year;
            }
            $startLocal = CarbonImmutable::create($yearInt, 1, 1, 0, 0, 0, $tz);
            $endLocal = CarbonImmutable::create($yearInt, 12, 31, 23, 59, 59, $tz);

            return [
                'start_db' => $startLocal->setTimezone($dbTz),
                'end_db' => $endLocal->setTimezone($dbTz),
                'from' => $startLocal->format('Y-m-d'),
                'to' => $endLocal->format('Y-m-d'),
                'label' => 'Año '.$yearInt,
            ];
        }

        // custom range
        $fromStr = trim((string) $request->query('from', ''));
        $toStr = trim((string) $request->query('to', ''));
        $startLocal = preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromStr)
            ? CarbonImmutable::createFromFormat('!Y-m-d', $fromStr, $tz)->startOfDay()
            : $nowLocal->subDays(30)->startOfDay();
        $endLocal = preg_match('/^\d{4}-\d{2}-\d{2}$/', $toStr)
            ? CarbonImmutable::createFromFormat('!Y-m-d', $toStr, $tz)->endOfDay()
            : $nowLocal->endOfDay();
        if ($endLocal->lessThan($startLocal)) {
            [$startLocal, $endLocal] = [$endLocal->startOfDay(), $startLocal->endOfDay()];
        }

        return [
            'start_db' => $startLocal->setTimezone($dbTz),
            'end_db' => $endLocal->setTimezone($dbTz),
            'from' => $startLocal->format('Y-m-d'),
            'to' => $endLocal->format('Y-m-d'),
            'label' => $startLocal->format('d/m/Y').' – '.$endLocal->format('d/m/Y'),
        ];
    }

    /**
     * @param  array{start_db: ?CarbonImmutable, end_db: ?CarbonImmutable, from: ?string, to: ?string, label: string}  $range
     * @return array<int, array<string, mixed>>
     */
    private function basketParticipants(int $storeId, array $range, string $basketFilter, int $limit, string $currency): array
    {
        $base = SalesOrder::query()
            ->where('orders.store_id', $storeId)
            ->where('orders.order_kind', 'reservation')
            ->where('orders.status', '!=', 'cancelled')
            ->where('orders.grand_total', '>', 0);

        if ($range['start_db'] && $range['end_db']) {
            $base->whereBetween('orders.created_at', [$range['start_db'], $range['end_db']]);
        }

        $base->select('orders.*')
            ->selectSub(DB::table('invoice_orders')->select('invoice_id')->whereColumn('order_id', 'orders.id'), 'invoice_id');

        $balances = OrderSettlement::withPaymentAmounts($base->toBase());
        $ranked = DB::query()->fromSub($balances, 'balances')
            ->select('balances.*')
            ->selectRaw('CASE WHEN paid_total >= net_total AND (invoice_id IS NOT NULL OR grand_total > 0) THEN 1 ELSE 0 END AS is_paid');

        $query = SalesOrder::query()->fromSub($ranked, 'orders')
            ->withCasts(['paid_total' => 'decimal:4', 'net_total' => 'decimal:4'])
            ->with('customer:id,full_name,phone');

        if ($basketFilter === 'paid') {
            $query->where('is_paid', 1);
        } elseif ($basketFilter === 'pending') {
            $query->where('is_paid', 0);
        }

        $orders = $query->orderBy('orders.id')->limit($limit)->get();

        return $orders->map(function (SalesOrder $order) use ($currency) {
            $num = $order->basket_number ?: (string) $order->id;
            $customerName = $order->customer?->full_name ?: ($order->customer_snapshot['full_name'] ?? 'Cliente');
            $isPaid = (bool) $order->getAttribute('is_paid');
            $amount = number_format((float) $order->grand_total, 2, '.', '');

            return [
                'key' => 'order:'.$order->id,
                'type' => 'basket',
                'order_id' => $order->id,
                'customer_id' => $order->customer_id,
                'basket_number' => $num,
                'customer_name' => $customerName,
                'phone' => $order->customer?->phone,
                'label' => '#'.$num.' · '.$customerName,
                'short_label' => '#'.$num.' '.$this->shortName($customerName),
                'amount' => $amount,
                'currency' => $order->currency ?: $currency,
                'orders_count' => 1,
                'is_paid' => $isPaid,
                'created_at' => $order->created_at?->toIso8601String(),
            ];
        })->values()->all();
    }

    /**
     * @param  array{start_db: ?CarbonImmutable, end_db: ?CarbonImmutable, from: ?string, to: ?string, label: string}  $range
     * @return array<int, array<string, mixed>>
     */
    private function topCustomerParticipants(int $storeId, array $range, int $limit, string $currency): array
    {
        $query = DB::table('orders')
            ->join('customers', 'customers.id', '=', 'orders.customer_id')
            ->where('orders.store_id', $storeId)
            ->where('orders.status', '!=', 'cancelled')
            ->whereNotNull('orders.customer_id')
            ->where('orders.grand_total', '>', 0);

        if ($range['start_db'] && $range['end_db']) {
            $query->whereBetween('orders.created_at', [$range['start_db'], $range['end_db']]);
        }

        $rows = $query
            ->groupBy('orders.customer_id', 'customers.full_name', 'customers.phone')
            ->select([
                'orders.customer_id',
                'customers.full_name',
                'customers.phone',
                DB::raw('COUNT(orders.id) as orders_count'),
                DB::raw('SUM(orders.grand_total) as total_purchased'),
                DB::raw('MAX(orders.created_at) as last_order_at'),
            ])
            ->orderByDesc('total_purchased')
            ->orderByDesc('orders_count')
            ->limit($limit)
            ->get();

        $rank = 0;

        return $rows->map(function ($row) use (&$rank, $currency) {
            $rank++;
            $name = (string) ($row->full_name ?: 'Cliente');
            $amount = number_format((float) $row->total_purchased, 2, '.', '');

            return [
                'key' => 'customer:'.$row->customer_id,
                'type' => 'customer',
                'rank' => $rank,
                'order_id' => null,
                'customer_id' => (int) $row->customer_id,
                'basket_number' => null,
                'customer_name' => $name,
                'phone' => $row->phone,
                'label' => $name,
                'short_label' => $this->shortName($name),
                'amount' => $amount,
                'currency' => $currency,
                'orders_count' => (int) $row->orders_count,
                'is_paid' => true,
                'created_at' => $row->last_order_at ? (string) $row->last_order_at : null,
            ];
        })->values()->all();
    }

    private function shortName(string $fullName): string
    {
        $parts = preg_split('/\s+/', trim($fullName)) ?: [];
        if (count($parts) <= 1) {
            return mb_substr($fullName, 0, 18);
        }

        $first = $parts[0];
        $secondInitial = mb_substr($parts[1], 0, 1);

        return mb_substr($first.' '.$secondInitial.'.', 0, 18);
    }

    /**
     * Attach a catalog physical prize (US$ 0.00) to the winner's current open apartado,
     * or create a new open apartado for the winner if they don't have one.
     *
     * @return array<string, mixed>|null
     */
    private function attachPhysicalPrizeToCustomerBasket(
        StoreContext $context,
        int $storeId,
        int $customerId,
        ?int $preferredOrderId,
        int $variantId,
        $actor,
        SalesService $sales,
        StockLedger $ledger,
        AuditTrailService $audit,
    ): ?array {
        $variant = ProductVariant::with(['product.images.asset.renditions', 'attributeValues.attribute'])
            ->find($variantId);
        if (! $variant || ! $variant->product) {
            return null;
        }

        $customer = Customer::where('store_id', $storeId)->find($customerId);
        if (! $customer) {
            return null;
        }

        return DB::transaction(function () use ($storeId, $customer, $preferredOrderId, $variant, $actor, $sales, $ledger, $audit) {
            $order = null;
            $createdNew = false;

            $isEditableBasket = function (?SalesOrder $candidate) use ($storeId, $customer): bool {
                if (! $candidate) {
                    return false;
                }
                if ((int) $candidate->store_id !== $storeId || (int) $candidate->customer_id !== (int) $customer->id) {
                    return false;
                }
                if ($candidate->order_kind !== 'reservation' || $candidate->closed_at !== null) {
                    return false;
                }
                if (! in_array($candidate->status, ['draft', 'reserved'], true)) {
                    return false;
                }

                return ! OrderInvoice::query($candidate->id)->exists();
            };

            if ($preferredOrderId) {
                $candidate = SalesOrder::where('store_id', $storeId)->lockForUpdate()->find($preferredOrderId);
                if ($isEditableBasket($candidate)) {
                    $order = $candidate;
                }
            }

            if (! $order) {
                $openCandidates = SalesOrder::where('store_id', $storeId)
                    ->where('customer_id', $customer->id)
                    ->where('order_kind', 'reservation')
                    ->whereNull('closed_at')
                    ->whereIn('status', ['draft', 'reserved'])
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->get();
                foreach ($openCandidates as $candidate) {
                    if ($isEditableBasket($candidate)) {
                        $order = $candidate;
                        break;
                    }
                }
            }

            if (! $order) {
                $warehouse = Warehouse::where('store_id', $storeId)->where('is_active', true)->orderBy('id')->first()
                    ?? Warehouse::where('store_id', $storeId)->orderBy('id')->first();
                if (! $warehouse) {
                    return null;
                }

                $order = SalesOrder::create([
                    'store_id' => $storeId,
                    'warehouse_id' => $warehouse->id,
                    'customer_id' => $customer->id,
                    'customer_snapshot' => $customer->only(['full_name', 'phone', 'email', 'address']),
                    'status' => 'reserved',
                    'order_kind' => 'reservation',
                    'channel' => 'manual',
                    'currency' => BusinessProfile::current()->default_currency ?: 'USD',
                    'subtotal' => '0.0000',
                    'discount_total' => '0.0000',
                    'tax_total' => '0.0000',
                    'shipping_total' => '0.0000',
                    'grand_total' => '0.0000',
                    'tax_rate_snapshot' => DB::table('business_settings')->where('id', 1)->value('sales_tax_rate'),
                ]);
                $sales->assignNumber($order);
                $createdNew = true;
                $audit->record('basket.created', $order, after: ['source' => 'roulette_physical_prize'], actor: $actor);
            }

            $item = $order->items()->create([
                'store_id' => $order->store_id,
                'variant_id' => $variant->id,
                'quantity' => '1.0000',
                'unit_price' => '0.0000',
                'line_total' => '0.0000',
                'product_name_snapshot' => '🎁 Premio Ruleta: '.$variant->product->name,
                'sku_snapshot' => $variant->sku,
                'variant_snapshot' => $variant->attributeValues->map(fn ($v) => [
                    'name' => $v->attribute->name,
                    'value' => $v->value,
                ])->all(),
            ]);

            $thumbnail = app(VariantPhoto::class)->url($variant->product, $variant, 'thumb');
            if ($thumbnail) {
                $item->image_url_snapshot = $thumbnail;
                $item->save();
            }

            $stockReserved = false;
            if ($variant->product->track_stock && $order->warehouse_id) {
                $warehouse = Warehouse::find($order->warehouse_id);
                $balance = DB::table('stock_balances')
                    ->where('warehouse_id', $order->warehouse_id)
                    ->where('variant_id', $variant->id)
                    ->lockForUpdate()
                    ->first();
                if ($warehouse && $balance && bccomp(bcsub((string) $balance->on_hand, (string) $balance->reserved, 4), '1.0000', 4) >= 0) {
                    $deadline = app(ReservationExpiry::class)->deadline($order->id);
                    $resId = DB::table('stock_reservations')->insertGetId([
                        'order_item_id' => $item->id,
                        'store_id' => $order->store_id,
                        'warehouse_id' => $warehouse->id,
                        'variant_id' => $variant->id,
                        'quantity' => '1.0000',
                        'fulfilled_quantity' => '0.0000',
                        'released_quantity' => '0.0000',
                        'status' => 'active',
                        'expires_at' => $deadline,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $ledger->record(
                        $warehouse,
                        $variant->id,
                        $balance,
                        '0.0000',
                        '1.0000',
                        'reserve',
                        'roulette:'.Str::uuid().':'.$variant->id,
                        'Premio Ruleta en apartado #'.$order->basket_number,
                        $actor,
                        $resId,
                    );
                    $stockReserved = true;
                }
            }

            if ($order->status === 'draft') {
                $order->status = 'reserved';
            }
            $order->lock_version++;
            $order->save();

            $audit->record('roulette.prize.attached_to_basket', $order, after: [
                'order_id' => $order->id,
                'basket_number' => $order->basket_number,
                'created_new' => $createdNew,
                'variant_id' => $variant->id,
                'product_name' => $variant->product->name,
                'stock_reserved' => $stockReserved,
            ], actor: $actor);

            return [
                'order_id' => $order->id,
                'assigned_order_id' => $order->id,
                'assigned_basket_number' => $order->basket_number ?: (string) $order->id,
                'assigned_order_created' => $createdNew,
                'prize_variant_id' => $variant->id,
                'prize_product_name' => $variant->product->name,
                'stock_reserved' => $stockReserved,
            ];
        });
    }
}
