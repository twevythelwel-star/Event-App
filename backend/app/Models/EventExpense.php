<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventExpense extends Model
{
    use HasUuids;

    public const CATEGORIES = [
        'venue' => 'Venue',
        'food_supplies' => 'Food & supplies',
        'staff' => 'Staff',
        'marketing' => 'Marketing',
        'vendor' => 'Vendor',
        'insurance' => 'Insurance',
        'other' => 'Other',
    ];

    public const STATUSES = ['planned', 'paid'];

    protected $fillable = [
        'organizer_id', 'event_id', 'category', 'payee', 'description',
        'amount_minor', 'currency', 'expense_on', 'status', 'created_by',
    ];

    protected $casts = [
        'amount_minor' => 'integer',
        'expense_on' => 'date',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function categoryLabel(): string
    {
        return self::CATEGORIES[$this->category] ?? ucfirst(str_replace('_', ' ', $this->category));
    }
}
