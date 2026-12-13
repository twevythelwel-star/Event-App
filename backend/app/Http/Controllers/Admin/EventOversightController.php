<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\EventLifecycle;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CompleteEventRequest;
use App\Http\Requests\Admin\EventOversightFilterRequest;
use App\Http\Requests\Admin\ModerateEventImageRequest;
use App\Http\Requests\Admin\ModerateEventRequest;
use App\Models\Compliance\CompliancePublicationOverride;
use App\Models\Compliance\ComplianceSafetyReport;
use App\Models\Event;
use App\Models\EventComplianceEvidence;
use App\Models\EventWorkerAssignment;
use App\Models\ImageReport;
use App\Models\Order;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\Compliance\EventPublicationGates;
use App\Services\Events\EventCompletion;
use App\Services\ImageModerationService;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class EventOversightController extends Controller
{
    public const STATUSES = ['draft', 'published', 'unpublished', 'cancelled'];

    /** The management views of the event oversight list; 'all' is the unfiltered list. */
    public const TABS = [
        'all' => 'All events',
        'upcoming' => 'Upcoming',
        'past' => 'Past',
        'cancelled' => 'Cancelled',
        'removed' => 'Removed',
        'reported' => 'Reported',
        'pending_verification' => 'Pending verification',
        'review' => 'Requiring review',
    ];

    /**
     * Moderation actions an administrator may take, the state each needs and what it changes.
     * They mirror the host's own publish/unpublish/ordering switches (EventController).
     */
    public const ACTIONS = [
        'unpublish' => ['from' => ['published'], 'label' => 'Unpublish'],
        'republish' => ['from' => ['unpublished'], 'label' => 'Republish'],
        'close_ordering' => ['from' => ['published', 'unpublished', 'draft'], 'label' => 'Close ordering'],
        'open_ordering' => ['from' => ['published'], 'label' => 'Reopen ordering'],
    ];

    public function index(EventOversightFilterRequest $request): View
    {
        $admin = $request->user();

        $filters = $request->validated();
        $view = $filters['view'] ?? 'all';

        // Removed events are soft-deleted, so only that view looks past the deleted_at scope.
        $query = Admin::applyOrganizerScope(
            Event::allTenants()->when($view === 'removed', fn ($q) => $q->withTrashed()), $admin)
            ->with('organizer:id,name')
            ->withCount([
                'orders as orders_total' => fn ($q) => $q->allTenants(),
                'orders as orders_verified' => fn ($q) => $q->allTenants()->whereIn('status', ['paid', 'partially_paid']),
                'orders as orders_awaiting_review' => fn ($q) => $q->allTenants()->whereIn('status', ['payment_submitted', 'under_verification']),
            ]);

        if ($term = trim((string) ($filters['q'] ?? ''))) {
            $query->where(fn ($q) => $q->where('title', 'like', "%{$term}%")->orWhere('organizer_name', 'like', "%{$term}%"));
        }
        if ($status = $filters['status'] ?? null) {
            $query->where('status', $status);
        }
        if ($ordering = $filters['ordering'] ?? null) {
            $query->where('is_ordering_open', $ordering === 'open');
        }

        $this->applyView($query, $view);

        return view('admin.events.index', [
            'events' => $query->latest()->paginate(20)->withQueryString(),
            'filters' => $filters,
            'view' => $view,
            'tabs' => self::TABS,
            'statuses' => self::STATUSES,
        ]);
    }

    /**
     * The management views: lifecycle slices (upcoming/past/cancelled/removed) and the queues that need
     * an administrator (reported images or safety reports, evidence awaiting verification, and the
     * combined "requiring review" attention list).
     */
    private function applyView(Builder $query, string $view): void
    {
        $today = now()->toDateString();
        $reportedIds = ImageReport::where('status', 'pending_review')->select('event_id');
        $safetyIds = ComplianceSafetyReport::whereIn('status', ['open', 'investigating'])->select('event_id');
        $verificationIds = EventComplianceEvidence::whereIn('status', ['submitted', 'pending_verification'])->select('event_id');

        match ($view) {
            'upcoming' => $query->where('status', '!=', 'cancelled')->where('event_date_iso', '>=', $today)
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now())),
            'past' => $query->where('status', '!=', 'cancelled')->where(fn ($q) => $q
                ->where('event_date_iso', '<', $today)
                ->orWhereNotNull('completed_at')
                ->orWhere('ends_at', '<', now())),
            'cancelled' => $query->where('status', 'cancelled'),
            'removed' => $query->whereNotNull('deleted_at'),
            'reported' => $query->where(fn ($q) => $q->whereIn('id', $reportedIds)->orWhereIn('id', $safetyIds)),
            'pending_verification' => $query->whereIn('id', $verificationIds),
            'review' => $query->where(fn ($q) => $q->whereNotNull('compliance_suspended_at')
                ->orWhereIn('id', $reportedIds)
                ->orWhereIn('id', $safetyIds)
                ->orWhereIn('id', $verificationIds)),
            default => null,
        };
    }

    public function show(Request $request, string $event): View
    {
        $record = $this->findEvent($event, withTrashed: true);
        Gate::authorize(Admin::EVENT_VIEW, $record);

        $orders = Order::allTenants()->where('event_id', $record->id);
        $statusCounts = (clone $orders)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        $canModerate = Gate::allows(Admin::EVENT_MODERATE, $record);

        return view('admin.events.show', [
            'event' => $record->loadMissing('organizer:id,name'),
            'isRemoved' => $record->trashed(),
            'remover' => $record->removed_by ? User::find($record->removed_by) : null,
            'statusCounts' => $statusCounts,
            'ordersTotal' => (clone $orders)->count(),
            'staffCount' => EventWorkerAssignment::where('event_id', $record->id)->where('is_active', true)->count(),
            'canSeePayments' => Gate::allows(Admin::PAYMENTS_VIEW),
            'canModerate' => $canModerate,
            // A removed event takes no moderation actions until it is restored.
            'actions' => $canModerate && ! $record->trashed() ? $this->availableActions($record) : [],
            'canSuspend' => Gate::allows(Admin::COMPLIANCE_SUSPEND_EVENT, $record),
            // The compliance publication gates and any overrides (EventPublicationGates).
            'gates' => app(EventPublicationGates::class)->check($record),
            'overrides' => CompliancePublicationOverride::with(['grantor', 'revoker'])->where('event_id', $record->id)->latest()->get(),
            'canOverride' => Gate::allows(Admin::COMPLIANCE_OVERRIDE),
            // Marking a started event completed (decision 0012) needs event management, not moderation.
            'lifecycle' => EventLifecycle::of($record),
            'canComplete' => Gate::allows('complete', $record) && $record->status === 'published' && $record->completed_at === null
                && EventLifecycle::of($record) !== EventLifecycle::UPCOMING,
        ]);
    }

    public function moderate(ModerateEventRequest $request): RedirectResponse
    {
        $record = $request->record();

        $data = $request->validated();

        $action = $data['action'];
        if (! array_key_exists($action, $this->availableActions($record))) {
            return back()->with('error', self::ACTIONS[$action]['label'].' is not possible for an event that is '.$record->status
                .($record->is_ordering_open ? ' with ordering open.' : ' with ordering closed.'));
        }

        // Republishing goes through the same compliance gates as publishing: no moderation action skips them.
        if ($action === 'republish' && ($blocking = app(EventPublicationGates::class)->blocking($record)) !== []) {
            return back()->with('error', 'Republishing is blocked by the compliance gates: '.implode(' ', array_column($blocking, 'message')));
        }

        $before = "status={$record->status}, ordering=".($record->is_ordering_open ? 'open' : 'closed');
        match ($action) {
            'unpublish' => $record->forceFill(['status' => 'unpublished', 'is_ordering_open' => false]),
            'republish' => $record->forceFill(['status' => 'published']),
            'close_ordering' => $record->forceFill(['is_ordering_open' => false]),
            'open_ordering' => $record->forceFill(['is_ordering_open' => true]),
        };
        $record->save();
        $after = "status={$record->status}, ordering=".($record->is_ordering_open ? 'open' : 'closed');

        AuditLogService::log(
            action: 'event_moderated',
            targetEntity: 'events',
            targetId: (string) $record->id,
            details: "{$record->title}: {$action} ({$before} -> {$after}). Reason: {$data['reason']}",
            actor: $request->user(),
            organizerId: (string) $record->organizer_id,
            eventId: (string) $record->id,
        );

        return back()->with('success', self::ACTIONS[$action]['label'].' done for "'.$record->title.'".');
    }

    /** Marks a started event completed by hand (decision 0012); EventCompletion checks the state and audits it. */
    public function complete(CompleteEventRequest $request, EventCompletion $completion): RedirectResponse
    {
        $record = $request->record();
        try {
            $record = $completion->markCompleted($request->user(), $record, (string) $request->validated('reason'));
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', '"'.$record->title.'" is marked completed. Ordering is closed.');
    }

    /** Hides or restores one image a host uploaded for this event (flyer, gallery photo or menu photo). */
    public function moderateImage(ModerateEventImageRequest $request, ImageModerationService $moderation): RedirectResponse
    {
        $record = $request->record();

        $data = $request->validated();

        try {
            $message = $moderation->decide($request->user(), $record, $data['kind'], $data['target_id'] ?? null, $data['decision'], $data['reason']);
        } catch (\InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->to(route('admin.console.events.show', $record->id).'#images-heading')->with('success', "{$message} on \"{$record->title}\".");
    }

    /** @return array<string, string> */
    private function availableActions(Event $event): array
    {
        $available = [];
        foreach (self::ACTIONS as $key => $action) {
            if (! in_array($event->status, $action['from'], true)) {
                continue;
            }
            if ($key === 'close_ordering' && ! $event->is_ordering_open) {
                continue;
            }
            if ($key === 'open_ordering' && ($event->is_ordering_open || $event->completed_at !== null)) {
                continue;
            }
            $available[$key] = $action['label'];
        }

        return $available;
    }

    /**
     * Removes an event from the platform (soft delete): it leaves every listing and its public page,
     * while orders, tickets and records are kept. Every removal records its category, written explanation,
     * the administrator, the time, the event and its previous status — on the event and in the audit log.
     * Reversible through restore().
     */
    public function remove(Request $request, string $event): RedirectResponse
    {
        $record = $this->findEvent($event);
        Gate::authorize(Admin::EVENT_MODERATE, $record);
        abort_if($record->trashed(), 404);

        $data = $request->validate([
            'category' => ['required', Rule::in(array_keys(Event::REMOVAL_CATEGORIES))],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'other_justification' => ['nullable', 'string', 'min:10', 'max:500', 'required_if:category,other'],
            'confirm' => ['accepted'],
        ], [
            'category.required' => 'Choose a removal category.',
            'other_justification.required_if' => 'Explain the reason in writing when the category is Other.',
        ]);

        $category = Event::REMOVAL_CATEGORIES[$data['category']];
        $previousStatus = $record->status;
        $record->forceFill([
            'removed_at' => now(),
            'removed_by' => $request->user()->id,
            'removal_category' => $data['category'],
            'removal_explanation' => $data['reason'],
            'status_before_removal' => $previousStatus,
        ])->save();
        $record->delete();

        AuditLogService::log(
            action: 'event_removed',
            targetEntity: 'events',
            targetId: (string) $record->id,
            details: "{$record->title} removed from the platform. Category: {$category}. Previous status: {$previousStatus}. New status: removed."
                ." Explanation: {$data['reason']}"
                .(isset($data['other_justification']) ? " Additional justification: {$data['other_justification']}" : ''),
            actor: $request->user(),
            organizerId: (string) $record->organizer_id,
            eventId: (string) $record->id,
        );

        return redirect()->route('admin.console.events.index', ['view' => 'removed'])->with('success', "\"{$record->title}\" was removed ({$category}). Restore it from the Removed view if this was a mistake.");
    }

    /** Restores a removed (soft-deleted) event; it stays unpublished until reviewed. */
    public function restore(Request $request, string $event): RedirectResponse
    {
        $record = $this->findEvent($event, withTrashed: true);
        Gate::authorize(Admin::EVENT_MODERATE, $record);
        abort_unless($record->trashed(), 404);

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'confirm' => ['accepted'],
        ]);
        $record->forceFill([
            'removed_at' => null,
            'removed_by' => null,
            'removal_category' => null,
            'removal_explanation' => null,
            'status_before_removal' => null,
        ])->save();
        $record->restore();

        AuditLogService::log(
            action: 'event_restored',
            targetEntity: 'events',
            targetId: (string) $record->id,
            details: "{$record->title} restored after removal by {$request->user()->name} ({$request->user()->email})."
                ." Previous status: removed. New status: {$record->status}. Reason: {$data['reason']}",
            actor: $request->user(),
            organizerId: (string) $record->organizer_id,
            eventId: (string) $record->id,
        );

        return redirect()->route('admin.console.events.show', $record->id)->with('success', "\"{$record->title}\" was restored. It stays as it was — unpublished events remain unpublished until republished.");
    }

    private function findEvent(string $id, bool $withTrashed = false): Event
    {
        $query = Event::allTenants();
        if ($withTrashed) {
            $query->withTrashed();
        }

        return $query->whereKey($id)->firstOrFail();
    }
}
