<?php

namespace Tests\Feature;

use App\Domain\Business\InstallBusiness;
use App\Domain\Catalog\ProductService;
use App\Models\Customer;
use App\Models\ProductVariant;
use App\Models\Shipment;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class BasketBoardTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;

    protected int $store;

    protected int $warehouse;

    protected Customer $customer;

    protected int $variant;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private_invoices');
        $this->owner = User::factory()->create();
        app(InstallBusiness::class)->create($this->owner, ['name' => 'KeylaShop QA', 'default_currency' => 'USD', 'timezone' => 'UTC', 'store_name' => 'Principal']);
        $this->store = Store::first()->id;
        $this->warehouse = Warehouse::first()->id;
        $this->customer = Customer::factory()->create(['phone' => '+1 202-555-0101']);
        $this->actingAs($this->owner);
        $p = app(ProductService::class)->create(['name' => 'Bolso', 'product_type' => 'physical', 'track_stock' => true, 'unit_code' => 'unit', 'status' => 'active', 'variants' => [['sku' => 'BOL-QA', 'sale_price' => '25', 'attribute_value_ids' => []]]], $this->owner);
        $this->variant = $p->variants()->first()->id;
        $this->postJson($this->root().'/inventory/movements', ['request_key' => (string) Str::uuid(), 'warehouse_id' => $this->warehouse, 'variant_id' => $this->variant, 'operation' => 'receipt', 'quantity' => '10', 'version' => 0, 'note' => 'Entrada QA'])->assertCreated();
    }

    protected function root(): string
    {
        return '/api/v1/business/stores/'.$this->store;
    }

    protected function basket(?Customer $customer = null): int
    {
        return $this->postJson($this->root().'/baskets', ['request_key' => (string) Str::uuid(), 'customer_id' => ($customer ?? $this->customer)->id, 'warehouse_id' => $this->warehouse])->assertCreated()->json('data.order.id');
    }

    protected function edit(int $id, int $version, string $quantity, array $extra = [])
    {
        $data = ['version' => $version, 'lines' => $quantity === '0' ? [] : [['variant_id' => $this->variant, 'quantity' => $quantity]], 'shipping' => '0', 'discount' => '0', ...$extra];
        $preview = $this->postJson($this->root()."/baskets/$id/preview", $data)->assertOk()->json('data');

        return $this->patchJson($this->root()."/baskets/$id", [...$data, 'quote_hash' => $preview['quote_hash'], 'request_key' => (string) Str::uuid()]);
    }

    public function test_purchased_label_is_unique_and_carrier_scan_moves_the_basket_to_shipped(): void
    {
        $id = $this->basket();
        $this->edit($id, 0, '1')->assertOk();
        $this->postJson($this->root()."/sales/orders/$id/payment", [
            'version' => 1, 'request_key' => (string) Str::uuid(), 'amount' => '25', 'payment_method' => 'cash',
        ])->assertOk();
        $root = $this->root().'/shipping';
        $secret = 'shipping-webhook-fixture-secret';
        DB::table('store_whatsapp_configs')->updateOrInsert(['store_id' => $this->store], [
            'enabled' => true,
            'phone_number_id' => '123456789',
            'template' => 'factura_cliente',
            'language' => 'es',
            'graph_version' => 'v25.0',
            'body_fields' => '["customer_name","invoice_number","total"]',
            'access_token_encrypted' => Crypt::encryptString('fixture-whatsapp-token'),
            'app_secret_encrypted' => Crypt::encryptString('fixture-app-secret'),
            'verify_token_encrypted' => Crypt::encryptString('fixture-verify-token'),
            'automation_rules' => json_encode(['shipping_label_ready' => ['enabled' => true]]),
        ]);
        DB::table('shipping_settings')->insert([
            'store_id' => $this->store,
            'mode' => 'production',
            'production_api_key_encrypted' => Crypt::encryptString('fixture-key'),
            'webhook_secret_encrypted' => Crypt::encryptString($secret),
        ]);
        $first = Shipment::create(['store_id' => $this->store, 'order_id' => $id, 'mode' => 'production', 'status' => 'quoted', 'easypost_shipment_id' => 'shp_first', 'to_address' => ['name' => 'Cliente QA', 'phone' => '+12025550123']]);
        $second = Shipment::create(['store_id' => $this->store, 'order_id' => $id, 'mode' => 'production', 'status' => 'quoted', 'easypost_shipment_id' => 'shp_second']);
        Http::preventStrayRequests();
        Http::fake(['https://graph.facebook.com/*/messages' => Http::response(['messages' => [['id' => 'wamid.qa']]]),
            'https://api.easypost.com/v2/shipments/shp_first/buy' => Http::response([
            'postage_label' => ['label_pdf_url' => 'https://example.test/label.pdf'],
            'selected_rate' => ['id' => 'rate_one'],
            'tracking_code' => 'test-tracking-code',
            'tracker' => ['id' => 'trk_first', 'status' => 'pre_transit', 'public_url' => 'https://example.test/rastreo'],
        ])]);
        $this->postJson("$root/shipments/{$first->id}/buy", ['rate_id' => 'rate_one'])->assertOk()->assertJsonPath('data.status', 'purchased');
        $this->getJson("$root/shipments?status=purchased")->assertOk()
            ->assertJsonPath('data.0.order.id', $id)
            ->assertJsonPath('data.0.order.created_at', \App\Models\SalesOrder::findOrFail($id)->created_at->toJSON());
        $this->postJson("$root/shipments/{$first->id}/buy", ['rate_id' => 'rate_one'])->assertOk();
        $this->postJson("$root/shipments/{$second->id}/buy", ['rate_id' => 'rate_two'])->assertConflict();
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://graph.facebook.com/')
            && $request['template']['name'] === 'guia_envio_lista'
            && array_column($request['template']['components'][0]['parameters'], 'text') === ['Cliente QA', 'test-tracking-code', 'https://example.test/rastreo']);
        $this->assertDatabaseHas('orders', ['id' => $id, 'shipped_at' => null]);
        // Earlier versions wrote shipped_at at purchase even without a carrier scan.
        DB::table('orders')->where('id', $id)->update(['shipped_at' => now()]);
        $this->getJson("$root/pending-orders?filter=with_label")->assertOk()
            ->assertJsonPath('data.0.shipping_stage', 'with_label')
            ->assertJsonPath('counts.shipped', 0);
        DB::table('orders')->where('id', $id)->update(['shipped_at' => null]);

        $path = '/webhooks/easypost';
        $timestamp = now()->toRfc2822String();
        $body = json_encode(['id' => 'evt_first', 'description' => 'tracker.updated', 'mode' => 'production', 'result' => [
            'id' => 'trk_first', 'shipment_id' => 'shp_first', 'status' => 'in_transit',
        ]], JSON_THROW_ON_ERROR);
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_TIMESTAMP' => $timestamp, 'HTTP_X_PATH' => $path];
        $this->call('POST', $path, [], [], [], $headers, $body)->assertForbidden();
        $headers['HTTP_X_HMAC_SIGNATURE_V2'] = 'hmac-sha256-hex='.hash_hmac('sha256', $timestamp.'POST'.$path.$body, $secret);
        $this->call('POST', $path, [], [], [], $headers, $body)->assertOk();
        $this->call('POST', $path, [], [], [], $headers, $body)->assertOk();
        $this->assertDatabaseCount('shipment_events', 1);
        $this->getJson($this->root().'/baskets?filter=transit&q=test-tracking')->assertOk()
            ->assertJsonPath('data.0.shipping.tracking_code', 'test-tracking-code')->assertJsonPath('data.0.shipped', true);
        $this->getJson($this->root()."/sales/orders/$id")->assertOk()
            ->assertJsonPath('data.shipping.source', 'carrier')->assertJsonPath('data.shipping.events.0.status', 'in_transit')
            ->assertJsonPath('data.shipping.tracker_public_url', 'https://example.test/rastreo')
            ->assertJsonMissingPath('data.shipping.events.0.payload');
        $this->assertNotNull(DB::table('orders')->where('id', $id)->value('shipped_at'));
        $this->getJson("$root/pending-orders?filter=shipped")->assertOk()
            ->assertJsonPath('data.0.shipping_stage', 'shipped')
            ->assertJsonPath('data.0.latest_shipment.tracking_status', 'in_transit')
            ->assertJsonPath('counts.with_label', 0);
    }

    public function test_uncertain_purchase_blocks_other_quotes_and_recovers_without_second_charge(): void
    {
        $id = $this->basket();
        $this->edit($id, 0, '1')->assertOk();
        $root = $this->root().'/shipping';
        DB::table('shipping_settings')->insert([
            'store_id' => $this->store,
            'mode' => 'production',
            'production_api_key_encrypted' => Crypt::encryptString('fixture-key'),
        ]);
        $original = Shipment::create(['store_id' => $this->store, 'order_id' => $id, 'mode' => 'production', 'easypost_shipment_id' => 'shp_uncertain']);
        $other = Shipment::create(['store_id' => $this->store, 'order_id' => $id, 'mode' => 'production', 'easypost_shipment_id' => 'shp_alternative']);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.easypost.com/v2/shipments/shp_uncertain/buy' => Http::response([], 503),
            'https://api.easypost.com/v2/shipments/shp_uncertain' => Http::response([
                'postage_label' => ['label_pdf_url' => 'https://example.test/recovered.pdf'],
                'selected_rate' => ['id' => 'rate_original'],
            ]),
        ]);

        $this->postJson("$root/shipments/{$original->id}/buy", ['rate_id' => 'rate_original'])->assertConflict();
        $this->assertDatabaseHas('shipments', ['id' => $original->id, 'status' => 'purchasing']);
        $this->postJson("$root/shipments/{$other->id}/buy", ['rate_id' => 'rate_alternative'])->assertConflict();
        $this->postJson("$root/shipments/{$original->id}/buy", ['rate_id' => 'rate_original'])->assertOk()
            ->assertJsonPath('data.status', 'purchased');
        Http::assertSentCount(2);
        $this->assertCount(1, Http::recorded(fn ($request) => $request->method() === 'POST'));
    }

    public function test_saved_edits_adjust_only_reservation_delta_and_preserve_deposits_prices(): void
    {
        $id = $this->basket();
        $this->edit($id, 0, '2')->assertOk()->assertJsonPath('data.order.grand_total', '50.0000');
        $this->postJson($this->root()."/sales/orders/$id/payment", ['version' => 1, 'request_key' => (string) Str::uuid(), 'amount' => '20', 'payment_method' => 'cash'])->assertOk();
        ProductVariant::whereKey($this->variant)->update(['sale_price' => '99']);
        $this->edit($id, 2, '3', ['shipping' => '5', 'discount' => '5'])->assertOk()->assertJsonPath('data.order.grand_total', '75.0000')->assertJsonPath('data.order.pending_total', '55.0000');
        $this->assertDatabaseHas('stock_balances', ['variant_id' => $this->variant, 'on_hand' => '10', 'reserved' => '3']);
        $this->assertDatabaseHas('order_items', ['order_id' => $id, 'unit_price' => '25']);
        $this->assertDatabaseCount('payments', 1);
        $this->edit($id, 3, '1')->assertOk();
        $this->edit($id, 4, '3')->assertOk();
        $r = DB::table('stock_reservations')->first();
        $this->assertSame('3.0000', bcsub((string) $r->quantity, (string) $r->released_quantity, 4));
    }

    public function test_overstock_and_below_deposit_are_atomic_and_stale_versions_fail(): void
    {
        $id = $this->basket();
        $this->edit($id, 0, '2')->assertOk();
        $this->postJson($this->root()."/sales/orders/$id/payment", ['version' => 1, 'request_key' => (string) Str::uuid(), 'amount' => '40', 'payment_method' => 'cash'])->assertOk();
        $this->postJson($this->root()."/baskets/$id/preview", ['version' => 2, 'lines' => [['variant_id' => $this->variant, 'quantity' => '1']], 'shipping' => '0', 'discount' => '0'])->assertUnprocessable();
        $this->edit($id, 2, '11')->assertConflict();
        $this->postJson($this->root()."/baskets/$id/preview", ['version' => 0, 'lines' => [], 'shipping' => '0', 'discount' => '0'])->assertConflict();
        $this->assertDatabaseHas('stock_balances', ['variant_id' => $this->variant, 'reserved' => '2']);
    }

    public function test_grid_filters_numbers_and_close_are_independent_from_payment_dispatch(): void
    {
        $id = $this->basket();
        $other = $this->basket(Customer::factory()->create(['store_id' => $this->store]));
        $this->postJson($this->root()."/baskets/$id/number", ['version' => 0, 'request_key' => (string) Str::uuid(), 'number' => '12'])->assertOk()->assertJsonPath('data.order.id', $id)->assertJsonPath('data.order.basket_number', '12');
        $this->postJson($this->root()."/baskets/$other/number", ['version' => 0, 'request_key' => (string) Str::uuid(), 'number' => '12'])->assertConflict();
        $this->edit($id, 1, '1')->assertOk();
        $this->getJson($this->root().'/baskets?filter=without_deposit&q=12')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson($this->root()."/sales/orders/$id/invoice", ['version' => 2, 'request_key' => (string) Str::uuid()])->assertOk();
        $this->getJson($this->root().'/baskets?filter=invoice_sent')->assertOk()->assertJsonCount(0, 'data');
        $this->postJson($this->root()."/baskets/$id/dispatch", ['version' => 3, 'request_key' => (string) Str::uuid()])->assertConflict();
        $this->postJson($this->root()."/sales/orders/$id/deliver", ['version' => 3, 'request_key' => (string) Str::uuid()])->assertOk();
        $this->postJson($this->root()."/baskets/$id/dispatch", ['version' => 4, 'request_key' => (string) Str::uuid()])->assertOk();
        $this->getJson($this->root().'/baskets?filter=shipped')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson($this->root()."/sales/orders/$id")->assertOk()
            ->assertJsonPath('data.shipping.source', 'manual')->assertJsonPath('data.shipping.paid', false)
            ->assertJsonPath('data.shipping.sent', false)->assertJsonPath('data.shipping.id', null);
        $this->getJson($this->root().'/baskets?filter=paid')->assertOk()->assertJsonCount(0, 'data');
        $this->assertDatabaseCount('invoices', 1);
    }

    public function test_another_apartado_requires_the_open_one_to_be_fully_paid(): void
    {
        $id = $this->basket();
        $url = $this->root().'/baskets';
        $new = ['customer_id' => $this->customer->id, 'warehouse_id' => $this->warehouse];
        $this->postJson($url, $new + ['request_key' => (string) Str::uuid()])->assertConflict()->assertJsonPath('existing_basket.id', $id);
        $this->edit($id, 0, '1')->assertOk();
        $payment = ['payment_method' => 'cash'];
        $this->postJson($this->root()."/sales/orders/$id/payment", $payment + ['version' => 1, 'amount' => '10', 'request_key' => (string) Str::uuid()])->assertOk();
        $this->postJson($url, $new + ['request_key' => (string) Str::uuid()])->assertConflict()->assertJsonPath('existing_basket.id', $id);
        $this->assertDatabaseCount('orders', 1);
        $this->postJson($this->root()."/sales/orders/$id/payment", $payment + ['version' => 2, 'amount' => '15', 'request_key' => (string) Str::uuid()])->assertOk();
        $next = $this->postJson($url, $new + ['request_key' => (string) Str::uuid()])->assertCreated()->json('data.order.id');
        $this->assertNotSame($id, $next);
        $this->assertDatabaseCount('orders', 2);
    }

    public function test_a_one_time_shipping_destination_does_not_update_customer_details(): void
    {
        $id = $this->basket();
        $this->edit($id, 0, '1')->assertOk();
        $this->customer->forceFill(['shipping_address' => ['line1' => '10 Original Ave'], 'address' => null, 'phone' => null, 'email' => null])->save();
        $original = $this->customer->fresh()->only(['shipping_address', 'address', 'phone', 'email', 'lock_version']);
        DB::table('shipping_settings')->insert([
            'store_id' => $this->store, 'mode' => 'test', 'test_api_key_encrypted' => Crypt::encryptString('fixture-key'),
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://api.easypost.com/v2/shipments' => Http::response(['id' => 'shp_alternate', 'rates' => []])]);
        $destination = ['name' => 'Alternate recipient', 'street1' => '22 Alternate Ave', 'city' => 'Hartford', 'state' => 'CT', 'zip' => '06103', 'phone' => '+12025550123', 'email' => 'alternate@example.test'];

        $this->postJson($this->root().'/shipping/quote', [
            'order_id' => $id, 'one_time_address' => true, 'to_address' => $destination,
            'parcel' => ['length' => 9, 'width' => 8, 'height' => 1, 'weight' => 16],
        ])->assertCreated()->assertJsonPath('data.customer_address_saved', false)
            ->assertJsonPath('data.shipment.to_address.street1', $destination['street1']);
        $this->assertSame($original, $this->customer->fresh()->only(array_keys($original)));
        Http::assertSent(fn ($request) => $request['shipment']['to_address']['zip'] === $destination['zip']);
    }

    public function test_cancelled_baskets_are_excluded_from_shipping_orders_and_history(): void
    {
        $id = $this->basket();
        $this->edit($id, 0, '1')->assertOk();
        $root = $this->root().'/shipping';
        $quote = Shipment::create([
            'store_id' => $this->store, 'order_id' => $id, 'mode' => 'production',
            'status' => 'quoted', 'easypost_shipment_id' => 'shp_cancelled_basket',
        ]);
        $manual = Shipment::create([
            'store_id' => $this->store, 'mode' => 'production',
            'status' => 'quoted', 'easypost_shipment_id' => 'shp_manual',
        ]);
        $this->getJson("$root/shipments?status=quoted")->assertOk()->assertJsonPath('meta.total', 2);

        $this->postJson($this->root()."/sales/orders/$id/cancel", ['version' => 1, 'request_key' => (string) Str::uuid()])->assertOk();

        $this->getJson("$root/pending-orders?filter=all")->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('counts.all', 0);
        $this->getJson("$root/shipments?status=quoted")->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $manual->id);
        $this->assertDatabaseHas('shipments', ['id' => $quote->id, 'order_id' => $id]);
    }

    public function test_shipping_queue_orders_by_label_age_and_filters_before_paging(): void
    {
        $root = $this->root().'/shipping';
        $ids = [];
        foreach ([$this->customer, Customer::factory()->create(['shipping_address' => [
            'line1' => '1 Main St', 'city' => 'Hartford', 'state' => 'CT', 'postal_code' => '06101',
        ]])] as $customer) {
            $ids[] = $id = $this->basket($customer);
            $this->edit($id, 0, '1')->assertOk();
            $this->postJson($this->root()."/sales/orders/$id/payment", [
                'version' => 1, 'request_key' => (string) Str::uuid(), 'amount' => '25', 'payment_method' => 'cash',
            ])->assertOk();
        }
        $this->getJson("$root/pending-orders?filter=without_label&queue=ready")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ids[1])->assertJsonPath('queue_counts.waiting', 1);
        $this->getJson($this->root().'/baskets?filter=no_label')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ids[1]);
        $this->getJson($this->root().'/baskets?filter=waiting_address')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ids[0]);
        foreach ($ids as $index => $id) {
            $labels[] = Shipment::create([
                'store_id' => $this->store, 'order_id' => $id, 'mode' => 'production',
                'status' => 'purchased', 'purchased_at' => now()->subDays($index),
                'label_url' => 'https://example.test/label.pdf',
            ]);
        }
        $url = "$root/pending-orders?filter=with_label";
        $this->getJson("$url&queue=unprinted")->assertOk()->assertJsonPath('data.0.id', $ids[0])
            ->assertJsonPath('queue_counts.unprinted', 2)->assertJsonPath('meta.total', 2);
        foreach ([1, 2] as $attempt) {
            $this->postJson("$root/shipments/{$labels[0]->id}/mark-printed")->assertOk()->assertJsonPath('data.print_count', 1);
        }
        $this->getJson("$url&queue=unprinted")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ids[1])->assertJsonPath('queue_counts.printed', 1);
        $this->getJson("$url&queue=printed")->assertOk()->assertJsonPath('data.0.id', $ids[0]);
        $this->getJson($this->root().'/baskets?filter=dispatch_pending')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ids[0])->assertJsonPath('data.0.shipped', false);
        $this->getJson($this->root().'/baskets?filter=label')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ids[1]);
        $labels[0]->applyTracker(['status' => 'delivered']);
        $labels[1]->applyTracker(['status' => 'failure']);
        $this->getJson($this->root().'/baskets?filter=delivered')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ids[0]);
        $this->getJson($this->root().'/baskets?filter=incident')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ids[1]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'shipping.label.printed', 'entity_id' => $labels[0]->id]);
    }

    public function test_print_status_and_dispatch_evidence_are_independent(): void
    {
        $id = $this->basket();
        $this->edit($id, 0, '1')->assertOk();
        $this->postJson($this->root()."/sales/orders/$id/payment", [
            'version' => 1, 'request_key' => (string) Str::uuid(), 'amount' => '25', 'payment_method' => 'cash',
        ])->assertOk();
        $shipment = Shipment::create([
            'store_id' => $this->store, 'order_id' => $id, 'mode' => 'production',
            'status' => 'purchased', 'purchased_at' => now(), 'tracking_status' => 'unknown',
            'label_url' => 'https://example.test/label.pdf',
        ]);
        $root = $this->root().'/shipping';
        DB::table('orders')->where('id', $id)->update(['shipped_at' => now()]);
        $this->getJson("$root/pending-orders?filter=with_label")->assertOk()
            ->assertJsonPath('data.0.dispatch_source', 'unverified')
            ->assertJsonPath('data.0.shipping_stage', 'with_label');
        $this->getJson("$root/pending-orders?filter=shipped")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("$root/shipments?status=purchased&print_status=unprinted")->assertOk()->assertJsonCount(1, 'data');
        Http::fake(['https://example.test/label.pdf' => Http::response('%PDF-fixture', 200, ['Content-Type' => 'application/pdf'])]);
        $this->postJson("$root/batch-labels", ['shipment_ids' => [$shipment->id]])->assertOk()
            ->assertJsonPath('data.labels.0.id', $shipment->id);
        $this->assertNull($shipment->fresh()->printed_at);
        $this->postJson("$root/shipments/{$shipment->id}/mark-printed")->assertOk();
        $this->getJson("$root/shipments?status=purchased&print_status=printed")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("$root/shipments?status=purchased&dispatch_status=shipped")->assertOk()->assertJsonCount(0, 'data');
        DB::table('audit_logs')->insert([
            'event' => 'basket.dispatched', 'entity_type' => 'orders', 'entity_id' => $id, 'occurred_at' => now(),
        ]);
        $this->getJson("$root/pending-orders?filter=shipped")->assertOk()
            ->assertJsonPath('data.0.dispatch_source', 'manual');
        $this->getJson("$root/shipments?status=purchased&dispatch_status=shipped")->assertOk()->assertJsonCount(1, 'data');
        $shipment->update(['tracking_status' => 'in_transit']);
        $this->getJson("$root/pending-orders?filter=shipped")->assertOk()
            ->assertJsonPath('data.0.dispatch_source', 'carrier');
        $this->getJson("$root/pending-orders?filter=with_label")->assertOk()->assertJsonCount(0, 'data')
            ->assertJsonPath('counts.without_label', 0)->assertJsonPath('counts.with_label', 0)
            ->assertJsonPath('counts.shipped', 1)->assertJsonPath('counts.all', 1);
        $this->getJson("$root/shipments?status=purchased&dispatch_status=shipped")->assertOk()->assertJsonCount(1, 'data');
        $withoutLabel = $this->basket(Customer::factory()->create(['store_id' => $this->store]));
        $this->edit($withoutLabel, 0, '1')->assertOk();
        $this->postJson($this->root()."/sales/orders/$withoutLabel/payment", [
            'version' => 1, 'request_key' => (string) Str::uuid(), 'amount' => '25', 'payment_method' => 'cash',
        ])->assertOk();
        $this->getJson("$root/pending-orders?filter=without_label")->assertOk()
            ->assertJsonPath('data.0.id', $withoutLabel)->assertJsonPath('counts.all', 2);
        DB::table('orders')->where('id', $withoutLabel)->update(['shipped_at' => now()]);
        DB::table('audit_logs')->insert([
            'event' => 'basket.dispatched', 'entity_type' => 'orders', 'entity_id' => $withoutLabel, 'occurred_at' => now(),
        ]);
        $this->getJson("$root/pending-orders?filter=without_label")->assertOk()->assertJsonCount(0, 'data')
            ->assertJsonPath('counts.without_label', 0)->assertJsonPath('counts.with_label', 0)
            ->assertJsonPath('counts.shipped', 2)->assertJsonPath('counts.all', 2);
        $this->getJson("$root/pending-orders?filter=shipped")->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_shipping_orders_report_payment_and_invoice_separately_from_the_label(): void
    {
        $id = $this->basket();
        $this->edit($id, 0, '1')->assertOk();
        $shipping = $this->root().'/shipping/pending-orders?filter=without_label';
        $order = $this->root()."/sales/orders/$id";
        $this->getJson($shipping)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($this->root().'/baskets?filter=all')->assertOk()->assertJsonPath('data.0.paid', false)
            ->assertJsonPath('data.0.deposit', '0.0000')->assertJsonPath('data.0.pending', '25.0000');

        $this->postJson("$order/payment", ['version' => 1, 'request_key' => (string) Str::uuid(), 'amount' => '10', 'payment_method' => 'cash'])->assertOk();
        $this->postJson("$order/invoice", ['version' => 2, 'request_key' => (string) Str::uuid()])->assertOk();
        $this->getJson($shipping)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($this->root().'/baskets?filter=all')->assertOk()->assertJsonPath('data.0.paid', false)
            ->assertJsonPath('data.0.closed', true)->assertJsonPath('data.0.invoice_generated', true)
            ->assertJsonPath('data.0.deposit', '10.0000')->assertJsonPath('data.0.pending', '15.0000');

        $this->postJson("$order/payment", ['version' => 3, 'request_key' => (string) Str::uuid(), 'amount' => '15', 'payment_method' => 'cash'])->assertOk();
        $this->getJson($shipping)->assertOk()->assertJsonPath('data.0.paid', true)
            ->assertJsonPath('data.0.pending_total', '0.0000')->assertJsonPath('data.0.shipping_stage', 'without_label');

        $newer = $this->basket(Customer::factory()->create(['store_id' => $this->store]));
        $this->edit($newer, 0, '1')->assertOk();
        $this->postJson($this->root()."/sales/orders/$newer/payment", ['version' => 1, 'request_key' => (string) Str::uuid(), 'amount' => '5', 'payment_method' => 'cash'])->assertOk();
        $this->getJson($shipping)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        $this->getJson($order)->assertOk()->assertJsonPath('data.shipping.paid', true)->assertJsonPath('data.shipping.id', null);
    }
}
