<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * An option (makes variants) or a modifier (does not) of a product. Without a
 * product it is a shared one; a product's row with shared_option_id takes its
 * name, type and values from there.
 */
class ProductOption extends Model
{
    public const OPTION = 'option';
    public const MODIFIER = 'modifier';

    /** Types whose value is picked from a list. */
    public const CHOICE_TYPES = ['swatch', 'radioButtons', 'rectangleList', 'dropdown'];
    public const PICK_LIST = 'productPickList';
    public const MODIFIER_TYPES = [
        ...self::CHOICE_TYPES, 'checkbox', 'textField', 'multiLineTextField', 'numbersOnlyTextField', 'dateField', 'fileUpload', self::PICK_LIST,
    ];

    protected $connection = 'tenant';

    protected $fillable = ['store_id', 'product_id', 'shared_option_id', 'kind', 'name', 'display_name', 'type', 'is_required', 'sort_order', 'settings'];

    protected $casts = ['is_required' => 'boolean', 'sort_order' => 'integer', 'settings' => 'array', 'product_id' => 'integer', 'shared_option_id' => 'integer'];

    public function values()
    {
        return $this->hasMany(ProductOptionValue::class, 'option_id')->orderBy('sort_order')->orderBy('id');
    }

    public function sharedOption()
    {
        return $this->belongsTo(self::class, 'shared_option_id');
    }

    /** The row that holds the name, type and values: the shared one when used. */
    public function definition(): self
    {
        return $this->shared_option_id ? ($this->sharedOption ?? $this) : $this;
    }

    /** @return Collection<int, ProductOptionValue> */
    public function availableValues(): Collection
    {
        return $this->definition()->values;
    }

    public function hasValues(): bool
    {
        return in_array($this->definition()->type, [...self::CHOICE_TYPES, 'checkbox', self::PICK_LIST], true);
    }
}
