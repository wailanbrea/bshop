<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Business\AuditTrailService;
use App\Domain\Business\IdempotentAction;
use App\Domain\Business\StoreContext;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CustomerController extends Controller
{
    public function show(Request $request, StoreContext $context)
    {
        return response()->json(['data' => Customer::where('store_id', $context->store()->id)->findOrFail($request->route('customer'))]);
    }

    public function status(Request $request, StoreContext $context, IdempotentAction $once, AuditTrailService $audit)
    {
        $data = $request->validate(['request_key' => ['required', 'uuid'], 'version' => ['required', 'integer', 'min:0'], 'status' => ['required', 'in:active,archived']]);
        $id = (int) $request->route('customer');
        $key = $data['request_key'];
        unset($data['request_key']);
        $result = $once->run('customers.status', $key, [$request->user()->id, $context->store()->id, $id], $data, function () use ($request, $context) {
            abort_unless(User::whereKey($request->user()->id)->sharedLock()->firstOrFail()->permits('customers.manage'), 403);
            abort_unless(DB::table('store_user')->where('user_id', $request->user()->id)->where('store_id', $context->store()->id)->sharedLock()->first(), 404);
        }, function () use ($id, $data, $request, $audit, $context) {
            $customer = Customer::where('store_id', $context->store()->id)->whereKey($id)->lockForUpdate()->firstOrFail();
            abort_if($customer->lock_version !== (int) $data['version'], 409, 'El cliente cambió. Actualiza su ficha.');
            if ($customer->status !== $data['status']) {
                $before = $customer->only(['status', 'lock_version']);
                $customer->status = $data['status'];
                $customer->lock_version++;
                $customer->save();
                $audit->record($data['status'] === 'archived' ? 'customer.archived' : 'customer.reactivated', $customer, before: $before, after: $customer->only(['status', 'lock_version']), actor: $request->user());
            }

            return ['customer' => $customer->toArray()];
        });

        return response()->json(['data' => $result]);
    }

    public function update(Request $request, StoreContext $context, IdempotentAction $once, AuditTrailService $audit)
    {
        $data = $request->validate(['request_key' => ['required', 'uuid'], 'version' => ['required', 'integer', 'min:0'], 'full_name' => ['required', 'string', 'max:180'], 'phone' => ['nullable', 'string', 'max:40'], 'email' => ['nullable', 'email', 'max:190'], 'address' => ['nullable', 'string', 'max:255'], 'shipping_address' => ['nullable', 'array:line1,line2,city,state,postal_code,country'], 'shipping_address.*' => ['nullable', 'string', 'max:120'], 'preferred_contact' => ['nullable', 'in:whatsapp,email,sms'], 'notes' => ['nullable', 'string', 'max:4000'], 'allow_reservation_without_deposit' => ['sometimes', 'boolean']]);
        $id = (int) $request->route('customer');
        $result = $once->run('customers.update', $data['request_key'], [$request->user()->id, $context->store()->id, $id], $data, function () use ($request, $context) {
            abort_unless(User::whereKey($request->user()->id)->sharedLock()->firstOrFail()->permits('customers.manage'), 403);
            abort_unless(DB::table('store_user')->where('user_id', $request->user()->id)->where('store_id', $context->store()->id)->sharedLock()->first(), 404);
        }, function () use ($id, $data, $request, $audit, $context) {
            $customer = Customer::where('store_id', $context->store()->id)->whereKey($id)->lockForUpdate()->firstOrFail();
            abort_if($customer->lock_version !== (int) $data['version'], 409, 'El cliente cambió. Actualiza su ficha.');
            $before = $customer->only(['full_name', 'phone', 'email', 'address', 'shipping_address', 'preferred_contact', 'notes']);
            $customer->fill(collect($data)->except(['request_key', 'version'])->all());
            $customer->lock_version++;
            $customer->save();
            $audit->record('customer.updated', $customer, before: $before, after: $customer->only(['full_name', 'phone', 'email', 'address', 'shipping_address', 'preferred_contact', 'notes']), actor: $request->user());

            return ['customer' => $customer->toArray()];
        });

        return response()->json(['data' => $result]);
    }

    public function requestStatus(Request $request, StoreContext $context)
    {
        $data = $request->validate(['action' => ['nullable', 'in:create,update,status']]);
        $record = DB::table('idempotency_requests')->where('operation', 'customers.'.($data['action'] ?? 'create'))->where('request_key', strtolower($request->route('key')))->where('status', 'completed')->firstOrFail();
        $result = json_decode($record->response_data, true, flags: JSON_THROW_ON_ERROR);
        abort_unless(($result['_identity'][0] ?? null) === $request->user()->id && ($result['_identity'][1] ?? null) === $context->store()->id, 404);

        return response()->json(['data' => ['customer' => Customer::where('store_id', $context->store()->id)->findOrFail($result['customer']['id']), 'replay' => true]]);
    }

    public function index(Request $request, StoreContext $context)
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'in:active,archived,all'],
            'purchases' => ['nullable', 'in:all,with_purchases,without_purchases'],
            'sort' => ['nullable', 'in:purchases_first,name'],
        ]);
        $storeBase = Customer::query()->where('store_id', $context->store()->id);
        $registeredTotal = (clone $storeBase)->count();
        $activeTotal = (clone $storeBase)->where('status', 'active')->count();
        $archivedTotal = $registeredTotal - $activeTotal;

        $query = (clone $storeBase)
            ->select('customers.*')
            ->selectSub(
                DB::table('orders')
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('orders.customer_id', 'customers.id')
                    ->whereColumn('orders.store_id', 'customers.store_id')
                    ->where('orders.status', '!=', 'cancelled'),
                'purchase_count'
            );

        if (($data['status'] ?? 'active') !== 'all') {
            $query->where('status', $data['status'] ?? 'active');
        }
        $purchasesFilter = $data['purchases'] ?? 'all';
        if ($purchasesFilter === 'with_purchases') {
            $query->whereExists(fn ($sub) => $sub->select(DB::raw(1))
                ->from('orders')
                ->whereColumn('orders.customer_id', 'customers.id')
                ->whereColumn('orders.store_id', 'customers.store_id')
                ->where('orders.status', '!=', 'cancelled'));
        } elseif ($purchasesFilter === 'without_purchases') {
            $query->whereNotExists(fn ($sub) => $sub->select(DB::raw(1))
                ->from('orders')
                ->whereColumn('orders.customer_id', 'customers.id')
                ->whereColumn('orders.store_id', 'customers.store_id')
                ->where('orders.status', '!=', 'cancelled'));
        }
        if (! empty($data['q'])) {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($data['q'])).'%';
            $query->where(fn ($q) => $q->whereRaw("full_name LIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("phone LIKE ? ESCAPE '!'", [$pattern])->orWhereRaw("email LIKE ? ESCAPE '!'", [$pattern]));
        }

        $sort = $data['sort'] ?? 'purchases_first';
        if ($sort === 'purchases_first') {
            $query->orderByDesc('purchase_count')->orderBy('full_name');
        } else {
            $query->orderBy('full_name');
        }

        $page = $query->paginate(15);

        return response()->json([
            'data' => $page->items(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
                'registered_total' => $registeredTotal,
                'active_total' => $activeTotal,
                'archived_total' => $archivedTotal,
            ],
        ]);
    }

    public function create(Request $request, StoreContext $context, IdempotentAction $idempotency, AuditTrailService $audit)
    {
        $data = $request->validate(['request_key' => ['required', 'uuid'], 'full_name' => ['required', 'string', 'max:180'], 'phone' => ['nullable', 'string', 'max:40'], 'email' => ['nullable', 'email', 'max:190'], 'address' => ['nullable', 'string', 'max:255'], 'shipping_address' => ['nullable', 'array:line1,line2,city,state,postal_code,country'], 'shipping_address.*' => ['nullable', 'string', 'max:120'], 'preferred_contact' => ['nullable', 'in:whatsapp,email,sms'], 'notes' => ['nullable', 'string', 'max:4000'], 'allow_reservation_without_deposit' => ['sometimes', 'boolean']]);
        $key = $data['request_key'];
        unset($data['request_key']);
        $result = $idempotency->run('customers.create', $key, [$request->user()->id, $context->store()->id], $data,
            function () use ($request, $context) {
                abort_unless(User::whereKey($request->user()->id)->sharedLock()->firstOrFail()->permits('customers.manage'), 403);
                abort_unless(DB::table('store_user')->where('user_id', $request->user()->id)->where('store_id', $context->store()->id)->sharedLock()->first(), 404);
            }, function () use ($data, $audit, $request, $context) {
                $customer = Customer::create([...$data, 'store_id' => $context->store()->id]);
                $audit->record('customer.created', $customer, actor: $request->user());

                return ['customer' => $customer->toArray()];
            });

        return response()->json(['data' => $result], $result['replay'] ? 200 : 201);
    }

    public function import(Request $request, StoreContext $context, AuditTrailService $audit)
    {
        $data = $request->validate([
            'default_country_code' => ['nullable', 'string', 'regex:/^\+[1-9][0-9]{0,3}$/D'],
            'enrich_existing' => ['sometimes', 'boolean'],
            'contacts' => ['required', 'array', 'min:1', 'max:500'],
            'contacts.*.full_name' => ['required', 'string', 'max:180'],
            'contacts.*.phone' => ['nullable', 'string', 'max:40'],
            'contacts.*.email' => ['nullable', 'email', 'max:190'],
            'contacts.*.address' => ['nullable', 'string', 'max:255'],
            'contacts.*.shipping_address' => ['nullable', 'array:line1,line2,city,state,postal_code,country'],
            'contacts.*.shipping_address.*' => ['nullable', 'string', 'max:120'],
            'contacts.*.preferred_contact' => ['nullable', 'in:whatsapp,email,sms'],
            'contacts.*.notes' => ['nullable', 'string', 'max:4000'],
        ]);

        $storeId = $context->store()->id;
        $defaultCode = $data['default_country_code'] ?? '+1';
        $enrichExisting = (bool) ($data['enrich_existing'] ?? true);

        $normalizePhone = function (?string $raw) use ($defaultCode): ?string {
            if ($raw === null || trim($raw) === '') {
                return null;
            }
            $trimmed = trim($raw);
            $hasPlus = str_starts_with($trimmed, '+');
            $digits = preg_replace('/\D+/', '', $trimmed);
            if ($digits === '' || strlen($digits) < 7) {
                return $trimmed;
            }
            if ($hasPlus) {
                return '+'.$digits;
            }
            if (strlen($digits) === 10 && $defaultCode === '+1') {
                return '+1'.$digits;
            }
            if (strlen($digits) === 11 && str_starts_with($digits, '1') && $defaultCode === '+1') {
                return '+'.$digits;
            }

            return $defaultCode.$digits;
        };

        $normalizeName = function (string $raw): string {
            $clean = preg_replace('/\s+/u', ' ', trim($raw)) ?? trim($raw);
            $clean = trim($clean, " \t\n\r\0\x0B.,;:-?");

            return Str::ascii(mb_strtolower($clean));
        };

        $shippingKeys = ['line1', 'line2', 'city', 'state', 'postal_code', 'country'];

        $cleanShipping = function (?array $raw) use ($shippingKeys): array {
            if (! is_array($raw)) {
                return [];
            }
            $out = [];
            foreach ($shippingKeys as $key) {
                $val = isset($raw[$key]) ? trim((string) $raw[$key]) : '';
                if ($val !== '') {
                    $out[$key] = mb_substr($val, 0, 120);
                }
            }

            return $out;
        };

        $formatAddress = function (array $shipping): ?string {
            if (empty($shipping)) {
                return null;
            }
            $stateZip = trim(($shipping['state'] ?? '').' '.($shipping['postal_code'] ?? ''));
            $parts = array_values(array_filter([
                $shipping['line1'] ?? null,
                $shipping['line2'] ?? null,
                $shipping['city'] ?? null,
                $stateZip !== '' ? $stateZip : null,
                $shipping['country'] ?? null,
            ], fn ($v) => $v !== null && $v !== ''));

            if (empty($parts)) {
                return null;
            }

            return mb_substr(implode(', ', $parts), 0, 255);
        };

        $summary = DB::transaction(function () use ($data, $storeId, $enrichExisting, $normalizePhone, $normalizeName, $shippingKeys, $cleanShipping, $formatAddress, $audit, $request, $context) {
            abort_unless(User::whereKey($request->user()->id)->sharedLock()->firstOrFail()->permits('customers.manage'), 403);
            abort_unless(DB::table('store_user')->where('user_id', $request->user()->id)->where('store_id', $storeId)->sharedLock()->first(), 404);

            $existing = Customer::where('store_id', $storeId)->get();
            /** @var array<string, Customer> $byPhone */
            $byPhone = [];
            /** @var array<string, Customer> $byEmail */
            $byEmail = [];
            /** @var array<string, Customer> $byName */
            $byName = [];

            foreach ($existing as $c) {
                $digits = preg_replace('/\D+/', '', (string) $c->phone);
                if (strlen($digits) >= 7 && ! isset($byPhone[$digits])) {
                    $byPhone[$digits] = $c;
                }
                $emailKey = mb_strtolower(trim((string) $c->email));
                if ($emailKey !== '' && ! isset($byEmail[$emailKey])) {
                    $byEmail[$emailKey] = $c;
                }
                $nameKey = $normalizeName((string) $c->full_name);
                if ($nameKey !== '' && ! isset($byName[$nameKey])) {
                    $byName[$nameKey] = $c;
                }
            }

            $created = [];
            $updatedCount = 0;
            $skipped = 0;

            foreach ($data['contacts'] as $row) {
                $name = trim($row['full_name']);
                $nameKey = $normalizeName($name);
                if ($name === '' || $nameKey === '') {
                    $skipped++;
                    continue;
                }

                $phone = $normalizePhone($row['phone'] ?? null);
                $digits = preg_replace('/\D+/', '', (string) $phone);
                $email = ! empty($row['email']) ? trim($row['email']) : null;
                $emailKey = $email !== null ? mb_strtolower($email) : '';
                $shipping = $cleanShipping($row['shipping_address'] ?? null);
                $address = ! empty($row['address']) ? mb_substr(trim($row['address']), 0, 255) : $formatAddress($shipping);
                $preferredContact = $row['preferred_contact'] ?? null;
                $notes = ! empty($row['notes']) ? mb_substr(trim($row['notes']), 0, 4000) : null;

                $match = null;
                if (strlen($digits) >= 7 && isset($byPhone[$digits])) {
                    $match = $byPhone[$digits];
                } elseif ($emailKey !== '' && isset($byEmail[$emailKey])) {
                    $match = $byEmail[$emailKey];
                } elseif (isset($byName[$nameKey])) {
                    $match = $byName[$nameKey];
                }

                if ($match !== null) {
                    if (! $enrichExisting) {
                        $skipped++;
                        continue;
                    }

                    $dirty = false;

                    if (trim((string) $match->phone) === '' && $phone !== null) {
                        $match->phone = $phone;
                        if (strlen($digits) >= 7) {
                            $byPhone[$digits] = $match;
                        }
                        $dirty = true;
                    }

                    if (trim((string) $match->email) === '' && $email !== null) {
                        $match->email = $email;
                        if ($emailKey !== '') {
                            $byEmail[$emailKey] = $match;
                        }
                        $dirty = true;
                    }

                    if (! empty($shipping)) {
                        $currentShipping = is_array($match->shipping_address) ? $match->shipping_address : [];
                        $mergedShipping = $currentShipping;
                        $shippingChanged = false;
                        foreach ($shippingKeys as $k) {
                            $currentVal = trim((string) ($currentShipping[$k] ?? ''));
                            if ($currentVal === '' && isset($shipping[$k])) {
                                $mergedShipping[$k] = $shipping[$k];
                                $shippingChanged = true;
                            }
                        }
                        if ($shippingChanged) {
                            $match->shipping_address = $mergedShipping;
                            $dirty = true;
                        }
                    }

                    if (trim((string) $match->address) === '' && $address !== null) {
                        $match->address = $address;
                        $dirty = true;
                    }

                    if (trim((string) $match->preferred_contact) === '' && $preferredContact !== null) {
                        $match->preferred_contact = $preferredContact;
                        $dirty = true;
                    }

                    if ($notes !== null) {
                        $existingNotes = trim((string) $match->notes);
                        if ($existingNotes === '') {
                            $match->notes = $notes;
                            $dirty = true;
                        } elseif (mb_stripos($existingNotes, $notes) === false) {
                            $match->notes = mb_substr($existingNotes."\n".$notes, 0, 4000);
                            $dirty = true;
                        }
                    }

                    if ($dirty) {
                        $match->lock_version = ((int) $match->lock_version) + 1;
                        $match->save();
                        $updatedCount++;
                    } else {
                        $skipped++;
                    }

                    continue;
                }

                $customer = Customer::create([
                    'store_id' => $storeId,
                    'full_name' => $name,
                    'phone' => $phone,
                    'email' => $email,
                    'address' => $address,
                    'shipping_address' => ! empty($shipping) ? $shipping : null,
                    'preferred_contact' => $preferredContact,
                    'notes' => $notes ?? 'Importado desde contactos',
                ]);

                if (strlen($digits) >= 7) {
                    $byPhone[$digits] = $customer;
                }
                if ($emailKey !== '') {
                    $byEmail[$emailKey] = $customer;
                }
                $byName[$nameKey] = $customer;
                $created[] = $customer->toArray();
            }

            if (count($created) > 0 || $updatedCount > 0) {
                $audit->record('customer.batch_imported', $context->store(), after: [
                    'store_id' => $storeId,
                    'created' => count($created),
                    'updated' => $updatedCount,
                    'skipped' => $skipped,
                ], actor: $request->user());
            }

            return [
                'created_count' => count($created),
                'updated_count' => $updatedCount,
                'skipped_count' => $skipped,
                'total_submitted' => count($data['contacts']),
                'customers' => array_slice($created, 0, 20),
            ];
        });

        return response()->json(['data' => $summary], 201);
    }
}
