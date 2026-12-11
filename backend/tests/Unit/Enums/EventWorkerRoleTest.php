<?php

declare(strict_types=1);

namespace Tests\Unit\Enums;

use App\Enums\EventWorkerRole;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The permission decision for event staff: prohibitions always win, custom-restricted workers get only what they
 * were granted, and other roles get their defaults plus any extra grant.
 */
class EventWorkerRoleTest extends TestCase
{
    public function test_role_default_permissions_are_granted(): void
    {
        $this->assertTrue(EventWorkerRole::TICKET_CHECKER->canPerform('scan_qr_tickets'));
        $this->assertTrue(EventWorkerRole::PAYMENT_CLERK->canPerform('record_cash_received'));
        $this->assertTrue(EventWorkerRole::FOOD_STATION_WORKER->canPerform('mark_quantities_collected'));
    }

    public function test_action_outside_the_role_is_refused(): void
    {
        $this->assertFalse(EventWorkerRole::FOOD_STATION_WORKER->canPerform('scan_qr_tickets'));
    }

    public function test_extra_grant_adds_an_action_the_role_lacks(): void
    {
        $this->assertTrue(EventWorkerRole::PAYMENT_CLERK->canPerform('scan_qr_tickets', ['scan_qr_tickets']));
    }

    /** @return array<string, array{EventWorkerRole, string}> */
    public static function prohibitedGrants(): array
    {
        return [
            'checker handling cash' => [EventWorkerRole::TICKET_CHECKER, 'record_cash_received'],
            'checker issuing refunds' => [EventWorkerRole::TICKET_CHECKER, 'issue_refunds'],
            'food worker seeing payment details' => [EventWorkerRole::FOOD_STATION_WORKER, 'view_payment_pii'],
            'clerk changing prices' => [EventWorkerRole::PAYMENT_CLERK, 'change_ticket_prices'],
            'supervisor changing ownership' => [EventWorkerRole::EVENT_SUPERVISOR, 'change_event_ownership'],
            'custom worker reaching other hosts' => [EventWorkerRole::CUSTOM_RESTRICTED_WORKER, 'access_other_hosts_events'],
        ];
    }

    #[DataProvider('prohibitedGrants')]
    public function test_prohibited_action_is_refused_even_when_explicitly_granted(EventWorkerRole $role, string $action): void
    {
        $this->assertFalse($role->canPerform($action, [$action]));
    }

    public function test_custom_restricted_worker_has_no_permissions_until_granted(): void
    {
        $this->assertFalse(EventWorkerRole::CUSTOM_RESTRICTED_WORKER->canPerform('scan_qr_tickets'));
        $this->assertFalse(EventWorkerRole::CUSTOM_RESTRICTED_WORKER->canPerform('scan_qr_tickets', []));
        $this->assertTrue(EventWorkerRole::CUSTOM_RESTRICTED_WORKER->canPerform('scan_qr_tickets', ['scan_qr_tickets']));
    }

    public function test_ticket_checker_sees_no_payment_or_contact_details(): void
    {
        $order = [
            'order_number' => 'EB-1001', 'payment_method' => 'zelle', 'payment_reference' => 'ZL-123',
            'total_cents' => 5000, 'amount_paid_cents' => 5000, 'customer_email' => 'guest@example.test', 'customer_phone' => '555-0100',
        ];

        $sanitized = EventWorkerRole::TICKET_CHECKER->sanitizeOrderForWorker($order);

        $this->assertSame(['order_number' => 'EB-1001', 'ticket_validation_only' => true], $sanitized);
    }

    public function test_food_worker_sees_only_their_station_items_without_prices(): void
    {
        $order = [
            'order_number' => 'EB-1002', 'total_cents' => 3000, 'customer_email' => 'guest@example.test',
            'items' => [
                ['name' => 'Jerk chicken', 'station' => 'grill', 'quantity' => 2, 'unit_price_cents' => 1200],
                ['name' => 'Sorrel', 'station' => 'drinks', 'quantity' => 1, 'unit_price_cents' => 600],
            ],
        ];

        $sanitized = EventWorkerRole::FOOD_STATION_WORKER->sanitizeOrderForWorker($order, 'grill');

        $this->assertSame([
            'order_number' => 'EB-1002',
            'items' => [['name' => 'Jerk chicken', 'station' => 'grill', 'quantity' => 2]],
        ], $sanitized);
    }
}
