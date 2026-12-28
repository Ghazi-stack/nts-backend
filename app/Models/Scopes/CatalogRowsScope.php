<?php

namespace App\Models\Scopes;

use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Keeps the products rows of variants and configured items out of every list,
 * search, count, export and sitemap. A query for given ids (find, whereIn id,
 * a cart line's or order item's product) still finds them. Product::
 * withVariants() lists variants too.
 */
class CatalogRowsScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        foreach ($builder->getQuery()->wheres as $where) {
            if (($where['boolean'] ?? 'and') !== 'and') {
                continue;
            }
            $columns = match ($where['type'] ?? '') {
                'In', 'InRaw' => [$where['column'] ?? null],
                'Basic' => ($where['operator'] ?? '') === '=' ? [$where['column'] ?? null] : [],
                // whereHas('product'): the row its owner points to.
                'Column' => ($where['operator'] ?? '') === '=' ? [$where['first'] ?? null, $where['second'] ?? null] : [],
                default => [],
            };
            if (array_intersect(array_filter($columns, 'is_string'), ['id', 'products.id']) !== []) {
                return;
            }
        }

        // Before the migration there are no such rows.
        if (!\App\Support\CatalogFeatures::ready()) {
            return;
        }
        $column = $model->qualifyColumn('item_type');
        $builder->where(fn ($query) => $query->whereNull($column)->orWhereNotIn($column, Product::SELLABLE_TYPES));
    }
}
