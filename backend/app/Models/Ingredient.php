<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Ingredient extends Model
{
    use HasUuids;

    protected $fillable = [
        'organizer_id', 'event_id', 'name', 'unit', 'unit_cost_minor', 'currency',
        'stock_quantity', 'low_stock_threshold', 'is_active',
    ];

    protected $casts = [
        'stock_quantity' => 'decimal:3',
        'low_stock_threshold' => 'decimal:3',
        'is_active' => 'boolean',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function recipes(): HasMany
    {
        return $this->hasMany(MenuItemIngredient::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(IngredientStockMovement::class)->latest('created_at');
    }

    public function isLow(): bool
    {
        return $this->low_stock_threshold !== null
            && (float) $this->stock_quantity <= (float) $this->low_stock_threshold;
    }
}
