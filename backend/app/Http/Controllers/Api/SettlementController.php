<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\AccountType;
use App\Http\Controllers\Controller;
use App\Models\OrganizerUser;
use App\Models\Payout;
use App\Models\Settlement;
use App\Services\PayoutService;
use App\Services\SettlementService;
use App\Services\TenantContext;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Host-facing settlement & payout transparency API. Every query is scoped to the
 * organizers the caller actually belongs to; a system administrator may pass
 * ?organizer_id= to inspect one tenant.
 */
class SettlementController extends Controller
{
    public function index(Request $request, SettlementService $settlements, PayoutService $payouts): JsonResponse
    {
        [$organizerIds, $error] = $this->scope($request);
        if ($error !== null) {
            return $error;
        }

        $settlementQuery = Settlement::withoutGlobalScopes()
            ->with(['feeBreakdowns', 'order:id,order_number,event_id', 'event:id,title'])
            ->when($organizerIds !== null, fn ($q) => $q->whereIn('organizer_id', $organizerIds))
            ->latest('created_at')->limit(100);

        $payoutQuery = Payout::withoutGlobalScopes()
            ->withCount('settlements')
            ->when($organizerIds !== null, fn ($q) => $q->whereIn('organizer_id', $organizerIds))
            ->latest('scheduled_for')->limit(50);

        return response()->json([
            'summary' => $payouts->summaryForOrganizers($organizerIds),
            'payout_schedule' => [
                'frequency' => PayoutService::schedule(),
                'method' => PayoutService::method(),
                'payout_delay_days' => SettlementService::payoutDelayDays(),
                'next_run' => PayoutService::nextRunDate()->toDateString(),
            ],
            'settlements' => $settlementQuery->get()->map(fn (Settlement $s) => $this->presentSettlement($s)),
            'payouts' => $payoutQuery->get()->map(fn (Payout $p) => $this->presentPayout($p)),
        ]);
    }

    public function show(Request $request, string $settlementId): JsonResponse
    {
        [$organizerIds, $error] = $this->scope($request);
        if ($error !== null) {
            return $error;
        }

        $settlement = Settlement::withoutGlobalScopes()
            ->with(['feeBreakdowns', 'payment', 'order:id,order_number', 'event:id,title', 'payout'])
            ->findOrFail($settlementId);

        if ($organizerIds !== null && ! in_array((string) $settlement->organizer_id, $organizerIds, true)) {
            return response()->json(['error' => 'Forbidden', 'message' => 'This settlement does not belong to your organization.'], 403);
        }

        return response()->json(['settlement' => $this->presentSettlement($settlement, detail: true)]);
    }

    /**
     * @return array{0: array<int,string>|null, 1: JsonResponse|null} organizer ids (null = all, admin only) or an error response
     */
    private function scope(Request $request): array
    {
        $user = $request->user();
        if (! $user || (! $user->hasRole(AccountType::EVENT_HOST) && ! $user->hasRole(AccountType::SYSTEM_ADMIN))) {
            return [null, response()->json(['error' => 'Forbidden', 'message' => 'Host access required.'], 403)];
        }

        if ($user->hasRole(AccountType::SYSTEM_ADMIN)) {
            $requested = $request->query('organizer_id');

            return [$requested ? [(string) $requested] : null, null];
        }

        $tenantId = TenantContext::id();
        $owned = OrganizerUser::where('user_id', $user->id)->where('is_active', true)->pluck('organizer_id')->all();
        if ($tenantId !== null) {
            abort_unless(in_array($tenantId, array_map('strval', $owned), true), 403, 'You are not authorized for this organizer workspace.');

            return [[$tenantId], null];
        }
        if ($owned === []) {
            return [null, response()->json(['error' => 'Forbidden', 'message' => 'You do not belong to any organizer.'], 403)];
        }

        return [array_map('strval', $owned), null];
    }

    private function presentSettlement(Settlement $s, bool $detail = false): array
    {
        $data = [
            'id' => $s->id,
            'status' => $s->status,
            'currency' => $s->currency,
            'gross_minor' => (int) $s->gross_amount_minor,
            'fees_minor' => (int) $s->fees_minor,
            'net_minor' => (int) $s->net_amount_minor,
            'gross' => Money::formatMinor((int) $s->gross_amount_minor, (string) $s->currency),
            'fees' => Money::formatMinor((int) $s->fees_minor, (string) $s->currency),
            'net' => Money::formatMinor((int) $s->net_amount_minor, (string) $s->currency),
            'eligible_at' => $s->eligible_at?->toIso8601String(),
            'expected_payout_at' => $s->expected_payout_at?->toIso8601String(),
            'completed_at' => $s->completed_at?->toIso8601String(),
            'order_number' => $s->order?->order_number,
            'event_title' => $s->event?->title,
            'payout_id' => $s->payout_id,
            'created_at' => $s->created_at?->toIso8601String(),
        ];

        if ($detail) {
            $data['payment'] = $s->payment ? [
                'provider' => $s->payment->provider,
                'method' => $s->payment->method,
                'provider_reference' => $s->payment->provider_reference,
            ] : null;
            $data['fee_breakdown'] = $s->feeBreakdowns->map(fn ($f) => [
                'category' => $f->category,
                'label' => $f->label,
                'basis_minor' => (int) $f->basis_minor,
                'rate_bp' => $f->rate_bp,
                'amount_minor' => (int) $f->amount_minor,
                'amount' => Money::formatMinor((int) $f->amount_minor, (string) $f->currency),
            ])->values();
            $data['payout'] = $s->payout ? $this->presentPayout($s->payout) : null;
        }

        return $data;
    }

    private function presentPayout(Payout $p): array
    {
        return [
            'id' => $p->id,
            'status' => $p->status,
            'schedule' => $p->schedule,
            'method' => $p->method,
            'currency' => $p->currency,
            'gross_minor' => (int) $p->gross_minor,
            'fees_minor' => (int) $p->fees_minor,
            'net_minor' => (int) $p->net_minor,
            'net' => Money::formatMinor((int) $p->net_minor, (string) $p->currency),
            'scheduled_for' => $p->scheduled_for?->toDateString(),
            'initiated_at' => $p->initiated_at?->toIso8601String(),
            'completed_at' => $p->completed_at?->toIso8601String(),
            'settlement_count' => $p->settlements_count ?? $p->settlements()->count(),
            'failure_reason' => $p->failure_reason,
        ];
    }
}
