<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Business\AuditTrailService;
use App\Domain\Business\StoreContext;
use App\Domain\Sales\WhatsAppConfiguration;
use App\Domain\Sales\WhatsAppInboxService;
use App\Domain\Sales\WhatsAppTemplateDispatcher;
use App\Http\Controllers\Controller;
use App\Models\BusinessProfile;
use App\Models\Customer;
use App\Models\Store;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class CustomerAddressLinkController extends Controller
{
    public function create(Request $request, StoreContext $context, AuditTrailService $audit, WhatsAppConfiguration $waConfig, WhatsAppInboxService $inbox, WhatsAppTemplateDispatcher $dispatcher)
    {
        $store = $context->store();
        $customer = Customer::where('store_id', $store->id)->findOrFail($request->route('customer'));
        $businessName = BusinessProfile::current()->name;

        $token = bin2hex(random_bytes(32));
        $expiresAt = now()->addDays(7);

        $id = DB::table('customer_address_links')->insertGetId([
            'store_id' => $store->id,
            'customer_id' => $customer->id,
            'created_by_user_id' => $request->user()->id,
            'token_hash' => hash('sha256', $token),
            'status' => 'active',
            'expires_at' => $expiresAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $baseUrl = rtrim((string) config('app.url', url('/')), '/');
        if (str_starts_with($baseUrl, 'http://') && ! str_contains($baseUrl, '127.0.0.1') && ! str_contains($baseUrl, 'localhost')) {
            $baseUrl = 'https://'.substr($baseUrl, 7);
        }
        $url = $baseUrl.'/s/address/'.$token;
        $message = "Hola {$customer->full_name}, para coordinar tu envío de {$businessName}, por favor confirma o actualiza tu dirección de entrega aquí:\n{$url}";
        $digits = preg_replace('/\D+/', '', (string) $customer->phone);
        $whatsappUrl = ($digits !== '' ? "https://wa.me/{$digits}" : 'https://wa.me/').'?text='.rawurlencode($message);

        $sentViaApi = false;
        $apiError = null;
        $waPhone = WhatsAppInboxService::normalizePhone($customer->phone);

        if ($waPhone) {
            try {
                $status = $waConfig->status(false, $store->id);
                if (! empty($status['ready'])) {
                    $conv = DB::table('whatsapp_conversations')
                        ->where('store_id', $store->id)
                        ->where('wa_phone', $waPhone)
                        ->first();
                    $lastIn = $conv && $conv->last_inbound_at ? CarbonImmutable::parse($conv->last_inbound_at, 'UTC') : null;
                    $within24h = $lastIn && $lastIn->greaterThan(CarbonImmutable::now('UTC')->subHours(24));

                    if (! $within24h) {
                        $auto = $dispatcher->getAutomations($store->id);
                        $rule = $auto['rules']['address_link'] ?? null;
                        if (! empty($rule['enabled'])) {
                            $tplResult = $dispatcher->sendAddressLink($store, $customer, $url, $businessName);
                            if (($tplResult['status'] ?? null) === 'sent') {
                                $sentViaApi = true;
                            } else {
                                $apiError = $tplResult['error'] ?? $tplResult['error_code'] ?? 'Meta rechazó la plantilla solicitud_direccion.';
                            }
                        } else {
                            $apiError = 'Ventana de 24h cerrada: activa la plantilla solicitud_direccion en Configuración → Automatizaciones de WhatsApp.';
                        }
                    } else {
                        $c = $waConfig->resolve($store->id);
                        $res = Http::withToken($c['access_token'])
                            ->acceptJson()
                            ->connectTimeout(5)
                            ->timeout(20)
                            ->post('https://graph.facebook.com/'.$c['graph_version'].'/'.$c['phone_number_id'].'/messages', [
                                'messaging_product' => 'whatsapp',
                                'recipient_type' => 'individual',
                                'to' => ltrim($waPhone, '+'),
                                'type' => 'text',
                                'text' => ['preview_url' => true, 'body' => $message],
                            ]);

                        if ($res->successful() && is_string($res->json('messages.0.id'))) {
                            $providerId = $res->json('messages.0.id');
                            $inbox->recordOutboundSystemMessage(
                                $store->id,
                                $customer->phone,
                                'address_link',
                                $message,
                                $providerId,
                                null,
                                $request->user()->id,
                            );
                            $sentViaApi = true;
                        } else {
                            $apiError = $res->json('error.error_user_msg')
                                ?: $res->json('error.message')
                                ?: 'Meta rechazó el envío directo.';
                        }
                    }
                }
            } catch (\Throwable $e) {
                $apiError = $e->getMessage();
            }
        }

        $audit->record('customer.address_link.created', $customer, after: [
            'link_id' => $id,
            'expires_at' => $expiresAt->toIso8601String(),
            'sent_via_api' => $sentViaApi,
        ], actor: $request->user());

        return response()->json([
            'data' => [
                'id' => $id,
                'url' => $url,
                'whatsapp_url' => $whatsappUrl,
                'message' => $message,
                'expires_at' => $expiresAt->toIso8601String(),
                'customer_name' => $customer->full_name,
                'customer_phone' => $customer->phone,
                'sent_via_api' => $sentViaApi,
                'api_error' => $apiError,
            ],
        ], 201)->header('Cache-Control', 'private, no-store');
    }

    private function resolveLink(string $token): object
    {
        abort_unless(preg_match('/^[a-f0-9]{64}$/D', $token), 404);
        $link = DB::table('customer_address_links')
            ->where('token_hash', hash('sha256', $token))
            ->first();

        abort_unless($link && in_array($link->status, ['active', 'used'], true), 404);
        abort_unless(CarbonImmutable::parse($link->expires_at)->greaterThan(now()), 404);

        return $link;
    }

    public function show(Request $request)
    {
        $link = $this->resolveLink((string) $request->route('token'));
        $store = Store::findOrFail($link->store_id);
        $customer = Customer::where('store_id', $store->id)->findOrFail($link->customer_id);
        $shipping = is_array($customer->shipping_address) ? $customer->shipping_address : [];

        return response()->json([
            'data' => [
                'store_name' => $store->name,
                'customer_name' => $customer->full_name,
                'status' => $link->status,
                'expires_at' => CarbonImmutable::parse($link->expires_at)->toIso8601String(),
                'address' => [
                    'line1' => (string) ($shipping['line1'] ?? ''),
                    'line2' => (string) ($shipping['line2'] ?? ''),
                    'city' => (string) ($shipping['city'] ?? ''),
                    'state' => (string) ($shipping['state'] ?? ''),
                    'postal_code' => (string) ($shipping['postal_code'] ?? ''),
                    'country' => (string) ($shipping['country'] ?? 'US'),
                    'phone' => (string) ($customer->phone ?? ''),
                    'email' => (string) ($customer->email ?? ''),
                ],
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function submit(Request $request, AuditTrailService $audit)
    {
        $link = $this->resolveLink((string) $request->route('token'));
        $data = $request->validate([
            'line1' => ['required', 'string', 'max:120'],
            'line2' => ['nullable', 'string', 'max:120'],
            'city' => ['required', 'string', 'max:120'],
            'state' => ['required', 'string', 'max:60'],
            'postal_code' => ['required', 'string', 'max:30'],
            'country' => ['nullable', 'string', 'max:10'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:190'],
        ]);

        $shipping = array_filter([
            'line1' => trim($data['line1']),
            'line2' => trim((string) ($data['line2'] ?? '')),
            'city' => trim($data['city']),
            'state' => trim($data['state']),
            'postal_code' => trim($data['postal_code']),
            'country' => strtoupper(trim((string) ($data['country'] ?? 'US')) ?: 'US'),
        ], fn ($v) => $v !== '');

        $stateZip = trim(($shipping['state'] ?? '').' '.($shipping['postal_code'] ?? ''));
        $formatted = mb_substr(implode(', ', array_values(array_filter([
            $shipping['line1'] ?? null,
            $shipping['line2'] ?? null,
            $shipping['city'] ?? null,
            $stateZip !== '' ? $stateZip : null,
            $shipping['country'] ?? null,
        ]))), 0, 255);

        $customer = DB::transaction(function () use ($link, $shipping, $formatted, $data, $audit) {
            $customer = Customer::where('store_id', $link->store_id)->whereKey($link->customer_id)->lockForUpdate()->firstOrFail();
            $before = $customer->only(['shipping_address', 'address', 'phone', 'email']);

            $customer->shipping_address = $shipping;
            $customer->address = $formatted;
            if (! empty($data['phone'])) {
                $customer->phone = mb_substr(trim($data['phone']), 0, 40);
            }
            if (! empty($data['email'])) {
                $customer->email = mb_substr(trim($data['email']), 0, 190);
            }
            $customer->lock_version = ((int) $customer->lock_version) + 1;
            $customer->save();

            DB::table('customer_address_links')
                ->where('id', $link->id)
                ->update([
                    'status' => 'used',
                    'used_at' => now(),
                    'updated_at' => now(),
                ]);

            $audit->record('customer.address_updated_by_link', $customer, before: $before, after: $customer->only(['shipping_address', 'address', 'phone', 'email']));

            return $customer;
        });

        return response()->json([
            'data' => [
                'saved' => true,
                'customer_name' => $customer->full_name,
                'address' => $customer->address,
                'shipping_address' => $customer->shipping_address,
            ],
        ]);
    }
}
