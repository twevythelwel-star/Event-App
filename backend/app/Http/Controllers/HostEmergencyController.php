<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\EventEmergencyAck;
use App\Models\EventEmergencyAnnouncement;
use App\Models\EventEmergencyProfile;
use App\Models\EventIncident;
use App\Models\EventLostFoundItem;
use App\Models\EventWorkerAssignment;
use App\Models\Order;
use App\Services\AuditLogService;
use App\Services\EventManagementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Event Emergency Command Center. Supervisors/managers issue announcements,
 * track acknowledgements, log incidents and keep emergency contacts, assembly
 * points and procedures current. This supplements — never replaces — calling
 * emergency services; every screen says so.
 */
class HostEmergencyController extends Controller
{
    public function index(Request $request, string $event): View
    {
        $eventModel = $this->event($request, $event);

        $profile = EventEmergencyProfile::where('event_id', $eventModel->id)->first();
        $announcements = EventEmergencyAnnouncement::where('event_id', $eventModel->id)
            ->with('creator:id,name')->withCount('acks')->latest('created_at')->limit(20)->get();
        $incidents = EventIncident::where('event_id', $eventModel->id)->with(['reporter:id,name', 'resolver:id,name'])->latest()->limit(50)->get();
        $staff = EventWorkerAssignment::where('event_id', $eventModel->id)->where('is_active', true)->with('user:id,name,email')->get();

        // Occupancy: checked-in orders vs the venue's declared capacity (venue plan).
        $checkedIn = (int) Order::withoutGlobalScopes()->where('event_id', $eventModel->id)->whereNull('deleted_at')->whereNotNull('checked_in_at')->count();
        $onSite = (int) Order::withoutGlobalScopes()->where('event_id', $eventModel->id)->whereNull('deleted_at')
            ->whereIn('status', ['paid', 'partially_refunded', 'confirmed'])->count();
        $capacity = DB::table('venue_layouts')->where('event_id', $eventModel->id)->value('capacity');
        $lostFound = EventLostFoundItem::where('event_id', $eventModel->id)->with('reporter:id,name')->latest()->limit(50)->get();

        return view('host.event-emergency', [
            'event' => $eventModel,
            'profile' => $profile,
            'announcements' => $announcements,
            'incidents' => $incidents,
            'staff' => $staff,
            'checkedIn' => $checkedIn,
            'paidOrders' => $onSite,
            'venueCapacity' => $capacity !== null ? (int) $capacity : null,
            'lostFound' => $lostFound,
        ]);
    }

    public function saveProfile(Request $request, string $event): RedirectResponse
    {
        $eventModel = $this->event($request, $event);
        $data = $request->validate([
            'contacts' => ['nullable', 'string', 'max:8000'],
            'assembly_points' => ['nullable', 'string', 'max:4000'],
            'plan' => ['nullable', 'string', 'max:10000'],
        ]);

        // Contacts and assembly points arrive as "Name | Role | Phone" per line.
        $parse = function (?string $raw): array {
            return collect(preg_split('/\r\n|\r|\n/', (string) $raw))
                ->map(fn ($l) => array_map('trim', explode('|', $l)))
                ->filter(fn ($p) => $p[0] !== '')
                ->map(fn ($p) => ['name' => mb_substr($p[0], 0, 120), 'role' => mb_substr($p[1] ?? '', 0, 80), 'phone' => mb_substr($p[2] ?? '', 0, 40)])
                ->take(20)->values()->all();
        };

        EventEmergencyProfile::updateOrCreate(['event_id' => $eventModel->id], [
            'organizer_id' => $eventModel->organizer_id,
            'contacts' => $parse($data['contacts'] ?? null),
            'assembly_points' => collect(preg_split('/\r\n|\r|\n/', (string) ($data['assembly_points'] ?? '')) ?: [])
                ->map(fn (string $line): string => trim($line))->filter()->take(10)->map(fn ($l) => ['label' => mb_substr($l, 0, 160)])->values()->all(),
            'plan' => filled($data['plan'] ?? null) ? mb_substr(trim((string) $data['plan']), 0, 10000) : null,
            'updated_by' => $request->user()->id,
        ]);

        return redirect()->route('host.events.emergency', $eventModel->id)->with('status', 'Emergency profile saved.');
    }

