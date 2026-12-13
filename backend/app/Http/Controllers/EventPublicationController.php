<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\CompleteEventRequest;
use App\Models\Event;
use App\Models\MenuItem;
use App\Models\Ticket;
use App\Services\Checkout\TicketTierCatalog;
use App\Services\EventManagementService;
use App\Services\Events\EventCompletion;
use App\Services\Events\EventPublicationReadiness;
use App\Traits\FindsManagedEvents;
use Illuminate\Http\Request;

/**
 * An event's lifecycle after it is saved: the review before publishing, publishing and unpublishing,
 * opening and closing ordering, cancelling and duplicating. Every change goes through EventManagementService,
 * which checks readiness and audits it.
 */
class EventPublicationController extends Controller
{
    use FindsManagedEvents;

    public function __construct(private readonly EventManagementService $events) {}

    /**
     * The final review before publishing: every readiness check, with links to the section that fixes it.
     */
    public function review(Request $request, string $id): mixed
    {
        $event = $this->managedEvent($request, $id);
        $issues = $this->events->publicationReadiness($event, $request->user());
        $menu = MenuItem::withoutGlobalScopes()->where('event_id', $event->id)->whereNull('deleted_at')->where('is_active', true)->get();

        return view('events.review', [
            'event' => $event,
            'issues' => $issues,
            'blocking' => array_values(array_filter($issues, fn ($i) => $i['critical'])),
            'suggestions' => array_values(array_filter($issues, fn ($i) => ! $i['critical'])),
            'sections' => EventPublicationReadiness::SECTIONS,
            'tiers' => TicketTierCatalog::sellable($event),
            'itemCount' => $menu->reject(fn ($m) => $m->isPackage())->count(),
            'packageCount' => $menu->filter(fn ($m) => $m->isPackage())->count(),
        ]);
    }

    /**
     * Publish the event, making it publicly discoverable.
     */
    public function publish(Request $request, string $id): mixed
    {
        $event = $this->managedEvent($request, $id);
        try {
            $event = $this->events->setStatus($request->user(), $event->id, 'published');
        } catch (\InvalidArgumentException $e) {
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'error' => $e->getMessage(),
                    'issues' => $this->events->publicationReadiness($event, $request->user())], 422);
            }

            return redirect()->route('events.review', $event->id)->with('error', 'This event is not ready to publish yet. Finish the items below.');
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Event published successfully. Now visible to the public.',
                'event' => $event,
                'shareable_url' => $event->shareable_url,
                'social_meta' => $event->social_metadata,
            ]);
        }

        return back()->with('status', "Event '{$event->title}' published successfully.");
    }

    /**
     * Unpublish the event, temporarily withdrawing it from public view.
     */
    public function unpublish(Request $request, string $id): mixed
    {
        $event = $this->managedEvent($request, $id);
        try {
            $event = $this->events->setStatus($request->user(), $event->id, 'unpublished');
        } catch (\InvalidArgumentException $e) {
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'error' => $e->getMessage()], 422);
            }

            return back()->with('error', $e->getMessage());
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Event unpublished. Hidden from anonymous visitors.',
                'event' => $event,
            ]);
        }

        return back()->with('status', "Event '{$event->title}' unpublished.");
    }

    /**
     * Cancel the event: it leaves discovery, ordering closes, and it can never be reopened. Existing orders and
     * tickets are kept so refunds can be handled. The host gives a reason, which is written to the audit log.
     */
    public function cancel(Request $request, string $id): mixed
    {
        $event = $this->managedEvent($request, $id);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']]);
        $event = $this->events->cancelEvent($request->user(), $event->id, $data['reason']);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => 'Event cancelled.', 'event' => $event]);
        }

        return redirect()->route('host.dashboard')->with('status', "'{$event->title}' is cancelled. Ticket holders keep their orders until you refund them.");
    }

    /**
     * Mark a started event completed by hand (decision 0012): ordering closes and it shows as past. Who may do it is
     * EventPolicy::complete; EventCompletion checks the event has started and audits it.
     */
    public function complete(CompleteEventRequest $request, string $id, EventCompletion $completion): mixed
    {
        $event = $this->managedEvent($request, $id);
        try {
            $event = $completion->markCompleted($request->user(), $event, $request->validated('reason'));
        } catch (\InvalidArgumentException $e) {
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'error' => $e->getMessage()], 422);
            }

            return back()->with('error', $e->getMessage());
        }

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => 'Event marked completed.', 'event' => $event]);
        }

        return back()->with('status', "'{$event->title}' is marked completed. Ordering is closed.");
    }

    /**
     * Duplicate a managed event into a new draft Ã¢â‚¬â€ same content, ticket inventory,
     * menu, schedule and gallery. Orders and sales are never copied.
     */
    public function duplicate(Request $request, string $id): mixed
    {
        $copy = $this->events->duplicateEvent($request->user(), $id);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Event duplicated as a draft.',
                'event' => $copy,
                'redirect' => route('events.edit', $copy->id),
            ]);
        }

        return redirect()->route('events.edit', $copy->id)
            ->with('status', "'{$copy->title}' created as a draft. Review the details, then publish when ready.");
    }

    /**
     * Toggle advance ordering status.
     */
    public function toggleOrdering(Request $request, string $id): mixed
    {
        $event = $this->managedEvent($request, $id);
        // Only a published event can take orders; a draft is opened by publishing it, after the readiness check.
        try {
            $event = $this->events->setOrderingOpen($request->user(), $event->id, ! $event->is_ordering_open);
        } catch (\InvalidArgumentException $e) {
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'error' => $e->getMessage()], 422);
            }

            return back()->with('error', $e->getMessage());
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $event->is_ordering_open ? 'Ordering opened' : 'Ordering closed',
                'is_ordering_open' => $event->is_ordering_open,
            ]);
        }

        return back()->with('status', $event->is_ordering_open ? 'Advance ordering opened.' : 'Advance ordering closed.');
    }
}
