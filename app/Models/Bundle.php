<?php

namespace App\Models;

use App\Models\Concerns\HasErpImage;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['erp_name', 'item_code', 'title', 'description', 'price', 'image_path', 'is_active', 'show_in_app'])]
class Bundle extends Model
{
    use HasErpImage;

    public $timestamps = false;

    protected $appends = ['image_url'];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'is_active' => 'boolean',
            'show_in_app' => 'boolean',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * الباقة اللي صنفها خلص (أي مكوّن من مكوّناتها خلص) ما تظهرش — نفس Product::inStock.
     */
    #[Scope]
    protected function inStock(Builder $query): void
    {
        if (config('erpnext.stock_check')) {
            $query->whereNotIn('item_code', Product::whereNotNull('item_code')->where('available_qty', '<=', 0)->select('item_code'));
        }
    }

    public function items(): HasMany
    {
        return $this->hasMany(BundleItem::class);
    }
}
