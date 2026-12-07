<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IngredientStockMovement extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    public const REASONS = ['purchase' => 'Purchase / restock', 'order_sale' => 'Order sale', 'refund_return' => 'Refund / cancel return', 'waste' => 'Waste', 'adjustment' => 'Manual adjustment'];

    protected $fillable = ['ingredient_id', 'delta', 'reason', 'order_id', 'note', 'created_by'];

    protected $casts = ['created_at' => 'datetime'];

    /**
     * @return BelongsTo<Ingredient, $this>
     */
    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Ingredient::class);
    }

    public function reasonLabel(): string
    {
        return self::REASONS[$this->reason] ?? ucfirst(str_replace('_', ' ', (string) $this->reason));
    }
}
