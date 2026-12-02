<?php

namespace App\Http\Controllers;

use App\Models\SalesOrder;
use App\Models\Shipment;
use App\Models\ShipmentEvent;
use App\Models\ShippingSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EasyPostWebhookController extends Controller
{
    public function receive(Request $request)
    {
        $rawBody = $request->getContent();
        $signatureHeader = (string) $request->header('X-Hmac-Signature', '');

        $signatureV2 = $request->header('X-Hmac-Signature-V2');
        $signed = $rawBody;
        if ($signatureV2 !== null) {
            $timestamp = (string) $request->header('X-Timestamp');
            $path = (string) $request->header('X-Path');
            $sent = \DateTimeImmutable::createFromFormat(DATE_RFC2822, $timestamp);
            abort_unless($sent && $path === $request->getPathInfo() && now()->timestamp - $sent->getTimestamp() <= 60 && $sent->getTimestamp() - now()->timestamp <= 30, 403);
            $signed = $timestamp.$request->method().$path.$rawBody;
            $signatureHeader = $signatureV2;
        }
        $storeIds = ShippingSetting::whereNotNull('webhook_secret_encrypted')->get()
            ->filter(function (ShippingSetting $setting) use ($signed, $signatureHeader) {
                $secret = $setting->webhookSecret();

                return $secret && hash_equals('hmac-sha256-hex='.hash_hmac('sha256', $signed, $secret), strtolower($signatureHeader));
            })->pluck('store_id');
        abort_if($storeIds->isEmpty(), 403, 'Invalid signature');

        $payload = $request->json()->all();
        $eventId = (string) ($payload['id'] ?? '');
        $eventType = (string) ($payload['description'] ?? 'unknown');
        $result = is_array($payload['result'] ?? null) ? $payload['result'] : [];
        $trackingCode = isset($result['tracking_code']) ? (string) $result['tracking_code'] : null;
        $status = isset($result['status']) ? (string) $result['status'] : null;

        if ($eventId === '') {
            return response()->json(['ok' => true]);
        }

        if (ShipmentEvent::where('event_id', $eventId)->exists()) {
            return response()->json(['ok' => true, 'duplicate' => true]);
        }

        $shipment = null;
        $mode = $payload['mode'] ?? $result['mode'] ?? null;
        if (! in_array($mode, ['production', 'test'], true)) {
            return response()->json(['ok' => true]);
        }
        $scope = Shipment::whereIn('store_id', $storeIds)->where('mode', $mode);
        if (! empty($result['shipment_id'])) {
            $shipment = (clone $scope)->where('easypost_shipment_id', (string) $result['shipment_id'])->first();
        } elseif ($eventType === 'tracker.updated' && ! empty($result['id'])) {
            $shipment = (clone $scope)->where('easypost_tracker_id', (string) $result['id'])->first();
        }
        if (! $shipment) {
            return response()->json(['ok' => true]);
        }

        DB::transaction(function () use ($shipment, $eventId, $eventType, $trackingCode, $status, $payload, $result) {
            if ($shipment->order_id) {
                SalesOrder::whereKey($shipment->order_id)->lockForUpdate()->first();
            }
            $shipment = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);
            if (ShipmentEvent::where('event_id', $eventId)->exists()) {
                return;
            }

            ShipmentEvent::create([
                'shipment_id' => $shipment->id,
                'provider' => 'easypost',
                'event_id' => $eventId,
                'event_type' => $eventType,
                'tracking_code' => $trackingCode,
                'status' => $status,
                'payload' => $payload,
                'received_at' => now(),
            ]);

            if ($eventType === 'tracker.updated' && $shipment->status === 'purchased') {
                $shipment->applyTracker($result);
            } elseif (str_starts_with($eventType, 'refund.') && in_array($status, ['submitted', 'refunded', 'rejected', 'not_applicable'], true)
                && ($shipment->status === 'purchased' || $shipment->refund_status === 'submitted')) {
                $shipment->refund_status = $status;
                if ($status === 'refunded') {
                    $shipment->status = 'voided';
                    $shipment->voided_at = $shipment->voided_at ?? now();
                } elseif ($status !== 'submitted') {
                    $shipment->status = 'purchased';
                    $shipment->voided_at = null;
                }
                $shipment->save();
            }
        });

        return response()->json(['ok' => true]);
    }
}
