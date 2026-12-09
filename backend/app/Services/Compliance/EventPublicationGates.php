<?php

declare(strict_types=1);

namespace App\Services\Compliance;

use App\Enums\AccountType;
use App\Enums\HostVerificationStatus;
use App\Enums\TenantRole;
use App\Models\Compliance\CompliancePublicationOverride;
use App\Models\Compliance\HostPublishingSuspension;
use App\Models\Event;
use App\Models\EventComplianceAcknowledgement;
use App\Models\EventComplianceEvidence;
use App\Models\HostIdentityVerification;
use App\Models\OrganizerUser;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The compliance gates an event must pass before it is published (EventManagementService::publicationReadiness
 * and every publishing path use them). An event cannot be published while:
 *
 *   1. identity     a host of the event's organizer has not passed government ID verification;
 *   2. host_policies a host has not accepted every mandatory host responsibility acknowledgement;
 *   3. event_ack    the event's own Event Compliance acknowledgement is missing or out of date;
 *   4. arrangements the food or alcohol declarations are incomplete or contradict each other;
 *   5–7. item:{key} a requirement an administrator's rule makes mandatory for this event's jurisdiction has no
 *                   permit submitted, or its verification is unresolved (submitted, pending, rejected, expired).
 *
 * Food requirements only apply when the event provides food, and alcohol requirements only when it provides
 * alcohol (the checklist leaves the others out). Only requirement items (5–7) can be overridden, and only by a
 * compliance administrator with a documented reason and an expiry date (CompliancePublicationOverride). Gates
 * 1–4 are the host's own identity and legal statements: no administrator can give them on the host's behalf.
 */
final class EventPublicationGates
{
    public const OVERRIDABLE_PREFIX = 'item:';

    public function __construct(
        private readonly EventComplianceService $acknowledgements,
        private readonly EventRequirementChecklist $checklist,
    ) {}

    /**
     * @return list<array{code: string, section: string, message: string, overridable: bool, override: ?CompliancePublicationOverride}>
     */
    public function check(Event $event, ?User $actor = null): array
    {
        return $this->checkMany([$event], $actor)[(string) $event->id];
    }

    /**
     * check() for several events at once. The records every event needs (owners, acknowledgements, evidence,
     * overrides) are read once for all of them, and each host's own standing once per host, so the cost does not
     * grow with every event. The gates themselves are the same as check()'s.
     *
     * @param  iterable<Event>  $events
     * @param  array<string, array{state: 'current'|'missing'|'outdated', acknowledgement: ?EventComplianceAcknowledgement, policy_updated?: true}>|null  $acknowledgementStatuses  EventComplianceService::statuses()
     *                                                                                                                                                                              for these events, when already read
     * @return array<string, list<array{code: string, section: string, message: string, overridable: bool, override: ?CompliancePublicationOverride}>> by event id
     */
    public function checkMany(iterable $events, ?User $actor = null, ?array $acknowledgementStatuses = null): array
    {
        $events = collect($events)->keyBy(fn (Event $event): string => (string) $event->id);
        if ($events->isEmpty()) {
            return [];
        }

        $eventIds = $events->keys()->all();
        $ownersByOrganizer = $this->ownersByOrganizer($events->pluck('organizer_id')->unique()->all());
        $actorIsSystemAdmin = $actor?->hasRole(AccountType::SYSTEM_ADMIN) ?? false;
        $acknowledgementStatuses ??= $this->acknowledgements->statuses($events);
        $evidence = EventComplianceEvidence::whereIn('event_id', $eventIds)->latest('id')->get()->groupBy('event_id');
        $overrides = CompliancePublicationOverride::with('grantor')->whereIn('event_id', $eventIds)->active()->get()->groupBy('event_id');
        $standing = [];

        return $this->checklist->batch(fn (): array => $events->map(function (Event $event, string $id) use (
            $actor, $actorIsSystemAdmin, $ownersByOrganizer, $acknowledgementStatuses, $evidence, $overrides, &$standing
        ): array {
            $hosts = $this->hostsAmong($ownersByOrganizer[(string) $event->organizer_id] ?? collect(), $actor, $actorIsSystemAdmin);
            foreach ($hosts as $host) {
                $standing[$host->id] ??= $this->standing($host);
            }

            return $this->gatesFor(
                $event,
                $hosts,
                $standing,
                $acknowledgementStatuses[$id] ?? $this->acknowledgements->status($event),
                EventRequirementChecklist::latestPerItem($evidence->get($id) ?? collect()),
                ($overrides->get($id) ?? collect())->keyBy('gate_code'),
            );
        })->all());
    }