    public function announce(Request $request, string $event): RedirectResponse
    {
        $eventModel = $this->event($request, $event);
        $data = $request->validate([
            'severity' => ['required', Rule::in(array_keys(EventEmergencyAnnouncement::SEVERITIES))],
            'audience' => ['required', Rule::in(array_keys(EventEmergencyAnnouncement::AUDIENCES))],
            'title' => ['required', 'string', 'max:140'],
            'message' => ['required', 'string', 'max:2000'],
        ]);

        $announcement = EventEmergencyAnnouncement::create([
            'organizer_id' => $eventModel->organizer_id,
            'event_id' => $eventModel->id,
            'severity' => $data['severity'],
            'audience' => $data['audience'],
            'title' => $data['title'],
            'message' => $data['message'],
            'created_by' => $request->user()->id,
        ]);

        AuditLogService::log(
            action: 'emergency_announcement_issued',
            targetEntity: 'event_emergency_announcements',
            targetId: $announcement->id,
            details: "{$data['severity']} announcement \"{$data['title']}\" issued for event \"{$eventModel->title}\" to {$data['audience']}.",
            actor: $request->user(),
            organizerId: (string) $eventModel->organizer_id,
            eventId: (string) $eventModel->id,
        );

        return redirect()->route('host.events.emergency', $eventModel->id)->with('status', 'Announcement issued.');
    }

    /** Signed-in users acknowledge an announcement once — but only people actually
     *  connected to the event: its staff, its hosts, or attendees holding a ticket. */
    public function acknowledge(Request $request, string $event, string $announcement): RedirectResponse|JsonResponse
    {
        $announcementModel = EventEmergencyAnnouncement::where('event_id', $event)->findOrFail($announcement);
        $user = $request->user();

        $isStaff = EventWorkerAssignment::where('event_id', $event)->where('user_id', $user->id)->where('is_active', true)->exists();
        $isHost = ! $isStaff && rescue(fn () => (bool) app(EventManagementService::class)->findEvent($user, $event), false, report: false);
        $isAttendee = ! $isStaff && ! $isHost
            && Order::where('event_id', $event)->where(fn ($q) => $q->where('user_id', $user->id)->orWhere('email', $user->email))->exists();
        abort_unless($isStaff || $isHost || $isAttendee, 403);

        EventEmergencyAck::firstOrCreate(
            ['announcement_id' => $announcementModel->id, 'user_id' => $request->user()->id],
            ['acked_at' => now()]
        );

        return $request->wantsJson()
            ? response()->json(['ok' => true])
            : back()->with('status', 'Acknowledged.');
    }

