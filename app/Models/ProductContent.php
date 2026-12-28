<?php

namespace App\Models;

use App\Models\Store;
use App\Models\Product;
use App\Support\SafeHtml;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class ProductContent extends Model
{
    use HasFactory;
    protected $connection = 'tenant';
    protected $fillable = ['product_id', 'description', 'warranty', 'availability_text', 'template_layout', 'store_id'];

    /** Rich text shown on the storefront: no scripts, whoever saves it (form, API or import). */
    public const RICH_TEXT = ['description', 'warranty'];

    protected static function booted(): void
    {
        static::saving(function (self $content) {
            foreach (self::RICH_TEXT as $field) {
                if ($content->isDirty($field) && is_string($content->{$field})) {
                    $content->{$field} = SafeHtml::clean($content->{$field});
                }
            }
        });
    }

    public function product() {
        return $this->belongsTo(Product::class);
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }
}
