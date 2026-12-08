<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\AccountType;
use App\Enums\EventWorkerRole;
use App\Models\Event;
use App\Models\EventWorkerAssignment;
use App\Models\Order;
use App\Models\User;
use App\Services\EventWorkerService;
use App\Services\OrderPlacementService;
use App\Support\AdminAuthorization;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Support\Facades\Gate;

class OrderPolicy
{
    use HandlesAuthorization;

    /**
     * Determine if the user can view the order.
     */
    public function view(User $user, Order $order, ?EventWorkerAssignment $assignment = null): bool
    {
        // System administrators can view any order
        if ($user->hasRole(AccountType::SYSTEM_ADMIN)) {
            return true;
        }

        // Delegated administrators can view within their scope
        if ($user->hasRole(AccountType::ADMINISTRATOR)) {
            return AdminAuthorization::isActiveAdmin($user)
                && AdminAuthorization::organizerInScope($user, $order->organizer_id)
                && Gate::forUser($user)->allows(AdminAuthorization::ORDER_VIEW, $order);
        }

        // Event hosts can view orders for their own events
        if ($user->hasRole(AccountType::EVENT_HOST) && $this->runsOrdersEvent($user, $order)) {
            return true;
        }

        // Attendees (and dual-role hosts buying tickets) can view their own orders
        if (app(OrderPlacementService::class)->isUserAuthorizedForOrder($order, $user)) {
            return true;
        }

        // Event workers based on role and assignment
        if ($assignment && $assignment->isCurrentlyActive()) {
            $role = $assignment->worker_role;

            // Payment clerks can view relevant orders
            if ($role === EventWorkerRole::PAYMENT_CLERK) {
                return $assignment->event_id === $order->event_id;
            }

            // Event supervisors can view relevant orders
            if ($role === EventWorkerRole::EVENT_SUPERVISOR) {
                return $assignment->event_id === $order->event_id;
            }

            // Custom restricted workers need explicit permission
            if ($role === EventWorkerRole::CUSTOM_RESTRICTED_WORKER) {
                return $assignment->canPerform('view_relevant_orders') && $assignment->event_id === $order->event_id;
            }

            // Ticket checkers and food station workers cannot view full order details
            return false;
        }

        return false;
    }

    /**
     * Determine if the user can record cash payment.
     */
    public function recordCashPayment(User $user, Order $order, ?EventWorkerAssignment $assignment = null): bool
    {
        if ($this->runsOrdersEvent($user, $order)) {
            return true;
        }
        if ($assignment && $assignment->exists && $assignment->isCurrentlyActive()) {
            return $assignment->canPerform('record_cash_received') && $assignment->event_id === $order->event_id;
        }

        return false;
    }

    /**
     * Determine if the user can verify a payment.
     */
    public function verifyPayment(User $user, Order $order, ?EventWorkerAssignment $assignment = null): bool
    {
        if ($this->runsOrdersEvent($user, $order)) {
            return true;
        }
        if ($assignment && $assignment->exists && $assignment->isCurrentlyActive()) {
            return $assignment->canPerform('verify_payments') && $assignment->event_id === $order->event_id;
        }

        return false;
    }

    /**
     * Whether the user runs the order's event: a system administrator, or a manager of the event's organizer
     * (EventWorkerService::actsWithoutAssignment). They act on the event's money without a staff assignment.
     */
    private function runsOrdersEvent(User $user, Order $order): bool
    {
        $event = Event::withoutGlobalScopes()->find($order->event_id);

        return $event !== null && EventWorkerService::actsWithoutAssignment($user, $event);
    }

    /**
     * Determine if the user can issue a refund.
     */
    public function issueRefund(User $user, Order $order, ?EventWorkerAssignment $assignment = null): bool
    {
        // Only event hosts and administrators can issue refunds
        if ($user->hasRole(AccountType::EVENT_HOST)) {
            return $this->runsOrdersEvent($user, $order);
        }

        if ($user->hasRole(AccountType::SYSTEM_ADMIN)) {
            return true;
        }

        if ($user->hasRole(AccountType::ADMINISTRATOR)) {
            // Delegated admins have no refund capability flag; scope or payment-review permission alone
            // must not grant a financial mutation.
            return false;
        }

        // Workers cannot issue refunds (prohibited)
        return false;
    }

    /**
     * Determine if the user can modify order items.
     */
    public function modifyItems(User $user, Order $order, ?EventWorkerAssignment $assignment = null): bool
    {
        if ($user->hasRole(AccountType::SYSTEM_ADMIN)) {
            return true;
        }

        // Event hosts can modify their own event orders
        if ($user->hasRole(AccountType::EVENT_HOST)) {
            return $this->runsOrdersEvent($user, $order);
        }

        // Workers cannot modify order items (prohibited)
        return false;
    }
}
