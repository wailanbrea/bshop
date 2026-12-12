<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Business\StoreContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ZellePilotController extends Controller
{
    // Shared with the iPhone guide. Only the two capture groups leave the phone.
    public const PATTERN = <<<'REGEX'
    \AChase \| Zelle\(R\): ([\p{L}\p{M} .&'’\-]{2,100}) sent you \$([0-9]{1,3},[0-9]{3}\.[0-9]{2}|[0-9]{1,6}\.[0-9]{2}) & it['’]s ready now\. Reply STOP to cancel these texts\.\z
    REGEX;

    public function index(StoreContext $context)
    {
        $store = $context->store()->id;
        $device = DB::table('zelle_pilot_devices')->where('store_id', $store)->whereNull('revoked_at')->first();
        $events = DB::table('zelle_pilot_events as e')->join('zelle_pilot_devices as d', 'd.id', '=', 'e.device_id')
            ->where('d.store_id', $store)->orderByDesc('e.id')->limit(50)->get(['e.*'])
            ->map(fn ($e) => [
                'id' => $e->id, 'payer' => Crypt::decryptString($e->payer),
                'amount' => number_format($e->cents / 100, 2, '.', ''),
                'duplicate' => (bool) $e->possible_duplicate,
                'received' => Carbon::parse($e->created_at)->toIso8601String(),
            ]);

        return response()->json([
            'device' => $device?->id,
            'last_seen' => $device?->last_seen_at ? Carbon::parse($device->last_seen_at)->toIso8601String() : null,
            'pattern' => self::PATTERN, 'events' => $events,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function issue(StoreContext $context)
    {
        $store = $context->store()->id;
        $token = bin2hex(random_bytes(32));
        DB::transaction(function () use ($store, $token) {
            DB::table('stores')->where('id', $store)->lockForUpdate()->first();
            abort_if(DB::table('zelle_pilot_devices')->where('store_id', $store)->whereNull('revoked_at')->exists(), 409);
            DB::table('zelle_pilot_devices')->insert([
                'store_id' => $store, 'token_hash' => hash('sha256', $token), 'created_at' => now(),
            ]);
        });

        return response()->json(['token' => $token], 201)->header('Cache-Control', 'private, no-store');
    }

    public function revoke(Request $request, StoreContext $context)
    {
        $updated = DB::table('zelle_pilot_devices')->where('store_id', $context->store()->id)
            ->where('id', $request->route('device'))->whereNull('revoked_at')
            ->update(['token_hash' => null, 'revoked_at' => now()]);
        abort_unless($updated, 404);

        return response()->noContent();
    }

    public function receive(Request $request)
    {
        $token = $request->header('X-Zelle-Key');
        abort_unless(is_string($token) && preg_match('/\A[a-f0-9]{64}\z/', $token), 401);
        abort_unless($request->isJson(), 415);
        abort_if(strlen($request->getContent()) > 1024, 413);

        return DB::transaction(function () use ($request, $token) {
            $device = DB::table('zelle_pilot_devices')->where('token_hash', hash('sha256', $token))
                ->whereNull('revoked_at')->lockForUpdate()->first();
            abort_unless($device && DB::table('stores')->where('id', $device->store_id)->where('is_active', true)->exists(), 401);
            $data = Validator::make(['event' => $request->json()->all()], [
                'event' => 'required|array:event_id,payer,amount',
                'event.event_id' => ['required', 'string', 'regex:/\A[0-9]{9}-[0-9]{9}\z/'],
                'event.payer' => ['required', 'string', "regex:/\\A[\\p{L}\\p{M} .&'’\\-]{2,100}\\z/u", 'regex:/\p{L}/u'],
                'event.amount' => ['required', 'string', 'regex:/\A(?:[0-9]{1,3},[0-9]{3}|[0-9]{1,6})\.[0-9]{2}\z/'],
            ])->validate()['event'];
            $cents = (int) str_replace([',', '.'], '', $data['amount']);
            abort_if($cents < 1, 422);
            $payer = preg_replace('/ +/', ' ', trim($data['payer']));
            $fingerprint = hash_hmac('sha256', $device->store_id.'|'.mb_strtoupper($payer).'|'.$cents, config('app.key'));
            $old = DB::table('zelle_pilot_events')->where('device_id', $device->id)->where('event_id', $data['event_id'])->first();
            abort_if($old && $old->fingerprint !== $fingerprint, 409);
            DB::table('zelle_pilot_devices')->where('id', $device->id)->update(['last_seen_at' => now()]);
            if ($old) {
                return response()->json(['status' => 'already_received']);
            }
            $duplicate = DB::table('zelle_pilot_events')->where('fingerprint', $fingerprint)
                ->where('created_at', '>=', now()->subMinutes(10))->exists();
            DB::table('zelle_pilot_events')->insert([
                'device_id' => $device->id, 'event_id' => $data['event_id'], 'created_at' => now(),
                'payer' => Crypt::encryptString($payer), 'cents' => $cents,
                'fingerprint' => $fingerprint, 'possible_duplicate' => $duplicate,
            ]);

            return response()->json(['status' => $duplicate ? 'possible_duplicate' : 'received'], 201);
        });
    }
}