    /**
     * @param  list<User>  $hosts
     * @param  array<int, array{suspension: ?HostPublishingSuspension, identity_verified: bool, missing_policies: list<string>}>  $standing  by host id
     * @param  array{state: 'current'|'missing'|'outdated', acknowledgement: ?EventComplianceAcknowledgement, policy_updated?: true}  $ackStatus
     * @param  Collection<string, EventComplianceEvidence>  $evidence
     * @param  Collection<string, CompliancePublicationOverride>  $overrides  active overrides by gate code
     * @return list<array{code: string, section: string, message: string, overridable: bool, override: ?CompliancePublicationOverride}>
     */
    private function gatesFor(Event $event, array $hosts, array $standing, array $ackStatus, Collection $evidence, Collection $overrides): array
    {
        $gates = [];
        $add = function (string $code, string $section, string $message, bool $overridable = false) use (&$gates) {
            $gates[] = ['code' => $code, 'section' => $section, 'message' => $message, 'overridable' => $overridable, 'override' => null];
        };

        // 0: a compliance administrator suspended this event, or a host's publishing privileges. Never overridable.
        if ($event->compliance_suspended_at !== null) {
            $add('event_suspended', 'identity', 'EventBite suspended this event on compliance grounds'
                .($event->compliance_suspension_reason ? ': '.$event->compliance_suspension_reason : '').'. It cannot be published until the suspension is lifted.');
        }

        // 1 and 2: the hosts behind the event (its organizer's event owners, and a host publishing it themselves).
        if ($hosts === []) {
            $add('identity', 'identity', "This event's organizer has no active event host whose identity can be verified.");
        }
        foreach ($hosts as $host) {
            $hostStanding = $standing[$host->id];
            if ($suspension = $hostStanding['suspension']) {
                $add('host_suspended', 'identity', "{$host->name}'s publishing privileges are suspended: {$suspension->reason}");
            }
            if (! $hostStanding['identity_verified']) {
                $add('identity', 'identity', "{$host->name} has not passed government ID verification. An approved, unexpired ID verification is needed before this event can be published.");
            }
            if ($hostStanding['missing_policies'] !== []) {
                $add('host_policies', 'identity', "{$host->name} has not accepted these mandatory host acknowledgements: ".implode('; ', $hostStanding['missing_policies']).'.');
            }
        }

        // 3: this event's own acknowledgement, covering what it does now.
        $status = $ackStatus['state'];
        if ($status !== 'current') {
            $add('event_ack', 'event-compliance', match (true) {
                $status === 'missing' => "Give the event's applicable jurisdiction and confirm the Event Compliance declarations for this event.",
                ! empty($ackStatus['policy_updated']) => 'EventBite updated the Event Compliance declarations since they were confirmed for this event. Review and confirm them again.',
                default => "The event's jurisdiction, food-service or alcohol-service arrangements changed after the Event Compliance declarations were confirmed. Confirm them again.",
            });
        }

        // 4: the food and alcohol declarations.
        foreach ($this->arrangementProblems($event) as $problem) {
            $add('arrangements', 'event-compliance', $problem);
        }

        // 5–7: requirements an administrator's rule makes mandatory here, for what this event provides.
        $built = $this->checklist->build(EventRequirementChecklist::factsFromEvent($event), $event, $evidence);
        foreach ($built['sections'] as $section) {
            foreach ($section['items'] as $item) {
                if ($item['base'] !== 'required') {
                    continue;
                }
                $where = "{$item['title']} ({$item['level']['name']}, {$section['label']})";
                $message = match ($item['status']) {
                    'required' => "Submit the permit or licence for {$where}.",
                    'submitted', 'pending_verification' => "{$where} is waiting for an EventBite administrator to verify it.",
                    'rejected' => "{$where} was rejected".($item['evidence']?->review_comment ? ": {$item['evidence']->review_comment}" : '').'. Submit it again.',
                    'expired' => "{$where} has expired. Submit the renewed permit or licence.",
                    default => null,
                };
                if ($message !== null) {
                    $add(self::OVERRIDABLE_PREFIX.$item['key'], 'requirements', $message, true);
                }
            }
        }

        foreach ($gates as &$gate) {
            if ($gate['overridable'] && $overrides->has($gate['code'])) {
                $gate['override'] = $overrides->get($gate['code']);
            }
        }

        return $gates;
    }

    /** @return list<array{code: string, section: string, message: string, overridable: bool, override: null}> the gates still blocking publication (not overridden) */
    public function blocking(Event $event, ?User $actor = null): array
    {
        return array_values(array_filter($this->check($event, $actor), fn ($gate) => $gate['override'] === null));
    }

    /** @return list<User> the event's organizer's active event owners, plus a host publishing it themselves */
    public function hosts(Event $event, ?User $actor = null): array
    {
        $owners = $this->ownersByOrganizer([(string) $event->organizer_id])[(string) $event->organizer_id] ?? collect();

        return $this->hostsAmong($owners, $actor, $actor?->hasRole(AccountType::SYSTEM_ADMIN) ?? false);
    }

