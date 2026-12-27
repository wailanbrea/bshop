<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Business\IdempotentAction;
use App\Domain\Business\StoreAuthorizationService;
use App\Domain\Business\StoreContext;
use App\Domain\Catalog\ClothingVariants;
use App\Domain\Catalog\ProductSearch;
use App\Domain\Catalog\ProductService;
use App\Domain\Inventory\InventoryService;
use App\Http\Controllers\Controller;
use App\Http\Requests\ProductRequest;
use App\Http\Requests\VariantRequest;
use App\Http\Resources\CatalogProductResource;
use App\Http\Resources\CatalogVariantResource;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Rules\DecimalAmount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CatalogController extends Controller
{
    private function products()
    {
        return Product::with(['category', 'brand', 'images.asset.renditions', 'images.variant.attributeValues.attribute', 'variants' => fn ($q) => $q->where('is_active', true)->orderBy('id')->with('attributeValues.attribute')])->withCount('variants')->withCount(['variants as active_variants_count' => fn ($q) => $q->where('is_active', true)])
            ->withMin(['variants as min_sale_price' => fn ($q) => $q->where('is_active', true)], 'sale_price')
            ->withMax(['variants as max_sale_price' => fn ($q) => $q->where('is_active', true)], 'sale_price')
            ->addSelect(['primary_sku' => ProductVariant::select('sku')->whereColumn('product_id', 'products.id')->where('is_active', true)->orderBy('id')->limit(1)]);
    }

    private function authorizeRead(Product $product, Request $request, StoreAuthorizationService $stores): void
    {
        $accessibleIds = $stores->accessibleIds($request->user());
        abort_unless($product->store_id !== null && in_array((int) $product->store_id, $accessibleIds, true), 404);
        abort_if($product->status !== 'active' && ! $request->user()->permits('catalog.manage'), 404);
    }

    private function authorizeStoreProduct(Product $product, Request $request, StoreAuthorizationService $stores): void
    {
        $accessibleIds = $stores->accessibleIds($request->user());
        abort_unless($product->store_id !== null && in_array((int) $product->store_id, $accessibleIds, true), 404);
    }

    private function attachAvailableStock(iterable $products, ?int $storeId = null): array
    {
        $variantIds = [];
        foreach ($products as $product) {
            if ($product->relationLoaded('variants')) {
                foreach ($product->variants as $v) {
                    $variantIds[$v->id] = true;
                }
            }
            if ($product->relationLoaded('images')) {
                foreach ($product->images as $img) {
                    if ($img->variant_id) {
                        $variantIds[$img->variant_id] = true;
                    }
                }
            }
        }
        $byVariant = [];
        if (! empty($variantIds)) {
            $rows = DB::table('stock_balances as sb')
                ->join('warehouses as w', 'w.id', '=', 'sb.warehouse_id')
                ->where('w.is_active', true)
                ->when($storeId, fn ($q) => $q->where('w.store_id', $storeId))
                ->whereIn('sb.variant_id', array_keys($variantIds))
                ->select('sb.variant_id', 'sb.on_hand', 'sb.reserved')
                ->get();
            foreach ($rows as $row) {
                $vid = (int) $row->variant_id;
                $avail = bcsub(bcadd((string) $row->on_hand, '0', 4), bcadd((string) $row->reserved, '0', 4), 4);
                if (bccomp($avail, '0', 4) < 0) {
                    $avail = '0.0000';
                }
                $byVariant[$vid] = bcadd($byVariant[$vid] ?? '0.0000', $avail, 4);
            }
        }
        foreach ($products as $product) {
            if (! $product->track_stock) {
                $product->setAttribute('available_stock', null);
            } else {
                $sum = '0.0000';
                if ($product->relationLoaded('variants')) {
                    foreach ($product->variants as $v) {
                        $vAvail = $byVariant[$v->id] ?? '0.0000';
                        $v->setAttribute('available_stock', $vAvail);
                        $sum = bcadd($sum, $vAvail, 4);
                    }
                }
                $product->setAttribute('available_stock', $sum);
            }
            if ($product->relationLoaded('images')) {
                foreach ($product->images as $img) {
                    if ($img->relationLoaded('variant') && $img->variant) {
                        $img->variant->setAttribute('available_stock', $product->track_stock ? ($byVariant[$img->variant->id] ?? '0.0000') : null);
                    }
                }
            }
        }

        return $byVariant;
    }

    public function index(Request $request, StoreAuthorizationService $stores)
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:120'], 'category_id' => ['nullable', 'integer', 'exists:categories,id'], 'brand_id' => ['nullable', 'integer', 'exists:brands,id'], 'status' => ['nullable', Rule::in(['active', 'archived', 'all'])], 'product_type' => ['nullable', Rule::in(['physical', 'service'])], 'store_id' => ['nullable', 'integer', 'min:1'], 'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'between:1,60']]);
        $status = $data['status'] ?? 'active';
        abort_if($status !== 'active' && ! $request->user()->permits('catalog.manage'), 403);
        $accessibleIds = $stores->accessibleIds($request->user());
        $requestedStoreId = isset($data['store_id']) ? (int) $data['store_id'] : null;
        if ($requestedStoreId !== null) {
            abort_unless(in_array($requestedStoreId, $accessibleIds, true), 404);
        }
        $query = $this->products()->when($status !== 'all', fn ($q) => $q->where('status', $status));
        if ($requestedStoreId !== null) {
            $query->where('store_id', $requestedStoreId);
        } elseif (! empty($accessibleIds)) {
            $query->whereIn('store_id', $accessibleIds);
        } else {
            $query->whereRaw('1 = 0');
        }
        foreach (['category_id', 'brand_id', 'product_type'] as $field) {
            if (! empty($data[$field])) {
                $query->where($field, $data[$field]);
            }
        }
        ProductSearch::apply($query, $data['q'] ?? null);

        $paginated = $query->orderByDesc('id')->paginate($data['per_page'] ?? 24)->withQueryString();
        $stockStoreId = $requestedStoreId ?? (count($accessibleIds) === 1 ? $accessibleIds[0] : null);
        $this->attachAvailableStock($paginated->getCollection(), $stockStoreId);

        return CatalogProductResource::collection($paginated);
    }

    public function show(Request $request, StoreAuthorizationService $stores)
    {
        $data = $request->validate(['page' => ['nullable', 'integer', 'min:1'], 'store_id' => ['nullable', 'integer', 'min:1']]);
        $product = $this->products()->findOrFail($request->route('product'));
        $this->authorizeRead($product, $request, $stores);
        $storeId = isset($data['store_id']) ? (int) $data['store_id'] : $product->store_id;
        $byVariant = $this->attachAvailableStock([$product], $storeId);
        $variants = $product->variants()->with('attributeValues.attribute')->when(! $request->user()->permits('catalog.manage'), fn ($q) => $q->where('is_active', true))->orderBy('id')->paginate(24);
        foreach ($variants->items() as $v) {
            $v->setAttribute('available_stock', $product->track_stock ? ($byVariant[$v->id] ?? '0.0000') : null);
        }

        return response()->json(['data' => ['product' => (new CatalogProductResource($product))->resolve($request), 'variants' => ['data' => CatalogVariantResource::collection($variants->items())->resolve($request), 'current_page' => $variants->currentPage(), 'last_page' => $variants->lastPage(), 'total' => $variants->total()]]]);
    }

    public function create(Request $request, ProductService $service, IdempotentAction $once, InventoryService $inventory, StoreAuthorizationService $stores, ClothingVariants $clothing)
    {
        $key = $request->validate(['request_key' => ['sometimes', 'required', 'uuid']])['request_key'] ?? null;
        $requestedStoreId = $request->validate(['store_id' => ['sometimes', 'nullable', 'integer', 'min:1']])['store_id'] ?? null;
        $categoryName = $request->validate(['category_name' => ['sometimes', 'nullable', 'string', 'max:120']])['category_name'] ?? null;
        $clothingRows = $request->validate(['clothing_variants' => ['sometimes', 'required', 'array', 'list', 'min:1', 'max:100'], 'clothing_variants.*.color' => ['nullable', 'string', 'max:120'], 'clothing_variants.*.size' => ['nullable', 'string', 'max:120'], 'clothing_variants.*.sku' => ['required', 'string', 'max:90'], 'clothing_variants.*.sale_price' => ['required', new DecimalAmount], 'clothing_variants.*.barcode' => ['nullable', 'string', 'max:100'], 'clothing_variants.*.description' => ['nullable', 'string', 'max:2000'], 'clothing_variants.*.cost_price' => $request->user()->permits('catalog.costs') ? ['nullable', new DecimalAmount] : ['missing'], 'clothing_variants.*.is_active' => ['sometimes', 'boolean']])['clothing_variants'] ?? null;
        if ($clothingRows !== null && ($key === null || $request->has('variants'))) {
            throw ValidationException::withMessages(['clothing_variants' => 'La ropa requiere una clave de recuperación y no puede mezclar variantes manuales.']);
        }
        $stock = $request->validate(['initial_stock' => ['sometimes', 'required', 'array'], 'initial_stock.store_id' => ['required_with:initial_stock', 'integer', 'min:1'], 'initial_stock.warehouse_id' => ['required_with:initial_stock', 'integer', 'min:1'], 'initial_stock.items' => ['required_with:initial_stock', 'array', 'min:1', 'max:100'], 'initial_stock.items.*.sku' => ['required', 'string', 'max:90'], 'initial_stock.items.*.quantity' => ['required', new DecimalAmount], 'initial_stock.items.*.request_key' => ['required', 'uuid', 'distinct']])['initial_stock'] ?? null;
        if ($stock !== null && $key === null) {
            throw ValidationException::withMessages(['request_key' => 'La existencia inicial requiere una clave de recuperación.']);
        }
        $accessibleIds = $stores->accessibleIds($request->user());
        $targetStoreId = $requestedStoreId !== null
            ? (int) $requestedStoreId
            : ($stock !== null ? (int) $stock['store_id'] : ($accessibleIds[0] ?? null));
        abort_unless($targetStoreId !== null && in_array($targetStoreId, $accessibleIds, true), 404);
        if ($stock !== null && (int) $stock['store_id'] !== $targetStoreId) {
            throw ValidationException::withMessages(['initial_stock' => 'La existencia inicial debe corresponder a la tienda seleccionada.']);
        }
        $create = function () use ($request, $service, $inventory, $stores, $stock, $clothing, $clothingRows, $categoryName, $targetStoreId) {
            // Validate inside the idempotent transaction so a completed replay is not rejected by SKU uniqueness.
            $form = ProductRequest::createFrom($request);
            $form->setContainer(app())->setRedirector(app('redirect'));
            if (empty($request->input('category_id')) && is_string($categoryName) && trim($categoryName) !== '') {
                $cleanCat = trim($categoryName);
                $existingCat = Category::orderBy('id')->lockForUpdate()->get()->first(fn ($c) => mb_strtolower(trim($c->name)) === mb_strtolower($cleanCat));
                if (! $existingCat) {
                    $baseSlug = Str::slug($cleanCat) ?: 'categoria';
                    $slug = $baseSlug;
                    $suffix = 1;
                    while (Category::where('slug', $slug)->exists()) {
                        $slug = $baseSlug.'-'.(++$suffix);
                    }
                    $existingCat = Category::create(['name' => $cleanCat, 'slug' => $slug, 'is_active' => true]);
                } elseif (! $existingCat->is_active) {
                    $existingCat->update(['is_active' => true]);
                }
                $form->merge(['category_id' => $existingCat->id]);
            }
            if ($clothingRows !== null) {
                $form->merge(['variants' => $clothing->resolve($clothingRows, $request->user())]);
            }
            $form->validateResolved();

            $payload = $form->validated();
            $payload['store_id'] = $targetStoreId;
            $product = $service->create($payload, $request->user());
            if ($stock !== null) {
                $context = new StoreContext;
                $context->useStore($stores->authorize($request->user(), (int) $stock['store_id']));
                $variants = $product->variants()->get()->keyBy('sku');
                $seen = [];
                foreach ($stock['items'] as $item) {
                    $sku = mb_strtoupper(trim($item['sku']));
                    if (isset($seen[$sku]) || ! $variants->has($sku) || bccomp($item['quantity'], '0', 4) <= 0) {
                        throw ValidationException::withMessages(['initial_stock' => 'Cada existencia debe corresponder a una variante nueva, única y con cantidad positiva.']);
                    }
                    $seen[$sku] = true;
                    $inventory->move($context, ['warehouse_id' => (int) $stock['warehouse_id'], 'variant_id' => $variants[$sku]->id, 'operation' => 'receipt', 'quantity' => $item['quantity'], 'version' => 0, 'note' => 'Existencia inicial del producto', 'request_key' => $item['request_key']], $request->user());
                }
            }

            return $product;
        };
        if ($key === null) {
            $product = $create();

            return response()->json(['data' => (new CatalogProductResource($this->products()->findOrFail($product->id)))->resolve($request)], 201);
        }
        $result = $once->run('catalog.product.create', $key, [$request->user()->id], $request->except('request_key'),
            function () use ($request, $stock) {
                $actor = User::whereKey($request->user()->id)->sharedLock()->firstOrFail();
                abort_unless($actor->permits('catalog.manage') && ($stock === null || $actor->permits('inventory.manage')), 403);
                if ($stock !== null) {
                    abort_unless(DB::table('store_user')->where('user_id', $actor->id)->where('store_id', $stock['store_id'])->sharedLock()->first(), 404);
                }
            },
            fn () => ['product_id' => $create()->id]);

        return response()->json(['data' => (new CatalogProductResource($this->products()->findOrFail($result['product_id'])))->resolve($request), 'meta' => ['replay' => $result['replay']]], $result['replay'] ? 200 : 201);
    }

    public function update(ProductRequest $request, ProductService $service, StoreAuthorizationService $stores)
    {
        $existing = Product::findOrFail((int) $request->route('product'));
        $this->authorizeStoreProduct($existing, $request, $stores);
        $product = $service->update((int) $request->route('product'), $request->validated(), $request->user());

        return response()->json(['data' => (new CatalogProductResource($this->products()->findOrFail($product->id)))->resolve($request)]);
    }

    public function destroy(Request $request, StoreAuthorizationService $stores)
    {
        $data = $request->validate(['confirm_with_sales' => ['sometimes', 'boolean']]);
        $product = Product::findOrFail((int) $request->route('product'));
        $this->authorizeStoreProduct($product, $request, $stores);
        $variantIds = $product->variants()->pluck('id');
        $orderItemsCount = $variantIds->isEmpty() ? 0 : DB::table('order_items')->whereIn('variant_id', $variantIds)->count();
        $invoiceItemsCount = $variantIds->isEmpty() ? 0 : DB::table('invoice_items')->whereIn('variant_id', $variantIds)->count();
        $salesRecordsCount = $orderItemsCount + $invoiceItemsCount;

        if ($salesRecordsCount > 0 && empty($data['confirm_with_sales'])) {
            return response()->json([
                'message' => "Este producto tiene {$salesRecordsCount} ".($salesRecordsCount === 1 ? 'registro' : 'registros').' de venta o pedidos asociados. Confirma nuevamente si deseas eliminarlo del catálogo.',
                'data' => [
                    'requires_double_confirmation' => true,
                    'sales_records_count' => $salesRecordsCount,
                    'order_items_count' => $orderItemsCount,
                    'invoice_items_count' => $invoiceItemsCount,
                ],
            ], 409);
        }

        DB::transaction(function () use ($product) {
            $product->variants()->update(['is_active' => false]);
            $product->status = 'archived';
            $product->save();
            $product->delete();
        });

        return response()->json([
            'data' => [
                'id' => $product->id,
                'deleted' => true,
                'sales_records_count' => $salesRecordsCount,
            ],
        ]);
    }

    public function addVariant(VariantRequest $request, ProductService $service, StoreAuthorizationService $stores)
    {
        $existing = Product::findOrFail((int) $request->route('product'));
        $this->authorizeStoreProduct($existing, $request, $stores);
        $result = $service->addVariant((int) $request->route('product'), $request->validated(), $request->user());

        return response()->json(['data' => (new CatalogVariantResource($result['variant']))->resolve($request), 'meta' => ['product_version' => $result['product_version']]], 201);
    }

    public function updateVariant(VariantRequest $request, ProductService $service, StoreAuthorizationService $stores)
    {
        $existing = Product::findOrFail((int) $request->route('product'));
        $this->authorizeStoreProduct($existing, $request, $stores);
        $result = $service->updateVariant((int) $request->route('product'), (int) $request->route('variant'), $request->validated(), $request->user());

        return response()->json(['data' => (new CatalogVariantResource($result['variant']))->resolve($request), 'meta' => ['product_version' => $result['product_version']]]);
    }

    public function bulkUpdatePrices(Request $request, StoreAuthorizationService $stores)
    {
        $data = $request->validate([
            'scope' => ['required', Rule::in(['selected', 'category'])],
            'product_ids' => ['required_if:scope,selected', 'nullable', 'array', 'min:1', 'max:500'],
            'product_ids.*' => ['integer', 'min:1'],
            'category_id' => ['required_if:scope,category', 'nullable', 'integer', 'exists:categories,id'],
            'store_id' => ['nullable', 'integer', 'min:1'],
            'mode' => ['required', Rule::in(['fixed', 'delta_amount', 'delta_percent'])],
            'value' => ['required', 'numeric', 'between:-999999,999999'],
            'dry_run' => ['nullable', 'boolean'],
        ]);

        $accessibleIds = $stores->accessibleIds($request->user());
        $requestedStoreId = isset($data['store_id']) ? (int) $data['store_id'] : null;
        if ($requestedStoreId !== null) {
            abort_unless(in_array($requestedStoreId, $accessibleIds, true), 404);
        }

        $query = Product::query()
            ->where('status', 'active')
            ->with(['variants' => fn ($q) => $q->where('is_active', true)->orderBy('id')]);

        if ($requestedStoreId !== null) {
            $query->where('store_id', $requestedStoreId);
        } elseif (! empty($accessibleIds)) {
            $query->whereIn('store_id', $accessibleIds);
        } else {
            $query->whereRaw('1 = 0');
        }

        if ($data['scope'] === 'selected') {
            $query->whereIn('id', array_values(array_unique(array_map('intval', $data['product_ids'] ?? []))));
        } else {
            $query->where('category_id', (int) $data['category_id']);
        }

        $products = $query->orderByDesc('id')->get();
        $mode = (string) $data['mode'];
        $val = (float) $data['value'];
        $dryRun = (bool) ($data['dry_run'] ?? false);

        $preview = [];
        $updates = [];
        $affectedProducts = 0;

        foreach ($products as $product) {
            if ($product->variants->isEmpty()) {
                continue;
            }
            $affectedProducts++;
            foreach ($product->variants as $variant) {
                $old = round((float) $variant->sale_price, 2);
                $new = match ($mode) {
                    'fixed' => max(0.01, round($val, 2)),
                    'delta_amount' => max(0.01, round($old + $val, 2)),
                    'delta_percent' => max(0.01, round($old * (1 + $val / 100), 2)),
                };

                if (count($preview) < 60) {
                    $preview[] = [
                        'product_id' => $product->id,
                        'code' => 'K-'.$product->id,
                        'product_name' => $product->name,
                        'sku' => $variant->sku,
                        'old_price' => number_format($old, 2, '.', ''),
                        'new_price' => number_format($new, 2, '.', ''),
                    ];
                }

                if (abs($new - $old) >= 0.005) {
                    $updates[] = ['variant' => $variant, 'new_price' => number_format($new, 2, '.', '')];
                }
            }
        }

        if ($dryRun) {
            return response()->json([
                'data' => [
                    'dry_run' => true,
                    'products_count' => $affectedProducts,
                    'variants_count' => count($updates),
                    'total_variants' => $products->sum(fn ($p) => $p->variants->count()),
                    'preview' => $preview,
                ],
            ]);
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($updates): void {
            foreach ($updates as $row) {
                $variant = $row['variant'];
                $variant->sale_price = $row['new_price'];
                $variant->save();
            }
        });

        return response()->json([
            'data' => [
                'dry_run' => false,
                'products_updated' => $affectedProducts,
                'variants_updated' => count($updates),
                'preview' => $preview,
            ],
        ]);
    }
}
