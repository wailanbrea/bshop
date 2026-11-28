<?php

namespace App\Http\Controllers;

use App\Models\Shipment;
use App\Models\ShipmentEvent;
use App\Models\ShippingSetting;
use Illuminate\Http\Request;

class EasyPostWebhookController extends Controller
{
    public function receive(Request $request)
    {
        $rawBody = $request->getContent();
        $signatureHeader = (string) $request->header('X-Hmac-Signature', '');

        $secrets = ShippingSetting::whereNotNull('webhook_secret_encrypted')->get()
            ->map(fn (ShippingSetting $s) => $s->webhookSecret())
            ->filter()
            ->values();

        if ($secrets->isNotEmpty()) {
            $valid = false;
            foreach ($secrets as $secret) {
                $expected = 'hmac-sha256-hex='.hash_hmac('sha256', $rawBody, $secret);
                if ($signatureHeader !== '' && hash_equals($expected, $signatureHeader)) {
                    $valid = true;
                    break;
                }
            }
            if (! $valid) {
                return response()->json(['message' => 'Invalid signature'], 403);
            }
        }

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
        if (! empty($result['shipment_id'])) {
            $shipment = Shipment::where('easypost_shipment_id', (string) $result['shipment_id'])->first();
        }
        if (! $shipment && $trackingCode) {
            $shipment = Shipment::where('tracking_code', $trackingCode)->orderByDesc('id')->first();
        }

        ShipmentEvent::create([
            'shipment_id' => $shipment?->id,
            'provider' => 'easypost',
            'event_id' => $eventId,
            'event_type' => $eventType,
            'tracking_code' => $trackingCode,
            'status' => $status,
            'payload' => $payload,
            'received_at' => now(),
        ]);

        if ($shipment) {
            if (str_starts_with($eventType, 'tracker.') && $status) {
                $shipment->tracking_status = $status;
                if (! empty($result['public_url'])) {
                    $shipment->tracker_public_url = (string) $result['public_url'];
                }
                $shipment->save();
            } elseif (str_starts_with($eventType, 'refund.') && $status) {
                $shipment->refund_status = $status;
                if ($status === 'refunded') {
                    $shipment->status = 'voided';
                    $shipment->voided_at = $shipment->voided_at ?? now();
                }
                $shipment->save();
            }
        }

        return response()->json(['ok' => true]);
    }
}
