<?php

namespace App\Domain\Catalog;

use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Builder;

final class ProductSearch
{
    public static function shortCodeId(string $term): ?int
    {
        return preg_match('/^(?:K[-\s]?|#)?([0-9]{1,18})$/i', $term, $matches) ? (int) $matches[1] : null;
    }

    public static function apply(Builder $query, ?string $term, bool $sales = false): void
    {
        $term = trim($term ?? '');
        if ($term === '') {
            return;
        }

        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
        $id = self::shortCodeId($term);
        $inventory = $query->getModel() instanceof ProductVariant;
        $column = $inventory ? 'product_variants.product_id' : 'products.id';
        if ($id) {
            // Keep the short code visible even when many SKUs contain the same digits.
            $query->orderByRaw("CASE WHEN $column = ? THEN 0 ELSE 1 END", [$id]);
        }

        $query->where(function ($q) use ($pattern, $id, $column, $inventory, $sales) {
            if ($id) {
                $q->where($column, $id);
            }
            $codes = fn ($v) => $v->whereRaw("product_variants.sku LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("product_variants.barcode LIKE ? ESCAPE '!'", [$pattern]);
            $name = fn ($p) => $p->whereRaw("name LIKE ? ESCAPE '!'", [$pattern]);
            if ($inventory) {
                $q->orWhere($codes)
                    ->orWhereHas('product', fn ($p) => $name($p->withTrashed()))
                    ->orWhereHas('attributeValues', fn ($v) => $v->whereRaw("value LIKE ? ESCAPE '!'", [$pattern])
                        ->orWhereHas('attribute', $name));

                return;
            }

            $q->orWhere($name)->orWhereHas('variants', function ($v) use ($sales, $codes) {
                if ($sales) {
                    $v->where('is_active', true);
                }
                $v->where($codes);
            });
            if ($sales) {
                $q->orWhereHas('category', $name)->orWhereHas('brand', $name);
            }
        });
    }
}
