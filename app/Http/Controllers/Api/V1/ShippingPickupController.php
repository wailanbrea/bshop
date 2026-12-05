<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Business\AuditTrailService;
use App\Domain\Business\StoreContext;
use App\Domain\Sales\OperationalWeek;
use App\Domain\Shipping\EasyPostClient;
use App\Domain\Shipping\EasyPostRejected;
use App\Http\Controllers\Controller;
use App\Models\Shipment;
use App\Models\ShippingPickup;
use App\Models\ShippingSetting;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

class ShippingPickupController extends Controller
{
    public function index(Request $request, StoreContext $context)
    {
        $storeId = $context->store()->id;
        $setting = ShippingSetting::where('store_id', $storeId)->first();
        $mode = $setting?->mode === 'production' ? 'production' : 'test';
        $tz = OperationalWeek::timezone();

        $pickups = ShippingPickup::where('store_id', $storeId)
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        $scheduledShipmentIds = ShippingPickup::where('store_id', $storeId)
            ->where('status', 'scheduled')
            ->pluck('shipment_ids')
            ->flatten()
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values()
            ->all();

        // Only labels still waiting to be picked up (pre_transit / unscanned, no refund, order not shipped, not already in a scheduled pickup)
        $eligible = $this->eligibleShipmentsQuery($storeId, $mode, $scheduledShipmentIds)
            ->with(['customer:id,full_name', 'order:id,basket_number'])
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn (Shipment $s) => [
                'id' => $s->id,
                'order_number' => $s->order?->basket_number ?: ($s->order_id ? (string) $s->order_id : null),
                'customer_name' => $s->customer?->full_name ?: ($s->to_address['name'] ?? 'Destinatario'),
                'carrier' => $s->carrier ?: 'Otro',
                'service' => $s->service,
                'tracking_code' => $s->tracking_code,
                'tracking_status' => $s->tracking_status,
                'purchased_at' => $s->purchased_at?->toIso8601String(),
                'printed_at' => $s->printed_at?->toIso8601String(),
            ]);

        $defaultAddress = is_array($setting?->default_from_address) ? $setting->default_from_address : [
            'name' => 'Jk fashion Keylashop',
            'company' => 'KeylaShop',
            'street1' => '63 TOLLAND ST',
            'street2' => '',
            'city' => 'EAST HARTFORD',
            'state' => 'CT',
            'zip' => '06108-3438',
            'country' => 'US',
            'phone' => '',
            'email' => '',
        ];