    /**
     * The active event owners of each organizer, with their roles loaded.
     *
     * @param  list<string>  $organizerIds
     * @return array<string, Collection<int, User>> by organizer id
     */
    private function ownersByOrganizer(array $organizerIds): array
    {
        $memberships = OrganizerUser::whereIn('organizer_id', $organizerIds)
            ->where('role', TenantRole::EVENT_OWNER->value)->where('is_active', true)
            ->get(['organizer_id', 'user_id']);
        $users = User::with('userRoles')->whereIn('id', $memberships->pluck('user_id')->unique())->get()->keyBy('id');

        return $memberships->groupBy('organizer_id')
            ->map(fn (Collection $rows): Collection => $rows->map(fn (OrganizerUser $row): ?User => $users->get($row->user_id))
                ->filter()->unique('id')->sortBy('id')->values())
            ->all();
    }

    /**
     * $owners, plus $actor when they publish an event of an organizer they do not own (system administrators aside),
     * less system administrators who are not hosts themselves.
     *
     * @param  Collection<int, User>  $owners
     * @return list<User>
     */
    private function hostsAmong(Collection $owners, ?User $actor, bool $actorIsSystemAdmin): array
    {
        if ($actor && ! $actorIsSystemAdmin && ! $owners->contains('id', $actor->id)) {
            $owners = $owners->concat([$actor]);
        }

        return $owners->filter(fn (User $user) => ! $user->hasRole(AccountType::SYSTEM_ADMIN) || $user->hasRole(AccountType::EVENT_HOST))->values()->all();
    }

    /**
     * What about a host blocks every event they are behind: a publishing suspension, identity, host acknowledgements.
     *
     * @return array{suspension: ?HostPublishingSuspension, identity_verified: bool, missing_policies: list<string>}
     */
    private function standing(User $host): array
    {
        return [
            'suspension' => HostPublishingSuspension::activeFor((int) $host->id),
            'identity_verified' => self::identityVerified($host),
            'missing_policies' => self::missingHostPolicies($host),
        ];
    }

    /**
     * An approved, unexpired government ID verification. Nothing else counts: not an approved host application, not
     * an application flag. Approval of an ID requires an uploaded document (HostIdentityVerificationService).
     */
    public static function identityVerified(User $user): bool
    {
        return self::verificationPasses(HostIdentityVerification::where('user_id', $user->id)->latest()->first());
    }

    /** Whether a host's latest ID verification (null: none) is approved and unexpired. */
    public static function verificationPasses(?HostIdentityVerification $latest): bool
    {
        return $latest !== null && $latest->status === HostVerificationStatus::APPROVED->value && ! $latest->isDocumentExpired();
    }

    /** @return list<string> titles of the current host responsibility acknowledgements this user has not accepted */
    public static function missingHostPolicies(User $user): array
    {
        // Every mandatory host acknowledgement in force for this host (by jurisdiction), at its required version:
        // a material change published since needs accepting again; a minor one does not.
        $catalog = app(PolicyCatalog::class);
        $missing = [];
        foreach ($catalog->group('host') as $name => $spec) {
            if ($spec['mandatory'] && $catalog->appliesTo($user, $spec, ignoreRole: true) && $catalog->state($user, $name) !== 'accepted') {
                $missing[] = $spec['title'];
            }
        }

        return $missing;
    }

    /** @return list<string> */
    private function arrangementProblems(Event $event): array
    {
        $problems = [];
        if ($event->food_service_mode === null) {
            $problems[] = 'Say whether this event provides food, and whether it is sold or complimentary (Event Compliance: "Food at this event").';
        }
        if ($event->alcohol_service_mode === null) {
            $problems[] = 'Say whether this event provides alcohol, and how: sold, included in the ticket, complimentary or BYOB (Event Compliance: "Alcohol at this event").';
        }
        $food = $event->food_service_mode;
        $alcohol = $event->alcohol_service_mode;
        if ($food === 'none' && $event->supports_food_ordering) {
            $problems[] = 'Food ordering is on, but "Food at this event" says no food. Correct one of them.';
        }
        if ($alcohol === 'none' && $event->serves_alcohol) {
            $problems[] = 'Alcohol service is ticked, but "Alcohol at this event" says no alcohol. Correct one of them.';
        }
        if ($food !== null && $food !== 'none') {
            if (trim((string) $event->food_permit_status) === '') {
                $problems[] = 'Give the food-service permit and inspection status.';
            }
            if (! $event->allergen_disclosure_confirmed || ! $event->temperature_and_sanitation_confirmed) {
                $problems[] = 'Confirm the food temperature and sanitation, and the allergen disclosures.';
            }
        }
        if ($alcohol !== null && $alcohol !== 'none') {
            if (! $event->alcohol_age_verification_required) {
                $problems[] = 'Alcohol is provided: confirm the legal drinking age and government ID checks.';
            }
            // Selling, including or giving alcohol needs a licence status unless a licensed vendor serves it; BYOB does not sell or serve.
            if ($alcohol !== 'byob' && ! $event->uses_licensed_alcohol_vendor
                && (trim((string) $event->alcohol_permit_status) === '' || $event->alcohol_permit_status === 'no_alcohol')) {
                $problems[] = 'Give the alcohol licence or special-event permit status, or say a licensed alcohol vendor serves it.';
            }
        }

        return $problems;
    }
}
