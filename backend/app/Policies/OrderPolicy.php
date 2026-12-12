<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Order;
use App\Models\User;
use App\Services\Checkout\OrderAccess;
use App\Services\OrderOperationsService;
use App\Support\AdminAuthorization;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Support\Facades\Gate;

/**
 * Who may act on an order. Every operational ability defers to OrderOperationsService::capabilities(), the rules the
 * operations desk, the cash ledger and the refund services already enforce, so the policy cannot drift from them.
 * See docs/decisions/0010-order-abilities-defer-to-order-operations.md.
 */
class OrderPolicy
{
    use HandlesAuthorization;

    public function __construct(
        private readonly OrderOperationsService $operations,
        private readonly OrderAccess $orderAccess,
    ) {}

    /**
     * The buyer, anyone who works the order at the event (verifies payments, collects food or scans tickets), or a
     * delegated administrator with payments visibility and the organizer in scope (read-only).
     */
    public function view(User $user, Order $order): bool
    {
        if ($this->orderAccess->isOwnedBy($order, $user)) {
            return true;
        }

        $capabilities = $this->operations->capabilities($user, $order);
        if ($capabilities['verify'] || $capabilities['collect'] || $capabilities['scan']) {
            return true;
        }

        return Gate::forUser($user)->allows(AdminAuthorization::ORDER_VIEW, $order);
    }

    public function recordCashPayment(User $user, Order $order): bool
    {
        return $this->operations->capabilities($user, $order)['cash'];
    }

    public function verifyPayment(User $user, Order $order): bool
    {
        return $this->operations->capabilities($user, $order)['verify'];
    }

    /**
     * Owners and platform-admin members of the organizer, and system administrators. A delegated administrator never
     * may: refund authority does not follow from payment visibility.
     */
    public function issueRefund(User $user, Order $order): bool
    {
        return $this->operations->capabilities($user, $order)['refund'];
    }
}
