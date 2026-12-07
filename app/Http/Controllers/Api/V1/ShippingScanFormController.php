<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Business\AuditTrailService;
use App\Domain\Business\StoreContext;
use App\Domain\Shipping\EasyPostClient;
use App\Domain\Shipping\EasyPostRejected;
use App\Http\Controllers\Controller;
use App\Models\Shipment;
use App\Models\ShippingScanForm;
use App\Models\ShippingSetting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

class ShippingScanFormController extends Controller
{
    public function index(StoreContext $context)
    {
        $storeId = $context->store()->id;
        $setting = ShippingSetting::where('store_id', $storeId)->first();
        $mode = $setting?->mode === 'production' ? 'production' : 'test';

        $scanForms = ShippingScanForm::where('store_id', $storeId)
            ->where('mode', $mode)
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        $manifestedIds = ShippingScanForm::where('store_id', $storeId)
            ->where('mode', $mode)
            ->whereIn('status', ['creating', 'created'])
            ->pluck('shipment_ids')
            ->flatten()
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values()
            ->all();

        $eligible = $this->eligibleUspsQuery($storeId, $mode, $manifestedIds)
            ->with(['customer:id,full_name', 'order:id,basket_number'])
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (Shipment $s) => [
                'id' => $s->id,
                'order_number' => $s->order?->basket_number ?: ($s->order_id ? (string) $s->order_id : null),
                'customer_name' => $s->customer?->full_name ?: ($s->to_address['name'] ?? 'Destinatario'),
                'carrier' => $s->carrier ?: 'USPS',
                'service' => $s->service,
                'tracking_code' => $s->tracking_code,
                'tracking_status' => $s->tracking_status,
                'purchased_at' => $s->purchased_at?->toIso8601String(),
                'printed_at' => $s->printed_at?->toIso8601String(),
            ]);

        return response()->json([
            'data' => [
                'mode' => $mode,
                'active_key_configured' => $setting?->activeApiKey() !== null,
                'eligible_shipments' => $eligible,
                'scan_forms' => $scanForms,
            ],
        ]);
    }

    public function create(Request $request, StoreContext $context, EasyPostClient $client, AuditTrailService $audit)
    {
        $data = $request->validate([
            'shipment_ids' => ['required', 'array', 'min:1', 'max:100'],
            'shipment_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);

        $storeId = $context->store()->id;
        $setting = ShippingSetting::where('store_id', $storeId)->first();
        $apiKey = $setting?->activeApiKey();
        if (! $apiKey) {
            return response()->json(['message' => 'Configura tu API Key de EasyPost en Envíos → Config antes de generar un lote SCAN Form.'], 422);
        }

        $mode = $setting->mode === 'production' ? 'production' : 'test';
        $manifestedIds = ShippingScanForm::where('store_id', $storeId)
            ->where('mode', $mode)
            ->whereIn('status', ['creating', 'created'])
            ->pluck('shipment_ids')
            ->flatten()
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values()
            ->all();

        $shipments = $this->eligibleUspsQuery($storeId, $mode, $manifestedIds)
            ->whereIn('id', $data['shipment_ids'])
            ->get();

        if ($shipments->isEmpty()) {
            return response()->json(['message' => 'Selecciona al menos 1 etiqueta USPS pendiente de despacho (sin SCAN Form previo ni escaneo en tránsito).'], 422);
        }

        try {
            $res = $client->createScanForm($apiKey, $shipments->pluck('easypost_shipment_id')->all());
        } catch (EasyPostRejected $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        $scanForm = ShippingScanForm::create([
            'store_id' => $storeId,
            'created_by_user_id' => $request->user()?->id,
            'mode' => $mode,
            'carrier' => 'USPS',
            'easypost_scan_form_id' => $res['id'] ?? null,
            'easypost_batch_id' => $res['batch_id'] ?? null,
            'status' => (string) ($res['status'] ?? 'created'),
            'form_url' => $res['form_url'] ?? null,
            'form_file_type' => $res['form_file_type'] ?? null,
            'message' => $res['message'] ?? null,
            'shipment_ids' => $shipments->pluck('id')->values()->all(),
            'tracking_codes' => is_array($res['tracking_codes'] ?? null)
                ? array_values($res['tracking_codes'])
                : $shipments->pluck('tracking_code')->filter()->values()->all(),
            'shipments_count' => $shipments->count(),
            'address' => is_array($res['address'] ?? null) ? $res['address'] : null,
        ]);

        $audit->record('shipping.scan_form.created', $scanForm, after: [
            'easypost_scan_form_id' => $scanForm->easypost_scan_form_id,
            'easypost_batch_id' => $scanForm->easypost_batch_id,
            'shipments_count' => $scanForm->shipments_count,
            'status' => $scanForm->status,
        ], actor: $request->user());

        return response()->json(['data' => $scanForm], 201);
    }

    public function refresh(Request $request, StoreContext $context, EasyPostClient $client)
    {
        $storeId = $context->store()->id;
        $scanForm = ShippingScanForm::where('store_id', $storeId)
            ->findOrFail($request->route('scanForm'));

        if (! $scanForm->easypost_scan_form_id) {
            return response()->json(['message' => 'Este lote no tiene un ID de SCAN Form en EasyPost.'], 422);
        }

        $setting = ShippingSetting::where('store_id', $storeId)->first();
        $apiKey = $scanForm->mode === 'production'
            ? ($setting?->production_api_key_encrypted ? Crypt::decryptString($setting->production_api_key_encrypted) : null)
            : ($setting?->test_api_key_encrypted ? Crypt::decryptString($setting->test_api_key_encrypted) : null);

        if (! $apiKey) {
            return response()->json(['message' => 'No hay API Key configurada para este modo.'], 422);
        }

        try {
            $res = $client->getScanForm($apiKey, $scanForm->easypost_scan_form_id);
        } catch (EasyPostRejected $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        $scanForm->forceFill([
            'status' => (string) ($res['status'] ?? $scanForm->status),
            'form_url' => $res['form_url'] ?? $scanForm->form_url,
            'form_file_type' => $res['form_file_type'] ?? $scanForm->form_file_type,
            'easypost_batch_id' => $res['batch_id'] ?? $scanForm->easypost_batch_id,
            'message' => $res['message'] ?? $scanForm->message,
        ])->save();

        return response()->json(['data' => $scanForm->fresh()]);
    }

    /**
     * @param  array<int, int>  $excludeIds
     */
    private function eligibleUspsQuery(int $storeId, string $mode, array $excludeIds = []): Builder
    {
        return Shipment::query()
            ->where('store_id', $storeId)
            ->where('mode', $mode)
            ->where('status', 'purchased')
            ->whereNotNull('easypost_shipment_id')
            ->whereRaw('UPPER(COALESCE(carrier, "")) LIKE ?', ['USPS%'])
            ->where(fn (Builder $q) => $q->whereNull('tracking_status')
                ->orWhereIn('tracking_status', ['unknown', 'pre_transit']))
            ->where(fn (Builder $q) => $q->whereNull('refund_status')
                ->orWhereNotIn('refund_status', ['submitted', 'refunded']))
            ->whereDoesntHave('order', fn (Builder $o) => $o->whereNotNull('shipped_at'))
            ->when($excludeIds !== [], fn (Builder $q) => $q->whereNotIn('id', $excludeIds));
    }
}
