<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Food;

use App\Services\Food\FoodFulfillmentFlow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FoodFulfillmentFlowTest extends TestCase
{
    /** @return array<string, array{string, string, bool}> */
    public static function moves(): array
    {
        return [
            'accept a new order' => ['unprepared', 'accepted', true],
            'start preparing without accepting' => ['unprepared', 'preparing', true],
            'prepare an accepted order' => ['accepted', 'preparing', true],
            'mark prepared food ready' => ['preparing', 'ready_for_pickup', true],
            'collect ready food' => ['ready_for_pickup', 'collected', true],
            'repeat the current step' => ['preparing', 'preparing', true],
            'skip preparation' => ['accepted', 'ready_for_pickup', false],
            'collect unprepared food' => ['unprepared', 'collected', false],
            'move backwards' => ['ready_for_pickup', 'preparing', false],
            'reopen a collected order' => ['collected', 'ready_for_pickup', false],
            'unknown starting step' => ['lost', 'collected', false],
        ];
    }

    #[DataProvider('moves')]
    public function test_kitchen_steps_only_move_forward_one_stage_at_a_time(string $from, string $to, bool $allowed): void
    {
        $this->assertSame($allowed, FoodFulfillmentFlow::canMove($from, $to));
    }

    public function test_order_steps_set_the_matching_preparation_status_on_food_lines(): void
    {
        $this->assertSame('accepted', FoodFulfillmentFlow::preparationStatusFor('accepted'));
        $this->assertSame('preparing', FoodFulfillmentFlow::preparationStatusFor('preparing'));
        $this->assertSame('ready', FoodFulfillmentFlow::preparationStatusFor('ready_for_pickup'));
    }

    public function test_unprepared_and_collected_orders_leave_line_statuses_alone(): void
    {
        $this->assertNull(FoodFulfillmentFlow::preparationStatusFor('unprepared'));
        $this->assertNull(FoodFulfillmentFlow::preparationStatusFor('collected'));
    }
}
