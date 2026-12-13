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
use App\Models\Event;
use App\Models\EventWorkerAssignment;
use App\Models\Order;
use App\Services\AuditLogService;
use App\Services\Compliance\EventPublicationGates;
use App\Services\Events\EventCompletion;
use App\Services\ImageModerationService;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class EventOversightController extends Controller
{
    public const STATUSES = ['draft', 'published', 'unpublished', 'cancelled'];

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

        $query = Admin::applyOrganizerScope(Event::allTenants(), $admin)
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

        return view('admin.events.index', [
            'events' => $query->latest()->paginate(20)->withQueryString(),
            'filters' => $filters,
            'statuses' => self::STATUSES,
        ]);
    }

    public function show(Request $request, string $event): View
    {
        $record = $this->findEvent($event);
        Gate::authorize(Admin::EVENT_VIEW, $record);

        $orders = Order::allTenants()->where('event_id', $record->id);
        $statusCounts = (clone $orders)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        $canModerate = Gate::allows(Admin::EVENT_MODERATE, $record);

        return view('admin.events.show', [
            'event' => $record->loadMissing('organizer:id,name'),
            'statusCounts' => $statusCounts,
            'ordersTotal' => (clone $orders)->count(),
            'staffCount' => EventWorkerAssignment::where('event_id', $record->id)->where('is_active', true)->count(),
            'canSeePayments' => Gate::allows(Admin::PAYMENTS_VIEW),
            'canModerate' => $canModerate,
            'actions' => $canModerate ? $this->availableActions($record) : [],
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

    private function findEvent(string $id): Event
    {
        return Event::allTenants()->whereKey($id)->firstOrFail();
    }
}
