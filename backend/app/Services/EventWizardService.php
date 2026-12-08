<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AccountType;
use App\Models\Event;
use App\Models\OrganizerUser;
use App\Models\User;
use App\Services\Compliance\EventComplianceService;
use App\Services\Compliance\HostComplianceOverview;

/**
 * Logic behind the simple event-creation wizard (events/create-simple).
 *
 * The wizard is a guided, minimal path onto the same events.store endpoint the full
 * studio uses: it only decides which steps exist, which fields each step needs, which
 * starter templates are offered and how complete the current input is. It never
 * creates or validates events itself — StoreEventRequest and EventManagementService
 * remain the single source of truth.
 */
class EventWizardService
{
    /**
     * The wizard steps, in order. `fields` lists the input names the step is
     * responsible for; completion is measured against the same names.
     */
    public function steps(): array
    {
        return [
            [
                'key' => 'basics',
                'number' => 1,
                'title' => 'The basics',
                'description' => 'What guests see first: a name, a category and a short pitch.',
                'fields' => ['title', 'category'],
            ],
            [
                'key' => 'when-where',
                'number' => 2,
                'title' => 'When & where',
                'description' => 'Date, times and the venue address. Guests need this to plan their night.',
                'fields' => ['event_date_iso', 'venue_name', 'street_address', 'city', 'state_code', 'zip_code'],
            ],
            [
                'key' => 'contact',
                'number' => 3,
                'title' => 'How guests reach you',
                'description' => 'Printed on tickets and receipts so guests can ask questions before they buy.',
                'fields' => ['organizer_name', 'organizer_phone'],
            ],
            [
                'key' => 'tickets',
                'number' => 4,
                'title' => 'Tickets',
                'description' => 'Start with one ticket type — you can add VIP, early-bird and more later.',
                'fields' => ['currency', 'ticket_tiers'],
            ],
            [
                'key' => 'compliance',
                'number' => 5,
                'title' => 'Legal confirmations',
                'description' => 'Every event needs its jurisdiction and the compliance declarations confirmed once.',
                'fields' => ['compliance_jurisdiction_county', 'compliance_jurisdiction_municipality', 'compliance'],
            ],
            [
                'key' => 'review',
                'number' => 6,
                'title' => 'Review & publish',
                'description' => 'One last look, then save a draft or publish straight away.',
                'fields' => [],
            ],
        ];
    }

    /**
     * Starter templates offered on the first step. Each preset fills sensible
     * defaults; the host can change every value before saving. `fields` maps to
     * input names used by the wizard form (ticket_tiers.0.* for the first row).
     */
    public function templates(): array
    {
        return [
            'blank' => [
                'label' => 'Start from scratch',
                'blurb' => 'An empty form with the essentials only.',
                'fields' => [],
            ],
            'community-gathering' => [
                'label' => 'Community gathering',
                'blurb' => 'Meetups, block parties and neighbourhood events.',
                'fields' => [
                    'category' => 'Community',
                    'description' => 'Join your neighbours for an evening of good food, music and community. Bring the family, bring a friend — everyone is welcome. Details on parking, entry and what to expect will be posted here closer to the date.',
                    'ticket_tiers.0.name' => 'General admission',
                    'ticket_tiers.0.price' => '0',
                    'ticket_tiers.0.available_stock' => '200',
                    'ticket_tiers.0.description' => 'Entry to the gathering',
                ],
            ],
            'food-event' => [
                'label' => 'Food event',
                'blurb' => 'Food festivals, cook-offs, supper clubs and tastings.',
                'fields' => [
                    'category' => 'Food',
                    'description' => 'A celebration of flavour: tastings, live cooking and plenty to share. Menu details, dietary options and ordering information will be available on the event page before doors open.',
                    'ticket_tiers.0.name' => 'Tasting entry',
                    'ticket_tiers.0.price' => '25',
                    'ticket_tiers.0.available_stock' => '150',
                    'ticket_tiers.0.description' => 'Includes tastings from participating vendors',
                ],
            ],
            'workshop' => [
                'label' => 'Workshop or class',
                'blurb' => 'Learning sessions, craft classes and skill shares.',
                'fields' => [
                    'category' => 'Workshop',
                    'description' => 'A hands-on session where you will learn something new and leave with something made. All materials are provided; just bring yourself and a friend if you like.',
                    'ticket_tiers.0.name' => 'Seat',
                    'ticket_tiers.0.price' => '35',
                    'ticket_tiers.0.available_stock' => '30',
                    'ticket_tiers.0.max_per_customer' => '2',
                    'ticket_tiers.0.description' => 'One seat, all materials included',
                ],
            ],
            'music-night' => [
                'label' => 'Music or entertainment night',
                'blurb' => 'Concerts, DJ nights, comedy and show events.',
                'fields' => [
                    'category' => 'Music',
                    'description' => 'An evening of live music and good company. Line-up, set times and door policy will be announced on the event page. Doors open early — come say hello.',
                    'ticket_tiers.0.name' => 'Early bird',
                    'ticket_tiers.0.price' => '20',
                    'ticket_tiers.0.available_stock' => '100',
                    'ticket_tiers.0.description' => 'Limited early-bird release',
                    'ticket_tiers.0.sale_end' => now()->addDays(14)->format('Y-m-d\TH:i'),
                ],
            ],
        ];
    }

