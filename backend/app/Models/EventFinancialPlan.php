<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventFinancialPlan extends Model
{
    use HasUuids;

    protected $fillable = [
        'event_id', 'currency',
        'venue_cost_minor', 'food_cost_minor', 'staff_cost_minor',
        'marketing_cost_minor', 'other_cost_minor',
        'expected_tickets', 'expected_ticket_revenue_minor',
        'expected_food_revenue_minor', 'notes',
    ];

    protected $casts = [
        'venue_cost_minor' => 'integer',
        'food_cost_minor' => 'integer',
        'staff_cost_minor' => 'integer',
        'marketing_cost_minor' => 'integer',
        'other_cost_minor' => 'integer',
        'expected_tickets' => 'integer',
        'expected_ticket_revenue_minor' => 'integer',
        'expected_food_revenue_minor' => 'integer',
    ];

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    public function totalCostMinor(): int
    {
        return $this->venue_cost_minor + $this->food_cost_minor + $this->staff_cost_minor
            + $this->marketing_cost_minor + $this->other_cost_minor;
    }

    public function expectedRevenueMinor(): int
    {
        return $this->expected_ticket_revenue_minor + $this->expected_food_revenue_minor;
    }

    public function expectedProfitMinor(): int
    {
        return $this->expectedRevenueMinor() - $this->totalCostMinor();
    }

    /** Average expected revenue per ticket, or null when the estimate lacks data. */
    public function averageTicketPriceMinor(): ?int
    {
        return $this->expected_tickets ? intdiv($this->expected_ticket_revenue_minor, $this->expected_tickets) : null;
    }

    /** Tickets needed to cover total costs at the expected average price. */
    public function breakEvenTickets(): ?int
    {
        $price = $this->averageTicketPriceMinor();

        return $price ? (int) ceil($this->totalCostMinor() / $price) : null;
    }
}
