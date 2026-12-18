<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Business\StoreContext;
use App\Domain\Sales\BasketService;
use App\Domain\Sales\BasketShipping;
use App\Domain\Sales\OperationalWeek;
use App\Domain\Sales\OrderSettlement;
use App\Domain\Sales\SalesService;
use App\Http\Controllers\Controller;
use App\Models\BusinessProfile;
use App\Models\SalesOrder;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BasketController extends Controller
{
    public function index(Request $request, StoreContext $context)
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'filter' => ['nullable', 'in:all,open,without_deposit,invoiced,invoice_sent,paid,shipped,cancelled,no_label,waiting_address,label,dispatch_pending,transit,delivered,incident'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'in:4,16,36'],
            'week' => ['nullable', 'regex:/^(current|\d{4}-\d{2}-\d{2})$/'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $paid = "(SELECT COALESCE(SUM(p.amount),0) FROM order_payments op JOIN payments p ON p.id=op.payment_id WHERE op.order_id=orders.id AND p.status='confirmed')";
        $paid = "(CASE WHEN source.invoice_id IS NULL THEN $paid ELSE (SELECT COALESCE(SUM(a.amount),0) FROM payment_allocations a JOIN payments p ON p.id=a.payment_id LEFT JOIN order_payments op ON op.payment_id=p.id LEFT JOIN credit_applications ca ON ca.payment_allocation_id=a.id WHERE (ca.target_order_id=orders.id OR (ca.id IS NULL AND op.order_id=orders.id)) AND NOT EXISTS(SELECT 1 FROM credit_application_reversals cv WHERE cv.credit_application_id=ca.id) AND a.invoice_id=source.invoice_id AND p.status='confirmed')-(SELECT COALESCE(SUM(r.amount),0) FROM payment_allocation_releases r JOIN payments p ON p.id=r.payment_id WHERE r.order_id=orders.id AND p.status='confirmed' AND NOT EXISTS(SELECT 1 FROM return_adjustment_reversals av WHERE av.adjustment_id=r.adjustment_id)) END)";
        $net = '(orders.grand_total-(SELECT COALESCE(SUM(c.amount),0) FROM return_adjustments c WHERE c.order_id=orders.id AND NOT EXISTS(SELECT 1 FROM return_adjustment_reversals av WHERE av.adjustment_id=c.id)))';
        $query = SalesOrder::where('orders.store_id', $context->store()->id)->where('order_kind', 'reservation')
            ->leftJoin('customers as c', 'c.id', '=', 'orders.customer_id')->leftJoin('invoice_orders as source', 'source.order_id', '=', 'orders.id')->leftJoin('invoices as i', 'i.id', '=', 'source.invoice_id')
            ->select('orders.*', 'c.full_name as live_name', 'c.phone as live_phone', 'i.id as invoice_id', 'i.status as invoice_status')->selectRaw($paid.' as paid_amount')->withCount('items')->withSum('items as quantity_count', 'quantity');
        if (! empty($data['from']) || ! empty($data['to'])) {
            $tz = OperationalWeek::timezone();
            $dbTz = (string) config('app.timezone', 'UTC');
            if (! empty($data['from'])) {
                $fromDb = CarbonImmutable::createFromFormat('!Y-m-d', $data['from'], $tz)->startOfDay()->setTimezone($dbTz);
                $query->where('orders.created_at', '>=', $fromDb->format('Y-m-d H:i:s'));
            }
            if (! empty($data['to'])) {
                $toDb = CarbonImmutable::createFromFormat('!Y-m-d', $data['to'], $tz)->endOfDay()->setTimezone($dbTz);
                $query->where('orders.created_at', '<=', $toDb->format('Y-m-d H:i:s'));
            }
        } elseif (! empty($data['week'])) {
            $weekRange = $data['week'] === 'current'
                ? OperationalWeek::current()
                : OperationalWeek::fromWeekKey($data['week']);
            $query->whereBetween('orders.created_at', [
                $weekRange['start_db']->format('Y-m-d H:i:s'),
                $weekRange['end_db']->format('Y-m-d H:i:s'),
            ]);
        }
        BasketShipping::attach($query, $data['filter'] ?? 'open');
        if (! empty($data['q'])) {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($data['q'])).'%';
            $query->where(fn ($q) => $q->whereRaw("c.full_name LIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("c.phone LIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("basket_number LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("parcel.tracking_code LIKE ? ESCAPE '!'", [$pattern]));
        }
        $filter = $data['filter'] ?? 'open';
        if ($filter === 'cancelled') {
            $query->where('orders.status', 'cancelled');
        } elseif ($filter !== 'all') {
            $query->where('orders.status', '!=', 'cancelled');
        }
        if ($filter === 'open') {
            $query->whereNull('closed_at');
        }
        if ($filter === 'without_deposit') {
            $query->whereRaw($paid.' = 0');
        }
        if (in_array($filter, ['paid', 'no_label', 'waiting_address'], true)) {
            $query->where(fn ($q) => $q->where('i.status', 'paid')->orWhere(fn ($p) => $p->whereRaw('ROUND('.$paid.',4) >= ROUND('.$net.',4)')->where(fn ($kind) => $kind->whereRaw($net.' > 0')->orWhereNotNull('i.id'))));
        }
        if ($filter === 'invoiced') {
            $query->whereNotNull('i.id');
        }
        if ($filter === 'invoice_sent') {
            $query->whereExists(fn ($q) => $q->selectRaw('1')->from('invoice_deliveries')->whereColumn('invoice_id', 'i.id')->whereIn('status', ['sent', 'delivered', 'read']));
        }
        $hasPeriodFilter = ! empty($data['from']) || ! empty($data['to']) || ! empty($data['week']);
        if ($hasPeriodFilter) {
            $query->orderByRaw("CASE WHEN orders.basket_number REGEXP '^[0-9]+$' THEN 0 ELSE 1 END ASC")
                ->orderByRaw('CAST(orders.basket_number AS UNSIGNED) ASC')
                ->orderBy('orders.id');
        } else {
            $query->orderByDesc('orders.id');
        }
        $page = $query->paginate($data['per_page'] ?? 24);
        $sends = DB::table('invoice_deliveries')->whereIn('invoice_id', $page->getCollection()->pluck('invoice_id')->filter())
            ->orderByRaw("CASE WHEN status IN ('sent','delivered','read') THEN 0 ELSE 1 END")
            ->orderByDesc('created_at')->orderByDesc('id')->get()->unique('invoice_id')->keyBy('invoice_id');
        $orderIds = $page->getCollection()->pluck('id')->all();
        $invoiceIds = $page->getCollection()->pluck('invoice_id')->filter()->values()->all();
        $paidAtByOrder = empty($orderIds) ? collect() : DB::table('order_payments as op')
            ->join('payments as p', 'p.id', '=', 'op.payment_id')
            ->whereIn('op.order_id', $orderIds)
            ->where('p.status', 'confirmed')
            ->groupBy('op.order_id')
            ->selectRaw('op.order_id, MAX(COALESCE(p.paid_at, p.created_at)) as last_paid_at')
            ->pluck('last_paid_at', 'op.order_id');
        $paidAtByInvoice = empty($invoiceIds) ? collect() : DB::table('payment_allocations as a')
            ->join('payments as p', 'p.id', '=', 'a.payment_id')
            ->whereIn('a.invoice_id', $invoiceIds)
            ->where('p.status', 'confirmed')
            ->groupBy('a.invoice_id')
            ->selectRaw('a.invoice_id, MAX(COALESCE(p.paid_at, p.created_at)) as last_paid_at')
            ->pluck('last_paid_at', 'a.invoice_id');
        $cards = $page->getCollection()->map(function ($o) use ($sends, $paidAtByOrder, $paidAtByInvoice) {
            $position = OrderSettlement::position($o, $o->invoice_id);
            $paid = $position['paid_total'];
            $isPaid = OrderSettlement::isPaid($o, $o->invoice_id, $position['pending_total']);
            $rawPaidAt = $paidAtByOrder->get($o->id) ?: ($o->invoice_id ? $paidAtByInvoice->get($o->invoice_id) : null);
            $paidAtIso = $rawPaidAt ? CarbonImmutable::parse((string) $rawPaidAt)->toIso8601String() : null;

            $shipping = BasketShipping::summary($o);
            return ['id' => $o->id, 'number' => $o->basket_number ?: (string) $o->id, 'created_at' => $o->created_at?->toIso8601String(), 'paid_at' => $paidAtIso, 'customer_id' => $o->customer_id, 'customer_name' => $o->live_name ?: ($o->customer_snapshot['full_name'] ?? 'Cliente'), 'phone' => $o->live_phone, 'items_count' => $o->items_count, 'quantity_count' => bcadd((string) ($o->quantity_count ?? '0'), '0', 4), 'total' => $position['net_total'], 'original_total' => $o->grand_total, 'return_credit_total' => $position['return_credit_total'], 'credit_available' => $position['credit_available'], 'deposit' => $paid, 'pending' => $o->status === 'cancelled' ? '0.0000' : $position['pending_total'], 'currency' => $o->currency, 'status' => $o->status, 'closed' => (bool) $o->closed_at, 'invoice_id' => $o->invoice_id ? (int) $o->invoice_id : null, 'invoice_generated' => (bool) $o->invoice_id, 'whatsapp_status' => $sends->get($o->invoice_id)?->status, 'paid' => $isPaid, 'shipped' => (bool) $shipping['source'], 'shipping' => $shipping, 'version' => $o->lock_version];
        });

        return response()->json(['data' => $cards, 'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total(), 'per_page' => $page->perPage()]]);
    }

    public function create(Request $request, StoreContext $context, BasketService $service)
    {
        $result = $service->create($context, $request->all(), $request->user());

        return response()->json(['data' => $result], $result['replay'] ? 200 : 201);
    }

    public function preview(Request $request, StoreContext $context, BasketService $service)
    {
        return response()->json(['data' => $service->preview($context, (int) $request->route('order'), $request->all(), $request->user())]);
    }

    public function save(Request $request, StoreContext $context, BasketService $service)
    {
        return response()->json(['data' => $service->save($context, (int) $request->route('order'), $request->all(), $request->user())]);
    }

    public function number(Request $request, StoreContext $context, BasketService $service)
    {
        return response()->json(['data' => $service->number($context, (int) $request->route('order'), $request->all(), $request->user())]);
    }

    public function dispatch(Request $request, StoreContext $context, BasketService $service)
    {
        return response()->json(['data' => $service->dispatch($context, (int) $request->route('order'), $request->all(), $request->user())]);
    }

    public function moveToCurrentWeek(Request $request, StoreContext $context, BasketService $service)
    {
        return response()->json(['data' => $service->moveToCurrentWeek($context, (int) $request->route('order'), $request->all(), $request->user())]);
    }

    public function dashboard(Request $request, StoreContext $context)
    {
        $data = $request->validate([
            'week' => ['nullable', 'regex:/^(current|\d{4}-\d{2}-\d{2})$/'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $profile = BusinessProfile::current();
        $tz = OperationalWeek::timezone($profile->timezone);
        $dbTz = (string) config('app.timezone', 'UTC');
        $currentWeek = OperationalWeek::current($tz);

        $mode = 'week';
        if (! empty($data['from']) || ! empty($data['to'])) {
            $mode = 'custom';
            $startLocal = ! empty($data['from'])
                ? CarbonImmutable::createFromFormat('!Y-m-d', $data['from'], $tz)->startOfDay()
                : $currentWeek['start_local'];
            $endLocal = ! empty($data['to'])
                ? CarbonImmutable::createFromFormat('!Y-m-d', $data['to'], $tz)->endOfDay()
                : $startLocal->addDays(6)->endOfDay();
            if ($endLocal->lt($startLocal)) {
                [$startLocal, $endLocal] = [$endLocal->startOfDay(), $startLocal->endOfDay()];
            }
            // Cap custom range to 90 days for chart readability
            if ($startLocal->diffInDays($endLocal) > 90) {
                $endLocal = $startLocal->addDays(90)->endOfDay();
            }
            $selectedWeek = OperationalWeek::forDate($startLocal, $tz);
            $startDb = $startLocal->setTimezone($dbTz);
            $endDb = $endLocal->setTimezone($dbTz);
            $label = $startLocal->format('d/m/Y').' – '.$endLocal->format('d/m/Y');
        } else {
            $selectedWeek = (! empty($data['week']) && $data['week'] !== 'current')
                ? OperationalWeek::fromWeekKey($data['week'], $tz)
                : $currentWeek;
            $startLocal = $selectedWeek['start_local'];
            $endLocal = $selectedWeek['end_local'];
            $startDb = $selectedWeek['start_db'];
            $endDb = $selectedWeek['end_db'];
            $label = $selectedWeek['label'].' · 11:59 PM';
        }

        $storeId = $context->store()->id;

        // Last 8 operational weeks (Fri -> Thu 23:59)
        $anchorWeek = $selectedWeek['start_local']->gt($currentWeek['start_local'])
            ? $selectedWeek
            : $currentWeek;
        $trendWeeks = [];
        for ($i = 7; $i >= 0; $i--) {
            $wk = OperationalWeek::forDate($anchorWeek['start_local']->subWeeks($i), $tz);
            $trendWeeks[$wk['week_key']] = [
                'week_key' => $wk['week_key'],
                'label' => $wk['label'],
                'count' => 0,
                'paid' => 0,
                'shipped' => 0,
                'total_amount' => '0.0000',
                'is_selected' => $mode === 'week' && $wk['week_key'] === $selectedWeek['week_key'],
                'is_current' => $wk['week_key'] === $currentWeek['week_key'],
            ];
        }
        $firstTrendWeek = OperationalWeek::forDate($anchorWeek['start_local']->subWeeks(7), $tz);

        // Single SQL query covering both the selected range and the 8-week trend (zero N+1!)
        $fetchStartDb = $startDb->lt($firstTrendWeek['start_db']) ? $startDb : $firstTrendWeek['start_db'];
        $fetchEndDb = $endDb->gt($anchorWeek['end_db']) ? $endDb : $anchorWeek['end_db'];

        $baseQuery = DB::table('orders')
            ->where('orders.store_id', $storeId)
            ->where('orders.order_kind', 'reservation')
            ->where('orders.status', '!=', 'cancelled')
            ->whereBetween('orders.created_at', [
                $fetchStartDb->format('Y-m-d H:i:s'),
                $fetchEndDb->format('Y-m-d H:i:s'),
            ])
            ->leftJoin('invoice_orders as source', 'source.order_id', '=', 'orders.id')
            ->select(
                'orders.id',
                'orders.grand_total',
                'orders.created_at',
                'orders.closed_at',
                'orders.shipped_at',
                'source.invoice_id'
            );

        $rows = OrderSettlement::withPaymentAmounts($baseQuery)
            ->orderBy('orders.created_at')
            ->get();

        $dayNames = [0 => 'Dom', 1 => 'Lun', 2 => 'Mar', 3 => 'Mié', 4 => 'Jue', 5 => 'Vie', 6 => 'Sáb'];
        $dailyMap = [];
        for ($cursor = $startLocal->startOfDay(); $cursor->lte($endLocal); $cursor = $cursor->addDay()) {
            $key = $cursor->format('Y-m-d');
            $dailyMap[$key] = [
                'date' => $key,
                'label' => ($dayNames[$cursor->dayOfWeek] ?? '').' '.$cursor->day,
                'count' => 0,
                'paid' => 0,
                'shipped' => 0,
                'total_amount' => '0.0000',
            ];
        }

        $totalPackages = 0;
        $paidPackages = 0;
        $invoicedPackages = 0;
        $shippedPackages = 0;
        $openPackages = 0;
        $totalAmount = '0.0000';
        $paidAmount = '0.0000';
        $pendingAmount = '0.0000';

        foreach ($rows as $o) {
            $created = $o->created_at
                ? CarbonImmutable::parse((string) $o->created_at, $dbTz)
                : CarbonImmutable::now($dbTz);
            $netTotal = bcadd((string) ($o->net_total ?? $o->grand_total ?? '0'), '0', 4);
            $paidTotal = bcadd((string) ($o->paid_total ?? '0'), '0', 4);
            $pendingTotal = bcsub($netTotal, $paidTotal, 4);
            if (bccomp($pendingTotal, '0', 4) < 0) {
                $pendingTotal = '0.0000';
            }
            $invoiceId = $o->invoice_id ? (int) $o->invoice_id : null;
            $isPaid = bccomp($paidTotal, $netTotal, 4) >= 0 && ($invoiceId !== null || bccomp((string) $o->grand_total, '0', 4) > 0);
            $isShipped = (bool) $o->shipped_at;

            if ($created->gte($startDb) && $created->lte($endDb)) {
                $totalPackages++;
                if ($isPaid) {
                    $paidPackages++;
                }
                if ($invoiceId !== null) {
                    $invoicedPackages++;
                }
                if ($isShipped) {
                    $shippedPackages++;
                }
                if (! $o->closed_at) {
                    $openPackages++;
                }

                $totalAmount = bcadd($totalAmount, $netTotal, 4);
                $paidAmount = bcadd($paidAmount, $paidTotal, 4);
                $pendingAmount = bcadd($pendingAmount, $pendingTotal, 4);

                $localDate = $created->setTimezone($tz)->format('Y-m-d');
                if (isset($dailyMap[$localDate])) {
                    $dailyMap[$localDate]['count']++;
                    if ($isPaid) {
                        $dailyMap[$localDate]['paid']++;
                    }
                    if ($isShipped) {
                        $dailyMap[$localDate]['shipped']++;
                    }
                    $dailyMap[$localDate]['total_amount'] = bcadd($dailyMap[$localDate]['total_amount'], $netTotal, 4);
                }
            }

            if ($created->gte($firstTrendWeek['start_db']) && $created->lte($anchorWeek['end_db'])) {
                $wkKey = OperationalWeek::forDate($created, $tz)['week_key'];
                if (isset($trendWeeks[$wkKey])) {
                    $trendWeeks[$wkKey]['count']++;
                    if ($isPaid) {
                        $trendWeeks[$wkKey]['paid']++;
                    }
                    if ($isShipped) {
                        $trendWeeks[$wkKey]['shipped']++;
                    }
                    $trendWeeks[$wkKey]['total_amount'] = bcadd($trendWeeks[$wkKey]['total_amount'], $netTotal, 4);
                }
            }
        }

        return response()->json([
            'data' => [
                'period' => [
                    'mode' => $mode,
                    'week_key' => $selectedWeek['week_key'],
                    'from' => $startLocal->format('Y-m-d'),
                    'to' => $endLocal->format('Y-m-d'),
                    'label' => $label,
                    'timezone' => $tz,
                    'current_week_key' => $currentWeek['week_key'],
                    'is_current_week' => $mode === 'week' && $selectedWeek['week_key'] === $currentWeek['week_key'],
                    'prev_week_key' => $selectedWeek['start_local']->subWeek()->format('Y-m-d'),
                    'next_week_key' => $selectedWeek['start_local']->addWeek()->format('Y-m-d'),
                ],
                'summary' => [
                    'total_packages' => $totalPackages,
                    'paid_packages' => $paidPackages,
                    'invoiced_packages' => $invoicedPackages,
                    'shipped_packages' => $shippedPackages,
                    'open_packages' => $openPackages,
                    'total_amount' => $totalAmount,
                    'paid_amount' => $paidAmount,
                    'pending_amount' => $pendingAmount,
                    'currency' => $profile->default_currency ?: 'USD',
                ],
                'daily' => array_values($dailyMap),
                'weekly_trend' => array_values($trendWeeks),
            ],
        ]);
    }

    public function recovery(Request $request, StoreContext $context, SalesService $sales)
    {
        $data = $request->validate(['operation' => ['required', 'in:create,save,number,dispatch']]);
        $record = DB::table('idempotency_requests')->where('operation', 'baskets.'.$data['operation'])->where('request_key', $request->route('key'))->where('status', 'completed')->firstOrFail();
        $result = json_decode($record->response_data, true, flags: JSON_THROW_ON_ERROR);
        abort_unless(($result['_identity'][0] ?? null) === $request->user()->id && ($result['_identity'][1] ?? null) === $context->store()->id, 404);

        return response()->json(['data' => ['order' => $sales->present(SalesOrder::where('store_id', $context->store()->id)->findOrFail($result['order']['id'])), 'replay' => true]]);
    }
}