    /**
     * How complete the wizard input is: per-step status plus an overall percentage.
     * Used by the progress endpoint; the page itself computes the same client-side.
     *
     * @return array{steps: array<string, string>, percent: int}
     */
    public function completion(array $input): array
    {
        $steps = [];
        $done = 0;
        $total = 0;

        foreach ($this->steps() as $step) {
            if ($step['key'] === 'review') {
                continue;
            }
            $total++;
            $missing = 0;
            foreach ($step['fields'] as $field) {
                if ($field === 'ticket_tiers') {
                    $rows = array_filter((array) ($input['ticket_tiers'] ?? []), fn ($row) => is_array($row) && trim((string) ($row['name'] ?? '')) !== '');
                    if ($rows === []) {
                        $missing++;
                    }

                    continue;
                }
                if ($field === 'compliance') {
                    // The declarations are checked server-side; count them as one field group.
                    $declarations = collect(EventComplianceService::declarations())
                        ->flatMap(fn ($group) => array_keys($group['items']));
                    $missing += $declarations->filter(fn ($key) => empty($input[$key]))->count() > 0 ? 1 : 0;

                    continue;
                }
                if (trim((string) ($input[$field] ?? '')) === '') {
                    $missing++;
                }
            }
            // The jurisdiction needs a county or municipality as well as a state.
            if ($step['key'] === 'when-where' && trim((string) ($input['state_code'] ?? '')) === '') {
                $missing++;
            }
            $status = $missing === 0 ? 'complete' : ($missing >= count($step['fields']) ? 'empty' : 'partial');
            $steps[$step['key']] = $status;
            if ($status === 'complete') {
                $done++;
            }
        }

        return ['steps' => $steps, 'percent' => $total > 0 ? (int) round($done / $total * 100) : 0];
    }

    /**
     * Onboarding milestones for a host, computed from real account state so the
     * dashboard checklist reflects progress without extra bookkeeping.
     *
     * @return array<int, array{key: string, label: string, done: bool, url: string}>
     */
    public function milestones(User $user): array
    {
        $organizerIds = OrganizerUser::where('user_id', $user->id)->where('is_active', true)->pluck('organizer_id');
        $hostEvents = Event::withoutGlobalScopes()->whereIn('organizer_id', $organizerIds);
        $eventCount = (clone $hostEvents)->count();
        $publishedCount = (clone $hostEvents)->where('status', 'published')->count();

        return [
            [
                'key' => 'welcome',
                'label' => 'Take the quick tour of the host tools',
                'done' => (bool) session('host_wizard_seen'),
                'url' => route('events.create.wizard'),
            ],
            [
                'key' => 'first-draft',
                'label' => 'Create your first event draft',
                'done' => $eventCount > 0,
                'url' => route('events.create.wizard'),
            ],
            [
                'key' => 'compliance',
                'label' => 'Confirm your identity and host compliance',
                'done' => $user->hasRole(AccountType::SYSTEM_ADMIN) || $this->complianceCurrent($user),
                'url' => route('host.compliance'),
            ],
            [
                'key' => 'first-published',
                'label' => 'Publish your first event',
                'done' => $publishedCount > 0,
                'url' => $eventCount > 0 ? route('host.dashboard') : route('events.create.wizard'),
            ],
        ];
    }

    /** Whether the host has no outstanding compliance work. */
    private function complianceCurrent(User $user): bool
    {
        try {
            $overview = app(HostComplianceOverview::class)->for($user);
        } catch (\Throwable) {
            return false;
        }

        return ($overview['account']['tone'] ?? 'warning') === 'success';
    }
}