    public function storeIncident(Request $request, string $event): RedirectResponse
    {
        $eventModel = $this->event($request, $event);
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(EventIncident::TYPES))],
            'severity' => ['required', Rule::in(array_keys(EventIncident::SEVERITIES))],
            'location' => ['nullable', 'string', 'max:160'],
            'description' => ['required', 'string', 'max:2000'],
        ]);

        EventIncident::create($data + [
            'event_id' => $eventModel->id,
            'organizer_id' => $eventModel->organizer_id,
            'reported_by' => $request->user()->id,
            'status' => 'open',
        ]);

        AuditLogService::log(
            action: 'event_incident_reported',
            targetEntity: 'event_incidents',
            targetId: $eventModel->id,
            details: "{$data['type']} incident ({$data['severity']}) reported at \"{$eventModel->title}\".",
            actor: $request->user(),
            organizerId: (string) $eventModel->organizer_id,
            eventId: (string) $eventModel->id,
        );

        return redirect()->route('host.events.emergency', $eventModel->id)->with('status', 'Incident logged.');
    }

    public function resolveIncident(Request $request, string $event, string $incident): RedirectResponse
    {
        $eventModel = $this->event($request, $event);
        $row = EventIncident::where('event_id', $eventModel->id)->findOrFail($incident);
        $row->forceFill(['status' => 'resolved', 'resolved_by' => $request->user()->id, 'resolved_at' => now()])->save();

        return redirect()->route('host.events.emergency', $eventModel->id)->with('status', 'Incident resolved.');
    }

    /** Staff-facing incident report: any assigned worker can log one without host access. */
    public function reportIncident(Request $request, string $event): RedirectResponse
    {
        $eventModel = Event::withoutGlobalScopes()->whereNull('deleted_at')->findOrFail($event);
        $assignment = EventWorkerAssignment::where('event_id', $eventModel->id)->where('user_id', $request->user()->id)->where('is_active', true)->first();
        abort_if($assignment === null, 403);

        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(EventIncident::TYPES))],
            'severity' => ['required', Rule::in(['info', 'watch', 'warning', 'critical'])],
            'location' => ['nullable', 'string', 'max:160'],
            'description' => ['required', 'string', 'max:2000'],
        ]);

        EventIncident::create($data + [
            'event_id' => $eventModel->id,
            'organizer_id' => $eventModel->organizer_id,
            'reported_by' => $request->user()->id,
            'status' => 'open',
        ]);

        return back()->with('status', 'Incident reported to the command center.');
    }

    public function storeLostFound(Request $request, string $event): RedirectResponse
    {
        $eventModel = $this->event($request, $event);
        $data = $request->validate([
            'description' => ['required', 'string', 'max:300'],
            'found_location' => ['nullable', 'string', 'max:160'],
            'found_by_name' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        EventLostFoundItem::create($data + [
            'event_id' => $eventModel->id,
            'reported_by' => $request->user()->id,
            'status' => 'stored',
        ]);

        AuditLogService::log(
            action: 'lost_found_item_logged',
            targetEntity: 'event_lost_found_items',
            targetId: (string) $eventModel->id,
            details: "Lost-and-found item logged at \"{$eventModel->title}\": {$data['description']}",
            actor: $request->user(),
            organizerId: (string) $eventModel->organizer_id,
            eventId: (string) $eventModel->id,
        );

        return redirect()->route('host.events.emergency', $eventModel->id)->with('status', 'Item logged in lost & found.');
    }

    public function updateLostFound(Request $request, string $event, string $item): RedirectResponse
    {
        $eventModel = $this->event($request, $event);
        $row = EventLostFoundItem::where('event_id', $eventModel->id)->findOrFail($item);
        $data = $request->validate([
            'status' => ['required', Rule::in(array_keys(EventLostFoundItem::STATUSES))],
            'claimant_name' => ['nullable', 'string', 'max:120'],
            'claimant_contact' => ['nullable', 'string', 'max:160'],
        ]);

        $resolved = in_array($data['status'], ['claimed', 'disposed'], true);
        $row->forceFill($data + [
            'resolved_at' => $resolved ? now() : null,
        ])->save();

        AuditLogService::log(
            action: 'lost_found_item_updated',
            targetEntity: 'event_lost_found_items',
            targetId: (string) $row->id,
            details: "Lost-and-found item marked {$data['status']} at \"{$eventModel->title}\".",
            actor: $request->user(),
            organizerId: (string) $eventModel->organizer_id,
            eventId: (string) $eventModel->id,
        );

        return redirect()->route('host.events.emergency', $eventModel->id)->with('status', 'Lost-and-found item updated.');
    }

    private function event(Request $request, string $event): Event
    {
        return app(EventManagementService::class)->findEvent($request->user(), $event);
    }
}
