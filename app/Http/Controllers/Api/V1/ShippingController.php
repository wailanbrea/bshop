<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Business\AuditTrailService;
use App\Domain\Business\StoreContext;
use App\Domain\Sales\OrderSettlement;
use App\Domain\Sales\WhatsAppTemplateDispatcher;
use App\Domain\Shipping\EasyPostClient;
use App\Domain\Shipping\EasyPostRejected;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\SalesOrder;
use App\Models\Shipment;
use App\Models\ShippingSetting;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ShippingController extends Controller
{
    private function defaultFromAddress(): array
    {
        return [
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
    }

    private function defaultPresets(): array
    {
        return [
            ['id' => 'poly-9x9-2lb', 'name' => 'Poly Bag 9×9 (2 lb)', 'length' => 9, 'width' => 9, 'height' => 1, 'weight_oz' => 32],
            ['id' => 'poly-9x8-2lb', 'name' => 'Poly Bag 9×8 (2 lb)', 'length' => 9, 'width' => 8, 'height' => 1, 'weight_oz' => 32],
            ['id' => 'poly-9x8-1lb', 'name' => 'Poly Bag 9×8 (1 lb)', 'length' => 9, 'width' => 8, 'height' => 1, 'weight_oz' => 16],
            ['id' => 'poly-8x8-1lb', 'name' => 'Poly Bag 8×8 (1 lb)', 'length' => 8, 'width' => 8, 'height' => 1, 'weight_oz' => 16],
            ['id' => 'poly-7x7-1lb', 'name' => 'Poly Bag 7×7 (1 lb)', 'length' => 7, 'width' => 7, 'height' => 1, 'weight_oz' => 16],
            ['id' => 'poly-9x9-3lb', 'name' => 'Poly Bag 9×9 (3 lb)', 'length' => 9, 'width' => 9, 'height' => 1, 'weight_oz' => 48],
            ['id' => 'default-box', 'name' => 'Caja estándar (6.5×10.5×1.5)', 'length' => 6.5, 'width' => 10.5, 'height' => 1.5, 'weight_oz' => 16],
            ['id' => 'box-medium', 'name' => 'Caja mediana (12×10×4)', 'length' => 12, 'width' => 10, 'height' => 4, 'weight_oz' => 32],
        ];
    }

    private function settingForStore(int $storeId): ShippingSetting
    {
        return ShippingSetting::firstOrCreate(
            ['store_id' => $storeId],
            [
                'provider' => 'easypost',
                'mode' => 'test',
                'label_format' => 'PDF',
                'label_size' => '4x6',
                'default_from_address' => $this->defaultFromAddress(),
                'package_presets' => $this->defaultPresets(),
            ]
        );
    }

    private function presentSettings(ShippingSetting $setting): array
    {
        return [
            'store_id' => $setting->store_id,
            'provider' => $setting->provider,
            'mode' => $setting->mode,
            'has_test_api_key' => ! empty($setting->test_api_key_encrypted),
            'has_production_api_key' => ! empty($setting->production_api_key_encrypted),
            'has_webhook_secret' => ! empty($setting->webhook_secret_encrypted),
            'active_key_configured' => $setting->activeApiKey() !== null,
            'label_format' => $setting->label_format ?: 'PDF',
            'label_size' => $setting->label_size ?: '4x6',
            'default_from_address' => $setting->default_from_address ?: $this->defaultFromAddress(),
            'package_presets' => $setting->package_presets ?: $this->defaultPresets(),
            'webhook_url' => url('/webhooks/easypost'),
        ];
    }

    public function showSettings(StoreContext $context)
    {
        $setting = $this->settingForStore($context->store()->id);

        return response()->json(['data' => $this->presentSettings($setting)]);
    }

    public function updateSettings(Request $request, StoreContext $context, AuditTrailService $audit)
    {
        $data = $request->validate([
            'mode' => ['required', 'in:test,production'],
            'test_api_key' => ['nullable', 'string', 'max:255'],
            'production_api_key' => ['nullable', 'string', 'max:255'],
            'webhook_secret' => ['nullable', 'string', 'max:255'],
            'clear_test_api_key' => ['sometimes', 'boolean'],
            'clear_production_api_key' => ['sometimes', 'boolean'],
            'clear_webhook_secret' => ['sometimes', 'boolean'],
            'label_format' => ['required', 'in:PDF,PNG,ZPL'],
            'label_size' => ['required', 'in:4x6'],
            'default_from_address' => ['required', 'array'],
            'default_from_address.name' => ['required', 'string', 'max:120'],
            'default_from_address.company' => ['nullable', 'string', 'max:120'],
            'default_from_address.street1' => ['required', 'string', 'max:160'],
            'default_from_address.street2' => ['nullable', 'string', 'max:160'],
            'default_from_address.city' => ['required', 'string', 'max:120'],
            'default_from_address.state' => ['required', 'string', 'max:60'],
            'default_from_address.zip' => ['required', 'string', 'max:30'],
            'default_from_address.country' => ['required', 'string', 'max:10'],
            'default_from_address.phone' => ['nullable', 'string', 'max:40'],
            'default_from_address.email' => ['nullable', 'email', 'max:190'],
            'package_presets' => ['nullable', 'array', 'max:20'],
            'package_presets.*.id' => ['required', 'string', 'max:60'],
            'package_presets.*.name' => ['required', 'string', 'max:120'],
            'package_presets.*.length' => ['required', 'numeric', 'min:0.1', 'max:120'],
            'package_presets.*.width' => ['required', 'numeric', 'min:0.1', 'max:120'],
            'package_presets.*.height' => ['required', 'numeric', 'min:0.1', 'max:120'],
            'package_presets.*.weight_oz' => ['required', 'numeric', 'min:0.1', 'max:2400'],
        ]);

        $setting = $this->settingForStore($context->store()->id);
        $setting->mode = $data['mode'];
        $setting->label_format = $data['label_format'];
        $setting->label_size = $data['label_size'];
        $setting->default_from_address = $data['default_from_address'];
        if (array_key_exists('package_presets', $data)) {
            $setting->package_presets = $data['package_presets'] ?? [];
        }

        if (! empty($data['clear_test_api_key'])) {
            $setting->test_api_key_encrypted = null;
        } elseif (! empty($data['test_api_key'])) {
            $setting->test_api_key_encrypted = Crypt::encryptString(trim($data['test_api_key']));
        }

        if (! empty($data['clear_production_api_key'])) {
            $setting->production_api_key_encrypted = null;
        } elseif (! empty($data['production_api_key'])) {
            $setting->production_api_key_encrypted = Crypt::encryptString(trim($data['production_api_key']));
        }

        if (! empty($data['clear_webhook_secret'])) {
            $setting->webhook_secret_encrypted = null;
        } elseif (! empty($data['webhook_secret'])) {
            $setting->webhook_secret_encrypted = Crypt::encryptString(trim($data['webhook_secret']));
        }

        $setting->save();
        $audit->record('shipping.settings.updated', $setting, after: [
            'mode' => $setting->mode,
            'label_format' => $setting->label_format,
            'has_test_api_key' => ! empty($setting->test_api_key_encrypted),
            'has_production_api_key' => ! empty($setting->production_api_key_encrypted),
        ], actor: $request->user());

        return response()->json(['data' => $this->presentSettings($setting)]);
    }

    public function testConnection(StoreContext $context, EasyPostClient $client)
    {
        $setting = $this->settingForStore($context->store()->id);
        $apiKey = $setting->activeApiKey();
        if (! $apiKey) {
            return response()->json(['message' => 'Configura primero la API Key de EasyPost para el modo activo ('.($setting->mode === 'production' ? 'Producción' : 'Pruebas').').'], 422);
        }

        try {
            $result = $client->testConnection($apiKey);

            return response()->json([
                'data' => [
                    'ok' => true,
                    'mode' => $setting->mode,
                    'message' => 'Conexión exitosa con EasyPost en modo '.($setting->mode === 'production' ? 'Producción' : 'Pruebas').'.',
                    'details' => $result,
                ],
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function pendingOrders(Request $request, StoreContext $context)
    {
        $storeId = $context->store()->id;
        $q = trim((string) $request->query('q', ''));
        $filter = (string) $request->query('filter', 'without_label');
        if (! in_array($filter, ['without_label', 'with_label', 'shipped', 'all'], true)) {
            $filter = 'without_label';
        }
        $payment = $request->query('payment');

        $baseQuery = fn () => SalesOrder::where('store_id', $storeId)
            ->whereIn('status', ['confirmed', 'fulfilled', 'reserved']);

        $hasLabel = fn ($sub) => $sub->selectRaw('1')->from('shipments')
            ->whereColumn('shipments.order_id', 'orders.id')
            ->where('shipments.mode', 'production')->where('shipments.status', 'purchased');
        $hasCarrierScan = fn ($sub) => $hasLabel($sub)->whereIn('shipments.tracking_status', Shipment::DISPATCHED_TRACKING_STATUSES);
        $manualDispatch = fn ($sub) => $sub->selectRaw('1')->from('audit_logs')
            ->where('entity_type', 'orders')->where('event', 'basket.dispatched')
            ->whereRaw('audit_logs.entity_id = CAST(orders.id AS CHAR)');
        $dispatched = fn ($query) => $query->whereExists($hasCarrierScan)->orWhere(
            fn ($manual) => $manual->whereNotNull('shipped_at')->whereExists($manualDispatch)
        );
        $applyFilter = function ($query, string $mode) use ($hasLabel, $dispatched) {
            if ($mode === 'without_label') {
                $query->whereNot($dispatched)->whereNotExists($hasLabel);
            } elseif ($mode === 'with_label') {
                $query->whereNot($dispatched)->whereExists($hasLabel);
            } elseif ($mode === 'shipped') {
                $query->where($dispatched);
            }
        };

        $query = $baseQuery();
        $applyFilter($query, $filter);

        if ($q !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q).'%';
            $query->where(function ($w) use ($pattern) {
                $w->whereRaw("basket_number LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereHas('customer', fn ($c) => $c->whereRaw("full_name LIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("phone LIKE ? ESCAPE '!'", [$pattern]));
            });
        }

        $query->select('orders.*')
            ->selectSub(DB::query()->selectRaw('1')->where($dispatched), 'is_dispatched')
            ->selectSub(DB::query()->selectRaw('1')->whereExists($hasCarrierScan), 'has_carrier_scan')
            ->selectSub(DB::query()->selectRaw('1')->whereExists($manualDispatch), 'has_manual_dispatch')
            ->selectSub(DB::table('invoice_orders')->select('invoice_id')->whereColumn('order_id', 'orders.id'), 'invoice_id');
        $balances = OrderSettlement::withPaymentAmounts($query->toBase());
        $ranked = DB::query()->fromSub($balances, 'balances')->select('balances.*')
            ->selectRaw('CASE WHEN paid_total >= net_total AND (invoice_id IS NOT NULL OR grand_total > 0) THEN 1 ELSE 0 END AS is_paid');
        $queue = $request->query('queue', 'all');
        if ($filter === 'with_label') {
            $latest = DB::table('shipments')->where('store_id', $storeId)
                ->whereColumn('order_id', 'balances.id')->where('mode', 'production')->where('status', 'purchased')
                ->orderByRaw('COALESCE(purchased_at, created_at) DESC')->orderByDesc('id')->limit(1);
            $ranked->selectSub((clone $latest)->select('id'), 'label_id')
                ->selectSub((clone $latest)->selectRaw('COALESCE(purchased_at, created_at)'), 'label_date')
                ->selectSub($latest->select('printed_at'), 'label_printed');
        } elseif ($filter === 'without_label') {
            $ready = DB::table('customers')->selectRaw('1')->whereColumn('customers.id', 'balances.customer_id')
                ->where('store_id', $storeId)->whereRaw("TRIM(full_name) <> ''");
            $grammar = $ready->getGrammar();
            foreach (['line1', 'city', 'state', 'postal_code'] as $field) {
                $value = $grammar->wrap("shipping_address->$field");
                if ($field === 'line1') {
                    $value = "COALESCE(NULLIF($value, ''), address)";
                }
                $ready->whereRaw("TRIM($value) <> ''");
            }
            $ranked->selectSub($ready, 'address_ready');
        }
        $ordersQuery = SalesOrder::query()->fromSub($ranked, 'orders')
            ->withCasts(['paid_total' => 'decimal:4', 'net_total' => 'decimal:4'])
            ->with('customer:id,full_name,phone,email,address,shipping_address')
            ->where('is_paid', 1);
        $queueCounts = [];
        if (in_array($filter, ['with_label', 'without_label'], true)) {
            [$column, $missing, $present] = $filter === 'with_label'
                ? ['label_printed', 'unprinted', 'printed'] : ['address_ready', 'waiting', 'ready'];
            $queueCounts = [
                $missing => (clone $ordersQuery)->whereNull($column)->count(),
                $present => (clone $ordersQuery)->whereNotNull($column)->count(),
            ];
            if ($queue === $missing) {
                $ordersQuery->whereNull($column);
            } elseif ($queue === $present) {
                $ordersQuery->whereNotNull($column);
            }
            if ($filter === 'with_label') {
                $ordersQuery->orderByDesc('label_date')->orderByDesc('label_id');
            } else {
                $ordersQuery->orderByDesc('address_ready');
            }
        }
        $page = $ordersQuery->orderByDesc('id')->paginate(30);
        $orderRows = $page->getCollection();
        $orderIds = $orderRows->pluck('id')->all();
        $invoiceDeliveries = DB::table('invoice_deliveries')
            ->whereIn('invoice_id', $orderRows->pluck('invoice_id')->filter()->unique())
            ->orderByDesc('created_at')->orderByDesc('id')->get()->unique('invoice_id')->keyBy('invoice_id');
        $latestShipments = empty($orderIds)
            ? collect()
            : Shipment::where('store_id', $storeId)
                ->whereIn('order_id', $orderIds)
                ->where('mode', 'production')
                ->where('status', 'purchased')
                ->orderByRaw('COALESCE(purchased_at, created_at) DESC')
                ->orderByDesc('id')
                ->get()
                ->groupBy('order_id')
                ->map(fn ($group) => $group->first(fn ($shipment) => in_array($shipment->tracking_status, Shipment::DISPATCHED_TRACKING_STATUSES, true)) ?? $group->first());

        $orders = $orderRows->map(function (SalesOrder $order) use ($latestShipments, $invoiceDeliveries) {
            $customer = $order->customer;
            $shipping = is_array($customer?->shipping_address) ? $customer->shipping_address : [];
            $pending = bcsub($order->net_total, $order->paid_total, 4);
            /** @var Shipment|null $latest */
            $latest = $latestShipments->get($order->id);

            $shippingStage = 'without_label';
            if ($order->is_dispatched) {
                $shippingStage = 'shipped';
            } elseif ($latest !== null) {
                $shippingStage = 'with_label';
            }

            return [
                'id' => $order->id,
                'number' => $order->basket_number ?: (string) $order->id,
                'order_kind' => $order->order_kind,
                'status' => $order->status,
                'closed' => (bool) $order->closed_at,
                'invoice_generated' => $order->invoice_id !== null,
                'invoice_sent' => in_array($invoiceDeliveries->get($order->invoice_id)?->status, ['sent', 'delivered', 'read'], true),
                'paid' => (bool) $order->is_paid,
                'paid_total' => $order->paid_total,
                'pending_total' => bccomp($pending, '0', 4) > 0 ? $pending : '0.0000',
                'shipping_stage' => $shippingStage,
                'address_ready' => (bool) $order->address_ready,
                'dispatch_source' => $order->has_carrier_scan ? 'carrier' : ($order->is_dispatched && $order->has_manual_dispatch ? 'manual' : ($order->shipped_at ? 'unverified' : null)),
                'grand_total' => (string) $order->grand_total,
                'shipping_total' => (string) $order->shipping_total,
                'currency' => $order->currency,
                'created_at' => $order->created_at?->toIso8601String(),
                'shipped_at' => $order->shipped_at?->toIso8601String(),
                'latest_shipment' => $latest ? [
                    'id' => $latest->id,
                    'mode' => $latest->mode,
                    'status' => $latest->status,
                    'carrier' => $latest->carrier,
                    'service' => $latest->service,
                    'rate_amount' => $latest->rate_amount !== null ? (string) $latest->rate_amount : null,
                    'currency' => $latest->currency,
                    'tracking_code' => $latest->tracking_code,
                    'tracking_status' => $latest->tracking_status,
                    'tracker_public_url' => $latest->tracker_public_url,
                    'label_url' => $latest->label_url,
                    'label_format' => $latest->label_format,
                    'to_address' => $latest->to_address,
                    'purchased_at' => ($latest->purchased_at ?? $latest->created_at)?->toIso8601String(),
                    'printed_at' => $latest->printed_at?->toIso8601String(),
                ] : null,
                'customer' => $customer ? [
                    'id' => $customer->id,
                    'full_name' => $customer->full_name,
                    'phone' => $customer->phone,
                    'email' => $customer->email,
                    'address' => $customer->address,
                    'shipping_address' => [
                        'name' => $customer->full_name,
                        'street1' => $shipping['line1'] ?? '',
                        'street2' => $shipping['line2'] ?? '',
                        'city' => $shipping['city'] ?? '',
                        'state' => $shipping['state'] ?? '',
                        'zip' => $shipping['postal_code'] ?? '',
                        'country' => $shipping['country'] ?? 'US',
                        'phone' => $customer->phone ?? '',
                        'email' => $customer->email ?? '',
                    ],
                ] : null,
            ];
        });

        $countFor = function (string $mode) use ($baseQuery, $applyFilter): int {
            $q = $baseQuery();
            $applyFilter($q, $mode);
            $q->select('orders.*')
                ->selectSub(DB::table('invoice_orders')->select('invoice_id')->whereColumn('order_id', 'orders.id'), 'invoice_id');
            $balances = OrderSettlement::withPaymentAmounts($q->toBase());

            return DB::query()->fromSub($balances, 'balances')
                ->whereRaw('paid_total >= net_total AND (invoice_id IS NOT NULL OR grand_total > 0)')
                ->count();
        };

        return response()->json([
            'data' => $orders,
            'queue_counts' => $queueCounts,
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'counts' => [
                'without_label' => $countFor('without_label'),
                'with_label' => $countFor('with_label'),
                'shipped' => $countFor('shipped'),
                'all' => $countFor('all'),
            ],
        ]);
    }

    public function indexShipments(Request $request, StoreContext $context)
    {
        $storeId = $context->store()->id;
        $status = $request->query('status');
        $mode = $request->query('mode');
        $trackingStatus = trim((string) $request->query('tracking_status', ''));
        $carrier = trim((string) $request->query('carrier', ''));
        $printStatus = trim((string) $request->query('print_status', ''));
        $dispatchStatus = trim((string) $request->query('dispatch_status', ''));
        $q = trim((string) $request->query('q', ''));

        $query = Shipment::with([
            'customer:id,full_name,phone',
            'order:id,basket_number,grand_total,currency,created_at',
            'events' => fn ($q) => $q->limit(25),
        ])
            ->select('shipments.*')
            ->selectSub(DB::table('orders')->selectRaw('1')
                ->whereColumn('orders.id', 'shipments.order_id')->whereNotNull('orders.shipped_at')
                ->whereExists(fn ($audit) => $audit->selectRaw('1')->from('audit_logs')
                    ->where('entity_type', 'orders')->where('event', 'basket.dispatched')
                    ->whereRaw('audit_logs.entity_id = CAST(orders.id AS CHAR)')), 'manual_dispatch')
            ->where('store_id', $storeId)
            ->whereDoesntHave('order', fn ($order) => $order->where('status', 'cancelled'));

        if (in_array($status, ['quoted', 'purchasing', 'purchased', 'voided'], true)) {
            $query->where('status', $status);
        }
        if (in_array($mode, ['test', 'production'], true)) {
            $query->where('mode', $mode);
        }
        if ($trackingStatus !== '') {
            if ($trackingStatus === 'issue') {
                $query->whereIn('tracking_status', ['return_to_sender', 'failure', 'cancelled', 'error']);
            } else {
                $query->where('tracking_status', $trackingStatus);
            }
        }
        if ($carrier !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $carrier).'%';
            $query->whereRaw("carrier LIKE ? ESCAPE '!'", [$pattern]);
        }
        if ($printStatus === 'unprinted') {
            $query->whereNull('printed_at');
        } elseif ($printStatus === 'printed') {
            $query->whereNotNull('printed_at');
        }
        if ($dispatchStatus === 'shipped') {
            $query->where(function ($q) {
                $q->whereIn('tracking_status', Shipment::DISPATCHED_TRACKING_STATUSES)
                    ->orWhereHas('order', function ($order) {
                        $order->whereNotNull('shipped_at')->whereExists(function ($audit) {
                            $audit->selectRaw('1')->from('audit_logs')
                                ->where('entity_type', 'orders')->where('event', 'basket.dispatched')
                                ->whereRaw('audit_logs.entity_id = CAST(orders.id AS CHAR)');
                        });
                    });
            });
        }
        $query->orderByRaw('COALESCE(purchased_at, created_at) DESC')->orderByDesc('id');
        if ($q !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q).'%';
            $query->where(function ($w) use ($pattern) {
                $w->whereRaw("tracking_code LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereRaw("carrier LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereHas('customer', fn ($c) => $c->whereRaw("full_name LIKE ? ESCAPE '!'", [$pattern]));
            });
        }

        $page = $query->paginate(20);

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function verifyAddress(Request $request, StoreContext $context, EasyPostClient $client)
    {
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'street1' => ['required', 'string', 'max:160'],
            'street2' => ['nullable', 'string', 'max:160'],
            'city' => ['required', 'string', 'max:120'],
            'state' => ['required', 'string', 'max:60'],
            'zip' => ['required', 'string', 'max:30'],
            'country' => ['nullable', 'string', 'max:10'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:190'],
        ]);

        $setting = $this->settingForStore($context->store()->id);
        $apiKey = $setting->activeApiKey();
        if (! $apiKey) {
            return response()->json(['message' => 'Configura primero tu API Key de EasyPost.'], 422);
        }

        try {
            $res = $client->verifyAddress($apiKey, $data);
            $delivery = $res['verifications']['delivery'] ?? [];

            return response()->json([
                'data' => [
                    'verified' => (bool) ($delivery['success'] ?? false),
                    'errors' => $delivery['errors'] ?? [],
                    'address' => [
                        'name' => $res['name'] ?? ($data['name'] ?? ''),
                        'street1' => $res['street1'] ?? $data['street1'],
                        'street2' => $res['street2'] ?? ($data['street2'] ?? ''),
                        'city' => $res['city'] ?? $data['city'],
                        'state' => $res['state'] ?? $data['state'],
                        'zip' => $res['zip'] ?? $data['zip'],
                        'country' => $res['country'] ?? ($data['country'] ?? 'US'),
                        'phone' => $res['phone'] ?? ($data['phone'] ?? ''),
                        'email' => $res['email'] ?? ($data['email'] ?? ''),
                    ],
                ],
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function quote(Request $request, StoreContext $context, EasyPostClient $client)
    {
        $data = $request->validate([
            'order_id' => ['nullable', 'integer', 'min:1'],
            'customer_id' => ['nullable', 'integer', 'min:1'],
            'one_time_address' => ['sometimes', 'boolean'],
            'to_address' => ['required', 'array'],
            'to_address.name' => ['required', 'string', 'max:120'],
            'to_address.street1' => ['required', 'string', 'max:160'],
            'to_address.street2' => ['nullable', 'string', 'max:160'],
            'to_address.city' => ['required', 'string', 'max:120'],
            'to_address.state' => ['required', 'string', 'max:60'],
            'to_address.zip' => ['required', 'string', 'max:30'],
            'to_address.country' => ['nullable', 'string', 'max:10'],
            'to_address.phone' => ['nullable', 'string', 'max:40'],
            'to_address.email' => ['nullable', 'email', 'max:190'],
            'parcel' => ['required', 'array'],
            'parcel.length' => ['required', 'numeric', 'min:0.1', 'max:120'],
            'parcel.width' => ['required', 'numeric', 'min:0.1', 'max:120'],
            'parcel.height' => ['required', 'numeric', 'min:0.1', 'max:120'],
            'parcel.weight' => ['required', 'numeric', 'min:0.1', 'max:2400'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $storeId = $context->store()->id;
        $setting = $this->settingForStore($storeId);
        $apiKey = $setting->activeApiKey();
        if (! $apiKey) {
            return response()->json(['message' => 'Configura primero tu API Key de EasyPost en Configuración de Envíos.'], 422);
        }

        $order = null;
        if (! empty($data['order_id'])) {
            $order = SalesOrder::where('store_id', $storeId)->findOrFail($data['order_id']);
            abort_unless(in_array($order->status, ['reserved', 'confirmed', 'fulfilled'], true), 409, 'El pedido no admite una etiqueta.');
            $this->ensureNoOtherLabel($order->id, $setting->mode);
        }
        $resolvedCustomerId = ! empty($data['customer_id']) ? (int) $data['customer_id'] : ($order?->customer_id ? (int) $order->customer_id : null);
        $customer = null;
        if ($resolvedCustomerId !== null) {
            $customer = Customer::where('store_id', $storeId)->findOrFail($resolvedCustomerId);
        }

        $fromAddress = $setting->default_from_address ?: $this->defaultFromAddress();
        $toAddress = [
            ...$data['to_address'],
            'country' => ($data['to_address']['country'] ?? null) ?: 'US',
        ];

        $customerAddressSaved = false;
        if ($customer !== null && ! ($data['one_time_address'] ?? false)) {
            $currentShipping = is_array($customer->shipping_address) ? $customer->shipping_address : [];
            $incomingShipping = [
                'line1' => trim((string) ($toAddress['street1'] ?? '')),
                'line2' => trim((string) ($toAddress['street2'] ?? '')),
                'city' => trim((string) ($toAddress['city'] ?? '')),
                'state' => trim((string) ($toAddress['state'] ?? '')),
                'postal_code' => trim((string) ($toAddress['zip'] ?? '')),
                'country' => trim((string) ($toAddress['country'] ?? 'US')),
            ];

            $dirty = false;
            $mergedShipping = $currentShipping;
            foreach (['line1', 'line2', 'city', 'state', 'postal_code', 'country'] as $k) {
                $curVal = trim((string) ($currentShipping[$k] ?? ''));
                if ($curVal === '' && $incomingShipping[$k] !== '') {
                    $mergedShipping[$k] = mb_substr($incomingShipping[$k], 0, 120);
                    $dirty = true;
                }
            }

            if ($dirty) {
                $customer->shipping_address = $mergedShipping;
            }

            if (trim((string) $customer->address) === '' && $incomingShipping['line1'] !== '') {
                $stateZip = trim($incomingShipping['state'].' '.$incomingShipping['postal_code']);
                $parts = array_values(array_filter([
                    $incomingShipping['line1'],
                    $incomingShipping['line2'],
                    $incomingShipping['city'],
                    $stateZip,
                    $incomingShipping['country'],
                ], fn ($v) => $v !== ''));
                if (! empty($parts)) {
                    $customer->address = mb_substr(implode(', ', $parts), 0, 255);
                    $dirty = true;
                }
            }

            $incomingPhone = trim((string) ($toAddress['phone'] ?? ''));
            if (trim((string) $customer->phone) === '' && $incomingPhone !== '') {
                $customer->phone = mb_substr($incomingPhone, 0, 40);
                $dirty = true;
            }

            $incomingEmail = trim((string) ($toAddress['email'] ?? ''));
            if (trim((string) $customer->email) === '' && $incomingEmail !== '') {
                $customer->email = mb_substr($incomingEmail, 0, 190);
                $dirty = true;
            }

            if ($dirty) {
                $customer->lock_version = ((int) $customer->lock_version) + 1;
                $customer->save();
                $customerAddressSaved = true;
            }
        }

        try {
            $ep = $client->createShipment($apiKey, $fromAddress, $toAddress, $data['parcel'], [
                'label_format' => $setting->label_format ?: 'PDF',
                'label_size' => $setting->label_size ?: '4x6',
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $rates = collect($ep['rates'] ?? [])
            ->map(fn ($r) => [
                'id' => (string) ($r['id'] ?? ''),
                'carrier' => (string) ($r['carrier'] ?? ''),
                'service' => (string) ($r['service'] ?? ''),
                'rate' => (string) ($r['rate'] ?? '0'),
                'currency' => (string) ($r['currency'] ?? 'USD'),
                'delivery_days' => $r['delivery_days'] ?? $r['est_delivery_days'] ?? null,
                'delivery_date' => $r['delivery_date'] ?? null,
            ])
            ->filter(fn ($r) => $r['id'] !== '')
            ->sortBy(fn ($r) => (float) $r['rate'])
            ->values()
            ->all();

        $shipment = Shipment::create([
            'store_id' => $storeId,
            'order_id' => $data['order_id'] ?? null,
            'customer_id' => $resolvedCustomerId,
            'created_by_user_id' => $request->user()->id,
            'provider' => 'easypost',
            'mode' => $setting->mode,
            'status' => 'quoted',
            'easypost_shipment_id' => $ep['id'] ?? null,
            'label_format' => $setting->label_format ?: 'PDF',
            'from_address' => $fromAddress,
            'to_address' => $toAddress,
            'parcel' => $data['parcel'],
            'rates_snapshot' => $rates,
            'notes' => $data['notes'] ?? null,
        ]);

        return response()->json([
            'data' => [
                'shipment' => $shipment,
                'rates' => $rates,
                'messages' => $ep['messages'] ?? [],
                'customer_address_saved' => $customerAddressSaved,
            ],
        ], 201);
    }

    public function buy(Request $request, StoreContext $context, EasyPostClient $client, AuditTrailService $audit)
    {
        $data = $request->validate([
            'rate_id' => ['required', 'string', 'max:100'],
        ]);

        $storeId = $context->store()->id;
        $shipment = Shipment::where('store_id', $storeId)->findOrFail($request->route('shipment'));
        if ($shipment->status === 'purchased') {
            return response()->json(['data' => $shipment]);
        }
        if (! in_array($shipment->status, ['quoted', 'purchasing'], true) || ! $shipment->easypost_shipment_id) {
            return response()->json(['message' => 'Esta cotización ya no está disponible para compra.'], 409);
        }

        $setting = $this->settingForStore($storeId);
        $apiKey = $shipment->mode === 'production'
            ? ($setting->production_api_key_encrypted ? Crypt::decryptString($setting->production_api_key_encrypted) : null)
            : ($setting->test_api_key_encrypted ? Crypt::decryptString($setting->test_api_key_encrypted) : null);

        if (! $apiKey) {
            return response()->json(['message' => 'Falta la API Key del modo con que se cotizó este envío.'], 422);
        }

        $claimed = DB::transaction(function () use ($shipment, $storeId, $data) {
            if ($shipment->order_id) {
                $order = SalesOrder::where('store_id', $storeId)->lockForUpdate()->findOrFail($shipment->order_id);
                abort_unless(in_array($order->status, ['reserved', 'confirmed', 'fulfilled'], true), 409, 'El pedido no admite una etiqueta.');
                $this->ensureNoOtherLabel($order->id, $shipment->mode, $shipment->id);
            }
            $current = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);
            $shipment->setRawAttributes($current->getAttributes(), true);
            if ($shipment->status !== 'quoted') {
                abort_unless(in_array($shipment->status, ['purchased', 'purchasing'], true), 409, 'La cotización ya no está disponible.');

                return false;
            }
            $shipment->forceFill(['status' => 'purchasing', 'rate_id' => $data['rate_id']])->save();

            return true;
        });
        if ($shipment->status === 'purchased') {
            return response()->json(['data' => $shipment]);
        }
        try {
            $bought = $claimed
                ? $client->buyShipment($apiKey, $shipment->easypost_shipment_id, $shipment->rate_id, $shipment->label_format ?: 'PDF')
                : $client->getShipment($apiKey, $shipment->easypost_shipment_id);
        } catch (EasyPostRejected $e) {
            if ($claimed && $e->confirmsNoPurchase()) {
                Shipment::whereKey($shipment->id)->where('status', 'purchasing')->update(['status' => 'quoted', 'rate_id' => null]);

                return response()->json(['message' => $e->getMessage()], 422);
            }
            $bought = [];
        } catch (\Illuminate\Http\Client\ConnectionException) {
            $bought = [];
        }
        if (empty($bought['postage_label'])) {
            return response()->json(['message' => 'EasyPost aún no confirma la compra. Vuelve a consultar esta misma etiqueta; no se realizará otro cobro.'], 409);
        }

        $selectedRate = $bought['selected_rate'] ?? [];
        $label = $bought['postage_label'] ?? [];
        $tracker = $bought['tracker'] ?? [];
        $labelUrl = match (strtoupper($shipment->label_format ?: 'PDF')) {
            'ZPL' => $label['label_zpl_url'] ?? $label['label_url'] ?? null,
            'PNG' => $label['label_url'] ?? $label['label_pdf_url'] ?? null,
            default => $label['label_pdf_url'] ?? $label['label_url'] ?? null,
        };

        DB::transaction(function () use ($shipment, $bought, $selectedRate, $tracker, $labelUrl, $audit, $request) {
            $current = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);
            if ($current->status !== 'purchasing') {
                return;
            }
            $shipment->fill([
                'status' => 'purchased',
                'rate_id' => $selectedRate['id'] ?? $shipment->rate_id,
                'carrier' => $selectedRate['carrier'] ?? $shipment->carrier,
                'service' => $selectedRate['service'] ?? $shipment->service,
                'rate_amount' => isset($selectedRate['rate']) ? (string) $selectedRate['rate'] : null,
                'currency' => $selectedRate['currency'] ?? 'USD',
                'tracking_code' => $bought['tracking_code'] ?? ($tracker['tracking_code'] ?? null),
                'easypost_tracker_id' => $tracker['id'] ?? null,
                'tracking_status' => $tracker['status'] ?? 'pre_transit',
                'tracker_public_url' => $tracker['public_url'] ?? null,
                'label_url' => $labelUrl,
                'purchased_at' => now(),
            ]);
            $shipment->save();

            $audit->record('shipping.label.purchased', $shipment, after: [
                'mode' => $shipment->mode,
                'carrier' => $shipment->carrier,
                'service' => $shipment->service,
                'rate_amount' => $shipment->rate_amount,
                'tracking_code' => $shipment->tracking_code,
            ], actor: $request->user());
            if ($shipment->mode === 'production') {
                DB::afterCommit(function () use ($shipment) {
                    try {
                        app(WhatsAppTemplateDispatcher::class)->notifyShippingLabelReady($shipment);
                    } catch (\Throwable $e) {
                        report($e);
                    }
                });
            }
        });

        return response()->json(['data' => $shipment->fresh(['customer:id,full_name,phone', 'order:id,basket_number,grand_total,currency'])]);
    }

    private function ensureNoOtherLabel(int $orderId, string $mode, ?int $except = null): void
    {
        $blocked = Shipment::where('order_id', $orderId)->where('mode', $mode)
            ->blocksLabelPurchase()
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))->exists();
        abort_if($blocked, 409, 'Este apartado ya tiene una etiqueta comprada o pendiente de confirmación. Revisa el historial de envíos.');
    }

    public function refund(Request $request, StoreContext $context, EasyPostClient $client, AuditTrailService $audit)
    {
        $storeId = $context->store()->id;
        $shipment = Shipment::where('store_id', $storeId)->findOrFail($request->route('shipment'));
        if ($shipment->status !== 'purchased' || ! $shipment->easypost_shipment_id) {
            return response()->json(['message' => 'Solo se pueden reembolsar etiquetas compradas.'], 409);
        }
        abort_if($shipment->refund_status === 'submitted', 409, 'El reembolso ya está pendiente de confirmación por EasyPost.');

        $setting = $this->settingForStore($storeId);
        $apiKey = $shipment->mode === 'production'
            ? ($setting->production_api_key_encrypted ? Crypt::decryptString($setting->production_api_key_encrypted) : null)
            : ($setting->test_api_key_encrypted ? Crypt::decryptString($setting->test_api_key_encrypted) : null);

        if (! $apiKey) {
            return response()->json(['message' => 'Falta la API Key para reembolsar este envío.'], 422);
        }

        try {
            $res = $client->refundShipment($apiKey, $shipment->easypost_shipment_id);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        DB::transaction(function () use ($shipment, $res) {
            $current = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);
            if ($current->status !== 'purchased') {
                return;
            }
            $current->refund_status = $res['refund_status'] ?? 'submitted';
            if ($current->refund_status === 'refunded') {
                $current->status = 'voided';
                $current->voided_at = now();
            }
            $current->save();
        });
        $shipment->refresh();

        $audit->record('shipping.label.refunded', $shipment, after: [
            'refund_status' => $shipment->refund_status,
            'tracking_code' => $shipment->tracking_code,
        ], actor: $request->user());

        return response()->json(['data' => $shipment->fresh(['customer:id,full_name,phone', 'order:id,basket_number,grand_total,currency'])]);
    }

    public function refreshTracking(StoreContext $context, EasyPostClient $client, Request $request)
    {
        $storeId = $context->store()->id;
        $shipment = Shipment::where('store_id', $storeId)->findOrFail($request->route('shipment'));
        if (! $shipment->easypost_tracker_id && $shipment->refund_status !== 'submitted') {
            return response()->json(['message' => 'Este envío todavía no tiene un rastreador de EasyPost.'], 409);
        }

        $setting = $this->settingForStore($storeId);
        $apiKey = $shipment->mode === 'production'
            ? ($setting->production_api_key_encrypted ? Crypt::decryptString($setting->production_api_key_encrypted) : null)
            : ($setting->test_api_key_encrypted ? Crypt::decryptString($setting->test_api_key_encrypted) : null);

        if (! $apiKey) {
            return response()->json(['message' => 'Falta la API Key de EasyPost.'], 422);
        }

        try {
            $refund = $shipment->refund_status === 'submitted'
                ? ($client->getShipment($apiKey, $shipment->easypost_shipment_id)['refund_status'] ?? null)
                : null;
            $tracker = $shipment->easypost_tracker_id && $refund !== 'refunded'
                ? $client->getTracker($apiKey, $shipment->easypost_tracker_id)
                : [];
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        DB::transaction(function () use ($shipment, $tracker, $refund) {
            if ($shipment->order_id) {
                SalesOrder::whereKey($shipment->order_id)->lockForUpdate()->first();
            }
            $current = Shipment::query()->lockForUpdate()->findOrFail($shipment->id);
            if ($current->refund_status === 'submitted' && in_array($refund, ['refunded', 'rejected', 'not_applicable'], true)) {
                $current->refund_status = $refund;
                $current->status = $refund === 'refunded' ? 'voided' : 'purchased';
                $current->voided_at = $refund === 'refunded' ? ($current->voided_at ?? now()) : null;
                $current->save();
            }
            if ($tracker !== [] && $current->status === 'purchased') {
                $current->applyTracker($tracker);
            }
        });

        if (! empty($tracker['tracking_details']) && is_array($tracker['tracking_details'])) {
            foreach ($tracker['tracking_details'] as $detail) {
                $dt = (string) ($detail['datetime'] ?? '');
                $msg = (string) ($detail['message'] ?? '');
                $st = (string) ($detail['status'] ?? $shipment->tracking_status ?? '');
                $eventKey = 'tracker_sync_'.$shipment->id.'_'.md5($dt.'|'.$st.'|'.$msg);
                \App\Models\ShipmentEvent::firstOrCreate(
                    ['event_id' => $eventKey],
                    [
                        'shipment_id' => $shipment->id,
                        'provider' => 'easypost',
                        'event_type' => 'tracker.detail',
                        'tracking_code' => $shipment->tracking_code,
                        'status' => $st !== '' ? $st : null,
                        'payload' => ['detail' => $detail],
                        'received_at' => $dt !== '' ? \Carbon\CarbonImmutable::parse($dt) : now(),
                    ]
                );
            }
        }

        return response()->json(['data' => $shipment->fresh([
            'customer:id,full_name,phone',
            'order:id,basket_number,grand_total,currency',
            'events' => fn ($q) => $q->limit(25),
        ])]);
    }

    public function batchLabels(Request $request, StoreContext $context, EasyPostClient $client)
    {
        $data = $request->validate([
            'shipment_ids' => ['required', 'array', 'min:1', 'max:50'],
            'shipment_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'allow_reprint' => ['sometimes', 'boolean'],
        ]);

        $allowReprint = (bool) ($data['allow_reprint'] ?? false);
        $storeId = $context->store()->id;
        $setting = $this->settingForStore($storeId);
        $testKey = $setting->test_api_key_encrypted ? Crypt::decryptString($setting->test_api_key_encrypted) : null;
        $prodKey = $setting->production_api_key_encrypted ? Crypt::decryptString($setting->production_api_key_encrypted) : null;

        $query = Shipment::with(['customer:id,full_name', 'order:id,basket_number'])
            ->where('store_id', $storeId)
            ->whereIn('id', $data['shipment_ids'])
            ->where('status', 'purchased')
            ->whereNotNull('label_url')
            ->orderByRaw('COALESCE(purchased_at, created_at) DESC')
            ->orderByDesc('id');

        if (! $allowReprint) {
            $query->whereNull('printed_at');
        }

        $shipments = $query->get();

        $labels = [];
        foreach ($shipments as $s) {
            $labelUrl = (string) $s->label_url;
            $candidateUrls = array_values(array_unique(array_filter([$labelUrl])));

            // If label_url looks like ZPL/EPL, also try converting to PDF or PNG via EasyPost
            if (preg_match('/\.(zpl|epl2?)(\?|$)/i', $labelUrl) && $s->easypost_shipment_id) {
                $apiKey = $s->mode === 'production' ? $prodKey : $testKey;
                if ($apiKey) {
                    try {
                        $pngUrl = $client->getLabelPngUrl($apiKey, $s->easypost_shipment_id);
                        if ($pngUrl) {
                            array_unshift($candidateUrls, $pngUrl);
                        }
                    } catch (\Throwable) {
                        // ignore fallback error
                    }
                }
            }

            $fileBase64 = null;
            $contentType = null;
            foreach ($candidateUrls as $url) {
                try {
                    $resp = Http::timeout(25)->get($url);
                    $body = $resp->body();
                    if (! $resp->successful() || $body === '') {
                        continue;
                    }
                    $detected = null;
                    if (str_starts_with($body, '%PDF-')) {
                        $detected = 'application/pdf';
                    } elseif (str_starts_with($body, "\x89PNG\r\n\x1a\n")) {
                        $detected = 'image/png';
                    } elseif (str_starts_with($body, "\xFF\xD8\xFF")) {
                        $detected = 'image/jpeg';
                    } else {
                        $hdr = strtolower(trim(explode(';', (string) $resp->header('Content-Type', ''))[0]));
                        if (in_array($hdr, ['application/pdf', 'image/png', 'image/jpeg'], true)) {
                            $detected = $hdr;
                        }
                    }
                    if ($detected !== null) {
                        $contentType = $detected;
                        $fileBase64 = base64_encode($body);
                        break;
                    }
                } catch (\Throwable) {
                    continue;
                }
            }

            $labels[] = [
                'id' => $s->id,
                'order_number' => $s->order?->basket_number ?: ($s->order_id ? (string) $s->order_id : null),
                'customer_name' => $s->customer?->full_name ?: ($s->to_address['name'] ?? 'Destinatario'),
                'recipient' => $s->customer?->full_name ?: ($s->to_address['name'] ?? 'Destinatario'),
                'carrier' => $s->carrier,
                'service' => $s->service,
                'tracking_code' => $s->tracking_code,
                'content_type' => $contentType,
                'file_base64' => $fileBase64,
                'label_url' => $labelUrl,
                'printed_at' => $s->printed_at?->toIso8601String(),
                'print_count' => (int) $s->print_count,
            ];
        }

        return response()->json(['data' => ['labels' => $labels]]);
    }

    public function markPrinted(Request $request, StoreContext $context, AuditTrailService $audit)
    {
        $storeId = $context->store()->id;
        $shipment = DB::transaction(function () use ($storeId, $request, $audit) {
            $shipment = Shipment::where('store_id', $storeId)->where('status', 'purchased')
                ->lockForUpdate()->findOrFail($request->route('shipment'));
            if (! $shipment->printed_at || $request->boolean('reprint')) {
                $shipment->forceFill([
                    'printed_at' => now(),
                    'print_count' => ((int) $shipment->print_count) + 1,
                ])->save();
                $audit->record('shipping.label.printed', $shipment, after: [
                    'print_count' => $shipment->print_count,
                ], actor: $request->user());
            }
            return $shipment;
        });

        return response()->json([
            'data' => [
                'id' => $shipment->id,
                'printed_at' => $shipment->printed_at?->toIso8601String(),
                'print_count' => (int) $shipment->print_count,
            ],
        ]);
    }

    public function batchLabelsPdf(Request $request, StoreContext $context, EasyPostClient $client)
    {
        $data = $request->validate([
            'shipment_ids' => ['required', 'array', 'min:1', 'max:50'],
            'shipment_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'allow_reprint' => ['sometimes', 'boolean'],
        ]);

        $allowReprint = (bool) ($data['allow_reprint'] ?? false);
        $storeId = $context->store()->id;
        $setting = $this->settingForStore($storeId);
        $testKey = $setting->test_api_key_encrypted ? Crypt::decryptString($setting->test_api_key_encrypted) : null;
        $prodKey = $setting->production_api_key_encrypted ? Crypt::decryptString($setting->production_api_key_encrypted) : null;

        $query = Shipment::with(['customer:id,full_name', 'order:id,basket_number'])
            ->where('store_id', $storeId)
            ->whereIn('id', $data['shipment_ids'])
            ->where('status', 'purchased')
            ->whereNotNull('label_url')
            ->orderByDesc('id');

        if (! $allowReprint) {
            $query->whereNull('printed_at')
                ->where(fn ($w) => $w->whereNull('tracking_status')
                    ->orWhereNotIn('tracking_status', Shipment::DISPATCHED_TRACKING_STATUSES));
        }

        $shipments = $query->get();
        if ($shipments->isEmpty()) {
            return response()->json([
                'message' => $allowReprint
                    ? 'No se encontró la etiqueta para reimprimir.'
                    : 'No hay etiquetas sin imprimir en la selección.',
            ], 422);
        }

        $pagesHtml = [];
        foreach ($shipments as $s) {
            $labelUrl = (string) $s->label_url;
            $imageUrl = preg_match('/\.png(\?|$)/i', $labelUrl) ? $labelUrl : null;

            if ($imageUrl === null && $s->easypost_shipment_id) {
                $apiKey = $s->mode === 'production' ? $prodKey : $testKey;
                if ($apiKey) {
                    try {
                        $imageUrl = $client->getLabelPngUrl($apiKey, $s->easypost_shipment_id);
                    } catch (\Throwable) {
                        $imageUrl = null;
                    }
                }
            }

            $dataUri = null;
            if ($imageUrl) {
                try {
                    $imgResp = Http::timeout(20)->get($imageUrl);
                    if ($imgResp->successful() && $imgResp->body() !== '') {
                        $mime = strtolower((string) $imgResp->header('Content-Type', 'image/png'));
                        if (! str_starts_with($mime, 'image/')) {
                            $mime = 'image/png';
                        } else {
                            $mime = trim(explode(';', $mime)[0]);
                        }
                        $dataUri = 'data:'.$mime.';base64,'.base64_encode($imgResp->body());
                    }
                } catch (\Throwable) {
                    $dataUri = null;
                }
            }

            if ($dataUri) {
                $pagesHtml[] = '<div class="page"><img src="'.$dataUri.'" alt="Etiqueta" /></div>';
            } else {
                $ref = e($s->order?->basket_number ? 'Pedido #'.$s->order->basket_number : 'Etiqueta #'.$s->id);
                $recipient = e($s->customer?->full_name ?: ($s->to_address['name'] ?? 'Destinatario'));
                $tracking = e((string) ($s->tracking_code ?? ''));
                $pagesHtml[] = '<div class="page fallback"><p><strong>'.$ref.'</strong></p><p>'.$recipient.'</p><p>'.$tracking.'</p><p>No se pudo descargar la imagen PNG desde EasyPost.</p></div>';
            }
        }

        $html = '<!doctype html><html lang="es"><head><meta charset="utf-8"><style>'
            .'@page { size: 4in 6in; margin: 0; }'
            .'html, body { margin: 0; padding: 0; width: 4in; }'
            .'.page { width: 4in; height: 6in; margin: 0; padding: 0; overflow: hidden; page-break-after: always; }'
            .'.page:last-child { page-break-after: auto; }'
            .'.page img { width: 4in; height: 6in; display: block; }'
            .'.fallback { font-family: DejaVu Sans, sans-serif; font-size: 12pt; padding: 0.4in; box-sizing: border-box; }'
            .'</style></head><body>'.implode('', $pagesHtml).'</body></html>';

        $pdfOutput = Pdf::loadHTML($html)
            ->setPaper([0, 0, 288, 432], 'portrait')
            ->output();

        $filename = 'etiquetas-4x6-'.now()->format('Ymd-His').'.pdf';

        return response($pdfOutput, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'X-Label-Count' => (string) count($pagesHtml),
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
