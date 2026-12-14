<?php

namespace App\Domain\Sales;

use App\Models\SalesOrder;
use App\Models\Shipment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class BasketShipping
{
    public const ISSUES = ['failure', 'error', 'return_to_sender', 'cancelled', 'exception'];

    // Match Envíos: prefer evidence of dispatch, then the newest valid production label.
    public static function attach($query, string $filter = ''): void
    {
        $scans = Shipment::DISPATCHED_TRACKING_STATUSES;
        $slots = implode(',', array_fill(0, count($scans), '?'));
        $query->leftJoin('shipments as parcel', fn ($join) => $join->whereRaw(
            "parcel.id = (SELECT s.id FROM shipments s WHERE s.store_id = orders.store_id
             AND s.order_id = orders.id AND s.mode = 'production' AND s.status = 'purchased'
             ORDER BY CASE WHEN s.tracking_status IN ($slots) THEN 0 ELSE 1 END,
             COALESCE(s.purchased_at,s.created_at) DESC, s.id DESC LIMIT 1)", $scans
        ))->addSelect('parcel.id as label_id', 'parcel.tracking_code', 'parcel.tracking_status',
            'parcel.carrier', 'parcel.service', 'parcel.printed_at', 'parcel.purchased_at',
            'parcel.created_at as label_created', 'parcel.tracker_public_url', 'parcel.label_url');

        $manual = "orders.shipped_at IS NOT NULL AND EXISTS (SELECT 1 FROM audit_logs a
            WHERE a.entity_type = 'orders' AND a.event = 'basket.dispatched' AND a.entity_id = CAST(orders.id AS CHAR))";
        $query->selectRaw("CASE WHEN $manual THEN 1 ELSE 0 END AS manual_dispatch");
        $grammar = DB::connection()->getQueryGrammar();
        $address = ["TRIM(c.full_name) <> ''"];
        foreach (['line1', 'city', 'state', 'postal_code'] as $field) {
            $value = $grammar->wrap("c.shipping_address->$field");
            if ($field === 'line1') {
                $value = "COALESCE(NULLIF($value, ''), c.address)";
            }
            $address[] = "TRIM($value) <> ''";
        }
        $ready = 'CASE WHEN '.implode(' AND ', $address).' THEN 1 ELSE 0 END';
        $query->selectRaw("$ready AS address_ready");
        $dispatched = "(COALESCE(parcel.tracking_status,'') IN ($slots) OR ($manual))";
        if ($filter === 'shipped') {
            $query->whereRaw($dispatched, $scans);
        } elseif (in_array($filter, ['no_label', 'waiting_address', 'label', 'dispatch_pending'], true)) {
            $query->whereRaw("NOT $dispatched", $scans);
            if (in_array($filter, ['no_label', 'waiting_address'], true)) {
                $query->whereNull('parcel.id')->whereRaw("$ready = ?", [$filter === 'no_label' ? 1 : 0]);
            } else {
                $query->whereNotNull('parcel.id')->where(fn ($q) => $q->whereNull('parcel.tracking_status')
                    ->orWhereNotIn('parcel.tracking_status', self::ISSUES));
                $filter === 'label' ? $query->whereNull('parcel.printed_at') : $query->whereNotNull('parcel.printed_at');
            }
        } elseif ($filter === 'transit') {
            $query->whereIn('parcel.tracking_status', ['in_transit', 'out_for_delivery', 'available_for_pickup']);
        } elseif ($filter === 'delivered') {
            $query->where('parcel.tracking_status', 'delivered');
        } elseif ($filter === 'incident') {
            $query->whereIn('parcel.tracking_status', self::ISSUES);
        }
    }

    public static function summary(SalesOrder $row): array
    {
        $source = in_array($row->tracking_status, Shipment::DISPATCHED_TRACKING_STATUSES, true)
            ? 'carrier' : ($row->manual_dispatch ? 'manual' : null);
        return [
            'id' => $row->label_id, 'carrier' => $row->carrier, 'service' => $row->service,
            'tracking_code' => $row->tracking_code, 'tracking_status' => $row->tracking_status,
            'printed_at' => self::iso($row->printed_at), 'purchased_at' => self::iso($row->purchased_at ?? $row->label_created),
            'source' => $source, 'unverified' => ! $source && (bool) $row->shipped_at,
            'address_ready' => (bool) $row->address_ready,
        ];
    }

    private static function iso($date): ?string
    {
        return $date ? CarbonImmutable::parse($date)->toIso8601String() : null;
    }

    public static function detail(SalesOrder $order, array $data): array
    {
        $query = SalesOrder::where('orders.store_id', $order->store_id)->where('orders.id', $order->id)
            ->leftJoin('customers as c', 'c.id', '=', 'orders.customer_id')->select('orders.*');
        self::attach($query);
        $row = $query->firstOrFail();
        $info = self::summary($row);
        $invoice = $data['invoice'];
        $paid = OrderSettlement::isPaid($order, $invoice?->id, $data['pending_total']);
        $payment = DB::table('order_payments as op')->join('payments as p', 'p.id', '=', 'op.payment_id')
            ->where('op.order_id', $order->id)->where('p.status', 'confirmed')->max(DB::raw('COALESCE(p.paid_at,p.created_at)'));
        if (! $payment && $invoice) {
            $payment = DB::table('payment_allocations as a')->join('payments as p', 'p.id', '=', 'a.payment_id')
                ->where('a.invoice_id', $invoice->id)->where('p.status', 'confirmed')->max(DB::raw('COALESCE(p.paid_at,p.created_at)'));
        }
        $sent = $invoice ? DB::table('invoice_deliveries')->where('invoice_id', $invoice->id)
            ->whereIn('status', ['sent', 'delivered', 'read'])->orderByDesc('created_at')->first() : null;
        $events = $row->label_id ? DB::table('shipment_events')->where('shipment_id', $row->label_id)
            ->where('event_type', 'tracker.updated')->orderBy('received_at')->get(['status', 'received_at'])
            ->map(fn ($event) => ['status' => $event->status, 'at' => self::iso($event->received_at)]) : [];
        return $info + [
            'paid' => $paid, 'paid_at' => $paid ? self::iso($payment) : null,
            'issued_at' => $invoice ? self::iso(DB::table('invoices')->where('id', $invoice->id)->value('issued_at')) : null,
            'sent' => (bool) $sent, 'sent_at' => self::iso($sent?->sent_at ?? $sent?->delivered_at ?? $sent?->read_at),
            'tracker_public_url' => $row->tracker_public_url, 'label_url' => $row->label_url, 'events' => $events,
        ];
    }
}
