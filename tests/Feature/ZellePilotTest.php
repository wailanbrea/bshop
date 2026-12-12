<?php

namespace Tests\Feature;

use App\Domain\Business\InstallBusiness;
use App\Http\Controllers\Api\V1\ZellePilotController;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ZellePilotTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/integrations/zelle/events';

    private const EVENT = ['event_id' => '111111111-222222222', 'payer' => 'TEST  SHOP', 'amount' => '1,250.50'];

    public function test_device_only_records_unverified_events_and_can_be_revoked(): void
    {
        $owner = User::factory()->create();
        app(InstallBusiness::class)->create($owner, [
            'name' => 'QA', 'default_currency' => 'USD', 'timezone' => 'UTC', 'store_name' => 'Principal',
        ]);
        $root = '/api/v1/business/stores/'.Store::firstOrFail()->id.'/zelle-pilot';
        $this->getJson($root)->assertUnauthorized();
        $this->actingAs($owner)->postJson(self::URL, self::EVENT)->assertUnauthorized();
        $token = $this->postJson("$root/devices")->assertCreated()->json('token');
        $this->postJson("$root/devices")->assertConflict();
        $this->assertNotSame($token, DB::table('zelle_pilot_devices')->value('token_hash'));
        $this->app['auth']->forgetGuards();
        $this->app['session']->flush();
        $this->withHeader('X-Zelle-Key', $token);
        $this->getJson($root)->assertUnauthorized();
        $this->postJson("$root/devices")->assertUnauthorized();
        $this->postJson(self::URL, self::EVENT + ['sms' => 'private'])->assertUnprocessable();
        foreach (['0.00', '-1.00', '1.000', '1,00'] as $amount) {
            $this->postJson(self::URL, [...self::EVENT, 'amount' => $amount])->assertUnprocessable();
        }
        $this->postJson(self::URL, [...self::EVENT, 'payer' => 'Code 123456'])->assertUnprocessable();
        $this->assertDatabaseCount('zelle_pilot_events', 0);
        $this->postJson(self::URL, self::EVENT)->assertCreated()->assertJsonPath('status', 'received');
        $this->postJson(self::URL, self::EVENT)->assertOk()->assertJsonPath('status', 'already_received');
        $this->postJson(self::URL, [...self::EVENT, 'amount' => '9.00'])->assertConflict();
        $this->postJson(self::URL, [...self::EVENT, 'event_id' => '222222222-333333333'])
            ->assertCreated()->assertJsonPath('status', 'possible_duplicate');
        $this->travel(11)->minutes();
        $this->postJson(self::URL, [...self::EVENT, 'event_id' => '333333333-444444444'])
            ->assertCreated()->assertJsonPath('status', 'received');
        $this->assertNotSame('TEST SHOP', DB::table('zelle_pilot_events')->value('payer'));
        $device = $this->actingAs($owner)->getJson($root)->assertOk()->assertJsonCount(3, 'events')
            ->assertJsonPath('events.0.amount', '1250.50')->assertJsonPath('events.0.payer', 'TEST SHOP')
            ->assertJsonPath('events.1.duplicate', true)->assertDontSee($token)->json('device');
        $this->deleteJson("$root/devices/$device")->assertNoContent();
        $this->postJson(self::URL, self::EVENT)->assertUnauthorized();
        $this->getJson($root)->assertJsonPath('device', null)->assertJsonCount(3, 'events');
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_iphone_pattern_extracts_only_complete_payment_notifications(): void
    {
        $pattern = '~'.ZellePilotController::PATTERN.'~u';
        $example = "Chase | Zelle(R): TEST SHOP sent you $1,250.50 & it's ready now. Reply STOP to cancel these texts.";
        $this->assertSame(1, preg_match($pattern, $example, $groups));
        $this->assertSame(['TEST SHOP', '1,250.50'], array_slice($groups, 1));
        foreach (['Chase | Zelle(R): verification code 123456', $example.' extra', substr($example, 0, 40), str_replace('sent you', 'requested', $example)] as $invalid) {
            $this->assertSame(0, preg_match($pattern, $invalid));
        }
    }
}