        return response()->json([
            'data' => [
                'mode' => $mode,
                'active_key_configured' => $setting?->activeApiKey() !== null,
                'timezone' => $tz,
                'default_address' => $defaultAddress,
                'eligible_shipments' => $eligible,
                'pickups' => $pickups,
            ],
        ]);
    }

    public function quote(Request $request, StoreContext $context, EasyPostClient $client)
    {
        $data = $request->validate([
            'shipment_ids' => ['required', 'array', 'min:1', 'max:50'],
            'shipment_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'date' => ['required', 'date_format:Y-m-d'],
            'min_time' => ['required', 'date_format:H:i'],
            'max_time' => ['required', 'date_format:H:i'],
            'instructions' => ['nullable', 'string', 'max:500'],
            'is_account_address' => ['sometimes', 'boolean'],
            'address' => ['required', 'array'],
            'address.name' => ['required', 'string', 'max:120'],
            'address.company' => ['nullable', 'string', 'max:120'],
            'address.street1' => ['required', 'string', 'max:160'],
            'address.street2' => ['nullable', 'string', 'max:160'],
            'address.city' => ['required', 'string', 'max:120'],
            'address.state' => ['required', 'string', 'max:60'],
            'address.zip' => ['required', 'string', 'max:30'],
            'address.country' => ['nullable', 'string', 'max:10'],
            'address.phone' => ['required', 'string', 'max:40'],
            'address.email' => ['nullable', 'email', 'max:190'],
        ]);

        $storeId = $context->store()->id;
        $setting = ShippingSetting::where('store_id', $storeId)->first();
        $apiKey = $setting?->activeApiKey();
        if (! $apiKey) {
            return response()->json(['message' => 'Configura tu API Key de EasyPost en Envíos → Config antes de programar recogidas.'], 422);
        }

        $mode = $setting->mode === 'production' ? 'production' : 'test';
        $scheduledShipmentIds = ShippingPickup::where('store_id', $storeId)
            ->where('status', 'scheduled')
            ->pluck('shipment_ids')
            ->flatten()
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values()
            ->all();

        $shipments = $this->eligibleShipmentsQuery($storeId, $mode, $scheduledShipmentIds)
            ->whereIn('id', $data['shipment_ids'])
            ->get();

        if ($shipments->isEmpty()) {
            return response()->json(['message' => 'Selecciona al menos 1 etiqueta pendiente de recogida (no recogida ni en tránsito).'], 422);
        }

        $carriers = $shipments->pluck('carrier')->filter()->unique()->values();
        if ($carriers->count() > 1) {
            return response()->json(['message' => 'Todas las etiquetas de una recogida deben ser del mismo carrier (ej. solo UPS o solo USPS).'], 422);
        }

        $tz = OperationalWeek::timezone();
        $minLocal = CarbonImmutable::createFromFormat('Y-m-d H:i', $data['date'].' '.$data['min_time'], $tz);
        $maxLocal = CarbonImmutable::createFromFormat('Y-m-d H:i', $data['date'].' '.$data['max_time'], $tz);
        if ($maxLocal->lte($minLocal)) {
            return response()->json(['message' => 'La hora máxima de recogida debe ser posterior a la hora mínima.'], 422);
        }

        $address = [
            'name' => trim($data['address']['name']),
            'company' => trim((string) ($data['address']['company'] ?? '')),
            'street1' => trim($data['address']['street1']),
            'street2' => trim((string) ($data['address']['street2'] ?? '')),
            'city' => trim($data['address']['city']),
            'state' => strtoupper(trim($data['address']['state'])),
            'zip' => trim($data['address']['zip']),
            'country' => strtoupper(trim((string) ($data['address']['country'] ?? 'US')) ?: 'US'),
            'phone' => trim($data['address']['phone']),
            'email' => trim((string) ($data['address']['email'] ?? '')),
        ];

        $batchId = null;
        $pickupPayload = [
            'address' => array_filter($address, fn ($v) => $v !== ''),
            'min_datetime' => $minLocal->toIso8601String(),
            'max_datetime' => $maxLocal->toIso8601String(),
            'is_account_address' => (bool) ($data['is_account_address'] ?? false),
            'instructions' => trim((string) ($data['instructions'] ?? '')) ?: 'Paquetes listos en la entrada principal.',
            'reference' => 'keylashop-pickup-'.now()->format('YmdHis'),
        ];

        try {
            if ($shipments->count() === 1) {
                $pickupPayload['shipment'] = ['id' => $shipments->first()->easypost_shipment_id];
            } else {
                $batch = $client->createBatch($apiKey, $shipments->pluck('easypost_shipment_id')->all());
                $batchId = $batch['id'] ?? null;
                $pickupPayload['batch'] = ['id' => $batchId];
            }

            $created = $client->createPickup($apiKey, $pickupPayload);
        } catch (EasyPostRejected $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        $rates = collect($created['pickup_rates'] ?? [])
            ->map(fn (array $r) => [
                'id' => $r['id'] ?? null,
                'carrier' => $r['carrier'] ?? ($carriers->first() ?: ''),
                'service' => $r['service'] ?? '',
                'rate' => (string) ($r['rate'] ?? '0.00'),
                'currency' => $r['currency'] ?? 'USD',
            ])
            ->sortBy(fn (array $r) => (float) $r['rate'])
            ->values()
            ->all();

        $pickup = ShippingPickup::create([
            'store_id' => $storeId,
            'created_by_user_id' => $request->user()?->id,
            'mode' => $mode,
            'status' => 'quoted',
            'easypost_pickup_id' => $created['id'] ?? null,
            'easypost_batch_id' => $batchId,
            'carrier' => $carriers->first(),
            'min_datetime' => $minLocal->setTimezone((string) config('app.timezone', 'UTC')),
            'max_datetime' => $maxLocal->setTimezone((string) config('app.timezone', 'UTC')),
            'instructions' => $pickupPayload['instructions'],
            'is_account_address' => (bool) ($data['is_account_address'] ?? false),
            'address' => $address,
            'shipment_ids' => $shipments->pluck('id')->values()->all(),
            'pickup_rates' => $rates,
        ]);

        return response()->json([
            'data' => [
                'pickup' => $pickup,
                'rates' => $rates,
            ],
        ], 201);
    }

    public function buy(Request $request, StoreContext $context, EasyPostClient $client, AuditTrailService $audit)
    {
        $data = $request->validate([
            'carrier' => ['required', 'string', 'max:60'],
            'service' => ['required', 'string', 'max:120'],
        ]);

        $storeId = $context->store()->id;
        $pickup = ShippingPickup::where('store_id', $storeId)->findOrFail($request->route('pickup'));
        if ($pickup->status !== 'quoted' || ! $pickup->easypost_pickup_id) {
            return response()->json(['message' => 'Esta recogida ya fue confirmada o cancelada.'], 409);
        }

        $setting = ShippingSetting::where('store_id', $storeId)->first();
        $apiKey = $pickup->mode === 'production'
            ? ($setting?->production_api_key_encrypted ? Crypt::decryptString($setting->production_api_key_encrypted) : null)
            : ($setting?->test_api_key_encrypted ? Crypt::decryptString($setting->test_api_key_encrypted) : null);

        if (! $apiKey) {
            return response()->json(['message' => 'No hay API Key de EasyPost configurada para este modo.'], 422);
        }

        try {
            $bought = $client->buyPickup($apiKey, $pickup->easypost_pickup_id, $data['carrier'], $data['service']);
        } catch (EasyPostRejected $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        $matchedRate = collect($pickup->pickup_rates ?? [])->first(
            fn (array $r) => ($r['carrier'] ?? '') === $data['carrier'] && ($r['service'] ?? '') === $data['service']
        );

        $pickup->forceFill([
            'status' => 'scheduled',
            'carrier' => $data['carrier'],
            'service' => $data['service'],
            'rate_id' => $matchedRate['id'] ?? null,
            'rate_amount' => $matchedRate['rate'] ?? null,
            'currency' => $matchedRate['currency'] ?? 'USD',
            'confirmation' => $bought['confirmation'] ?? null,
            'scheduled_at' => now(),
        ])->save();

        $audit->record('shipping.pickup.scheduled', $pickup, after: [
            'carrier' => $pickup->carrier,
            'service' => $pickup->service,
            'confirmation' => $pickup->confirmation,
            'rate_amount' => $pickup->rate_amount,
        ], actor: $request->user());

        return response()->json(['data' => $pickup->fresh()]);
    }

    public function cancel(Request $request, StoreContext $context, EasyPostClient $client, AuditTrailService $audit)
    {
        $storeId = $context->store()->id;
        $pickup = ShippingPickup::where('store_id', $storeId)->findOrFail($request->route('pickup'));
        if ($pickup->status !== 'scheduled' || ! $pickup->easypost_pickup_id) {
            return response()->json(['message' => 'Solo puedes cancelar recogidas programadas activas.'], 409);
        }

        $setting = ShippingSetting::where('store_id', $storeId)->first();
        $apiKey = $pickup->mode === 'production'
            ? ($setting?->production_api_key_encrypted ? Crypt::decryptString($setting->production_api_key_encrypted) : null)
            : ($setting?->test_api_key_encrypted ? Crypt::decryptString($setting->test_api_key_encrypted) : null);

        if (! $apiKey) {
            return response()->json(['message' => 'No hay API Key de EasyPost configurada para este modo.'], 422);
        }

        try {
            $client->cancelPickup($apiKey, $pickup->easypost_pickup_id);
        } catch (EasyPostRejected $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        $pickup->forceFill([
            'status' => 'cancelled',
            'cancelled_at' => now(),
        ])->save();

        $audit->record('shipping.pickup.cancelled', $pickup, actor: $request->user());

        return response()->json(['data' => $pickup->fresh()]);
    }

    /**
     * @param  array<int, int>  $excludeIds
     */
    private function eligibleShipmentsQuery(int $storeId, string $mode, array $excludeIds = []): Builder
    {
        return Shipment::query()
            ->where('store_id', $storeId)
            ->where('mode', $mode)
            ->where('status', 'purchased')
            ->whereNotNull('easypost_shipment_id')
            ->where(fn (Builder $q) => $q->whereNull('tracking_status')
                ->orWhereIn('tracking_status', ['unknown', 'pre_transit']))
            ->where(fn (Builder $q) => $q->whereNull('refund_status')
                ->orWhereNotIn('refund_status', ['submitted', 'refunded']))
            ->whereDoesntHave('order', fn (Builder $o) => $o->whereNotNull('shipped_at'))
            ->when($excludeIds !== [], fn (Builder $q) => $q->whereNotIn('id', $excludeIds));
    }
}
