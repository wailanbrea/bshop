<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Business\StoreContext;
use App\Domain\Sales\WhatsAppInboxService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class WhatsAppInboxController extends Controller
{
    public function unreadSummary(StoreContext $context, WhatsAppInboxService $inbox)
    {
        return response()->json([
            'data' => $inbox->unreadSummary($context->store()->id),
        ]);
    }

    public function index(Request $request, StoreContext $context, WhatsAppInboxService $inbox)
    {
        $search = (string) $request->query('q', '');
        $data = $inbox->listConversations($context->store()->id, $search);
        $data['business_name'] = \App\Models\BusinessProfile::current()->name ?: $context->store()->name;

        return response()->json([
            'data' => $data,
        ]);
    }

    public function show(Request $request, StoreContext $context, WhatsAppInboxService $inbox)
    {
        return response()->json([
            'data' => $inbox->getThread($context->store()->id, (int) $request->route('conversation')),
        ]);
    }

    public function send(Request $request, StoreContext $context, WhatsAppInboxService $inbox)
    {
        $data = $request->validate([
            'body' => ['nullable', 'string', 'max:4096'],
            'attachment' => ['nullable', 'file', 'max:10240', 'mimes:jpg,jpeg,png,webp,pdf'],
        ]);

        $msg = $inbox->sendReply(
            $context->store()->id,
            (int) $request->route('conversation'),
            $data['body'] ?? null,
            $request->file('attachment'),
            $request->user(),
        );

        return response()->json(['data' => $msg], 201);
    }

    public function updateCrm(Request $request, StoreContext $context, WhatsAppInboxService $inbox)
    {
        $data = $request->validate([
            'assigned_user_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'crm_stage' => ['sometimes', 'string', 'in:new,quoting,reserved,payment_pending,closed_won'],
            'tag_ids' => ['sometimes', 'array', 'max:20'],
            'tag_ids.*' => ['integer', 'min:1'],
        ]);

        return response()->json([
            'data' => $inbox->updateConversationCrm($context->store()->id, (int) $request->route('conversation'), $data),
        ]);
    }

    public function addNote(Request $request, StoreContext $context, WhatsAppInboxService $inbox)
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'max:4096'],
        ]);

        return response()->json([
            'data' => $inbox->addInternalNote($context->store()->id, (int) $request->route('conversation'), $data['body'], $request->user()),
        ], 201);
    }

    public function createTag(Request $request, StoreContext $context, WhatsAppInboxService $inbox)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:40'],
            'color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);

        return response()->json([
            'data' => $inbox->createTag($context->store()->id, $data['name'], $data['color'] ?? '#6d28d9'),
        ], 201);
    }

    public function deleteTag(Request $request, StoreContext $context, WhatsAppInboxService $inbox)
    {
        $inbox->deleteTag($context->store()->id, (int) $request->route('tag'));

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function upsertQuickReply(Request $request, StoreContext $context, WhatsAppInboxService $inbox)
    {
        $data = $request->validate([
            'shortcut' => ['required', 'string', 'max:40'],
            'title' => ['nullable', 'string', 'max:80'],
            'body' => ['required', 'string', 'max:2000'],
        ]);

        return response()->json([
            'data' => $inbox->upsertQuickReply($context->store()->id, $data['shortcut'], $data['title'] ?? '', $data['body'], $request->user()),
        ], 201);
    }

    public function deleteQuickReply(Request $request, StoreContext $context, WhatsAppInboxService $inbox)
    {
        $inbox->deleteQuickReply($context->store()->id, (int) $request->route('quickReply'));

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function pendingRequests(Request $request, StoreContext $context, \App\Domain\Sales\WhatsAppAutoApartadoService $autoApartado)
    {
        $convId = $request->filled('conversation_id') ? $request->integer('conversation_id') : null;

        return response()->json([
            'data' => $autoApartado->listPendingRequests($context->store()->id, $convId),
        ]);
    }

    public function confirmRequest(Request $request, StoreContext $context, \App\Domain\Sales\WhatsAppAutoApartadoService $autoApartado)
    {
        $data = $request->validate([
            'deposit_amount' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'payment_method' => ['nullable', 'string', 'max:40'],
            'mark_trusted' => ['nullable', 'boolean'],
        ]);

        return response()->json([
            'data' => $autoApartado->confirmPendingRequest(
                $context,
                (int) $request->route('reservationRequest'),
                $request->user(),
                isset($data['deposit_amount']) ? (string) $data['deposit_amount'] : null,
                (string) ($data['payment_method'] ?? 'zelle'),
                (bool) ($data['mark_trusted'] ?? false),
            ),
        ]);
    }

    public function confirmRequestsBatch(Request $request, StoreContext $context, \App\Domain\Sales\WhatsAppAutoApartadoService $autoApartado)
    {
        $data = $request->validate([
            'request_ids' => ['required', 'array', 'min:1', 'max:30'],
            'request_ids.*' => ['integer', 'min:1'],
            'deposit_amount' => ['nullable', 'numeric', 'min:0'],
            'shipping' => ['nullable', 'numeric', 'min:0', 'max:9999.99'],
            'payment_method' => ['nullable', 'string', 'max:40'],
            'mark_trusted' => ['nullable', 'boolean'],
        ]);

        return response()->json([
            'data' => $autoApartado->confirmPendingRequestsBatch(
                $context,
                (int) $request->route('conversation'),
                $data['request_ids'],
                $request->user(),
                isset($data['deposit_amount']) ? (string) $data['deposit_amount'] : null,
                array_key_exists('shipping', $data) && $data['shipping'] !== null ? (string) $data['shipping'] : '10.00',
                (string) ($data['payment_method'] ?? 'zelle'),
                (bool) ($data['mark_trusted'] ?? false),
            ),
        ]);
    }

    public function cancelRequest(Request $request, StoreContext $context, \App\Domain\Sales\WhatsAppAutoApartadoService $autoApartado)
    {
        $autoApartado->cancelPendingRequest($context->store()->id, (int) $request->route('reservationRequest'));

        return response()->json(['data' => ['cancelled' => true]]);
    }

    public function createApartadoFromMessage(Request $request, StoreContext $context, \App\Domain\Sales\WhatsAppAutoApartadoService $autoApartado)
    {
        $data = $request->validate([
            'shipping' => ['nullable', 'numeric', 'min:0', 'max:9999.99'],
        ]);

        return response()->json([
            'data' => $autoApartado->createApartadoFromMessage(
                $context,
                (int) $request->route('conversation'),
                (int) $request->route('message'),
                $request->user(),
                array_key_exists('shipping', $data) && $data['shipping'] !== null ? (string) $data['shipping'] : '10.00',
            ),
        ]);
    }

    public function destroy(Request $request, StoreContext $context, WhatsAppInboxService $inbox)
    {
        $inbox->deleteConversation($context->store()->id, (int) $request->route('conversation'));

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function catalogPreview(Request $request, StoreContext $context, \App\Domain\Media\ObjectStorage $storage)
    {
        $rawCodes = (string) $request->query('codes', '');
        $storeId = $context->store()->id;
        preg_match_all('/\bK-(\d+)\b/i', $rawCodes, $matches);
        $ids = array_values(array_unique(array_slice(array_map('intval', $matches[1] ?? []), 0, 30)));
        if (! $ids) {
            return response()->json(['data' => []]);
        }

        $warehouseIds = \App\Models\Warehouse::where('store_id', $storeId)->where('is_active', true)->pluck('id')->all();
        $products = \App\Models\Product::where('store_id', $storeId)
            ->whereIn('id', $ids)
            ->with([
                'category:id,name',
                'images.asset.renditions',
                'variants' => fn ($q) => $q->where('is_active', true)->orderBy('id'),
                'variants.attributeValues',
            ])
            ->get();

        $allVariantIds = $products->flatMap(fn ($p) => $p->variants->pluck('id'))->all();
        $stockByVariant = [];
        if ($warehouseIds && $allVariantIds) {
            $rows = \Illuminate\Support\Facades\DB::table('stock_balances')
                ->whereIn('warehouse_id', $warehouseIds)
                ->whereIn('variant_id', $allVariantIds)
                ->groupBy('variant_id')
                ->selectRaw('variant_id, COALESCE(SUM(on_hand - reserved), 0) as avail')
                ->get();
            foreach ($rows as $r) {
                $stockByVariant[(int) $r->variant_id] = max(0.0, (float) $r->avail);
            }
        }

        $currency = \App\Models\BusinessProfile::current()->default_currency ?: 'USD';
        $prefix = $currency === 'USD' ? 'US$' : $currency;
        $out = [];

        foreach ($products as $p) {
            $sortedImgs = $p->images->sortBy(fn ($im) => [$im->is_primary ? 0 : 1, $im->sort_order, $im->id]);
            $thumbUrl = null;
            $largeUrl = null;
            foreach ($sortedImgs as $im) {
                $renditions = $im->asset?->renditions?->keyBy('rendition');
                $rCard = $renditions?->get('card') ?: $renditions?->get('thumb') ?: $renditions?->get('detail');
                $rDetail = $renditions?->get('detail') ?: $rCard;
                if ($rCard && $thumbUrl === null) {
                    $thumbUrl = $storage->url($rCard);
                    $largeUrl = $rDetail ? $storage->url($rDetail) : $thumbUrl;
                }
            }

            $totalAvail = 0.0;
            $minPrice = null;
            $variants = [];
            foreach ($p->variants as $v) {
                $avail = $p->track_stock ? ($stockByVariant[$v->id] ?? 0.0) : 999.0;
                $totalAvail += $avail;
                $priceFloat = (float) $v->sale_price;
                if ($minPrice === null || $priceFloat < $minPrice) {
                    $minPrice = $priceFloat;
                }
                $label = $v->attributeValues->map(fn ($av) => trim((string) $av->value))->filter()->implode(' / ');
                $variants[] = [
                    'id' => $v->id,
                    'sku' => $v->sku,
                    'label' => $label ?: 'Única',
                    'price' => $prefix.' '.number_format($priceFloat, 2, '.', ','),
                    'available' => $p->track_stock ? (int) floor($avail) : null,
                    'in_stock' => ! $p->track_stock || $avail >= 1,
                ];
            }

            $code = 'K-'.$p->id;
            $out[$code] = [
                'id' => $p->id,
                'code' => $code,
                'name' => $p->name,
                'category' => $p->category?->name ?: 'General',
                'price' => $prefix.' '.number_format((float) ($minPrice ?? 0), 2, '.', ','),
                'available' => $p->track_stock ? (int) floor($totalAvail) : null,
                'in_stock' => ! $p->track_stock || $totalAvail >= 1,
                'image_url' => $thumbUrl,
                'large_url' => $largeUrl ?: $thumbUrl,
                'variants' => $variants,
            ];
        }

        return response()->json(['data' => $out]);
    }

    public function media(Request $request, StoreContext $context, WhatsAppInboxService $inbox)
    {
        $file = $inbox->fetchMessageMedia($context->store()->id, (int) $request->route('message'));
        $isInline = str_starts_with($file['mime'], 'image/') || $file['mime'] === 'application/pdf' || str_starts_with($file['mime'], 'audio/');

        return response($file['bytes'], 200, [
            'Content-Type' => $file['mime'],
            'Content-Disposition' => ($isInline ? 'inline' : 'attachment').'; filename="'.$file['filename'].'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }
}
