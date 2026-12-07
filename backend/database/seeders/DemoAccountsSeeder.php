<?php

namespace Database\Seeders;

use App\Enums\HostVerificationStatus;
use App\Models\AdminPermission;
use App\Models\Event;
use App\Models\HostIdentityVerification;
use App\Models\HostPaymentPolicy;
use App\Models\Organizer;
use App\Models\OrganizerUser;
use App\Models\PolicyAcceptance;
use App\Models\User;
use App\Models\UserRole;
use App\Services\LegalComplianceService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Local development sign-in accounts, one per account type.
 * Never run in production: these share a well-known password.
 */
class DemoAccountsSeeder extends Seeder
{
    public const DEMO_PASSWORD = 'IslandDemo2026!';

    public function run(): void
    {
        if (app()->environment('production')) {
            return;
        }

        $accounts = [
            ['email' => 'attendee@islandevents.example', 'name' => 'Demo Attendee', 'role' => null, 'organizer' => null],
            ['email' => 'host@islandevents.example', 'name' => 'Demo Event Host', 'role' => 'event_host', 'organizer' => 'org-kingston-youth'],
            ['email' => 'admin@islandevents.example', 'name' => 'Demo Delegated Admin', 'role' => 'admin', 'organizer' => null],
        ];

        foreach ($accounts as $account) {
            $user = User::updateOrCreate(['email' => $account['email']], [
                'name' => $account['name'],
                'phone' => '+1 (305) 555-0199',
                'password' => Hash::make(self::DEMO_PASSWORD),
                'status' => 'active',
                'email_verified_at' => now(),
                // Each demo account signs in to its own dashboard, even after an earlier context switch.
                'current_context_role' => $account['role'] ?? 'attendee',
            ]);

            UserRole::updateOrCreate(['user_id' => $user->id, 'role' => 'attendee'], ['is_active' => true, 'assigned_at' => now()]);

            if ($account['role']) {
                UserRole::updateOrCreate(['user_id' => $user->id, 'role' => $account['role']], ['is_active' => true, 'assigned_at' => now()]);
            }

            // The demo administrator gets oversight permissions across organizers, but no audit-log
            // access and no payment verification, so the console's permission limits are visible.
            if ($account['role'] === 'admin') {
                AdminPermission::updateOrCreate(['user_id' => $user->id], [
                    'scope' => 'all',
                    'can_manage_events' => true,
                    'can_moderate_content' => true,
                    'can_support_orders' => true,
                    'can_view_payments' => true,
                    'can_view_reports' => true,
                    'can_access_audit_logs' => false,
                    // Compliance management, but not identity documents: a system administrator grants those
                    // on the Compliance Dashboard's Access page.
                    'can_manage_compliance' => true,
                    'assigned_organizer_ids' => [],
                ]);
            }

            if ($account['organizer']) {
                OrganizerUser::updateOrCreate(
                    ['organizer_id' => $account['organizer'], 'user_id' => $user->id],
                    ['role' => 'event_owner', 'is_active' => true]
                );
            }

            // The demo host passes the publication gates (EventPublicationGates) like a real approved host would:
            // a demo identity verification with no document, and the account policies and host acknowledgements, labelled as demo
            // data. Never run this seeder against a production database.
            if ($account['role'] === 'event_host') {
                HostIdentityVerification::firstOrCreate(['user_id' => $user->id], [
                    'status' => HostVerificationStatus::APPROVED->value,
                    'legal_full_name' => $account['name'],
                    'malware_scan_status' => 'not_applicable',
                    'submitted_at_utc' => now(),
                    'reviewed_at_utc' => now(),
                    'review_notes' => 'DEMO ACCOUNT: seeded for local development. No identity document exists.',
                ]);
                $policies = array_merge(LegalComplianceService::registrationPolicies(), LegalComplianceService::hostResponsibilityPolicies());
                foreach ($policies as $spec) {
                    PolicyAcceptance::firstOrCreate(
                        ['user_id' => $user->id, 'policy_name' => $spec['policy_name'], 'policy_version' => $spec['version']],
                        ['acceptance_status' => 'accepted', 'accepted_at_utc' => now(), 'context' => 'demo_seed',
                            'metadata' => ['note' => 'DEMO ACCOUNT: seeded for local development.']]
                    );
                }
            }
        }

        // The demo host offers Zelle, Cash App, bank transfer, and cash at pickup so every checkout path can be tried.
        // Placeholder account details: never real banking information.
        if (Organizer::whereKey('org-kingston-youth')->exists()) {
            HostPaymentPolicy::updateOrCreate(['organizer_id' => 'org-kingston-youth'], [
                'enable_cash' => true,
                'enable_bank' => true,
                'bank_transfer_instructions' => 'DEMO ONLY: configure a verified U.S. ACH recipient before accepting transfers.',
                'enable_zelle' => true,
                'zelle_handle' => 'payments@islandevents.example',
                'zelle_instructions' => 'DEMO ONLY: send the exact total and include your order code in the Zelle memo.',
                'enable_cashapp' => true,
                'cashapp_handle' => '$KingstonYouthDemo',
                'cash_app_instructions' => 'DEMO ONLY: include your food or ticket order code in the For note.',
                'require_transfer_reference' => true,
                'require_sender_name' => false,
            ]);

            // Sample ticket types for the demo US event, so the ticket step can be tried.
            $usEvent = Event::withoutGlobalScopes()->find('evt-kingston-harbour-fry');
            if ($usEvent && empty($usEvent->ticket_tiers) && ! app()->environment('testing')) {
                $usEvent->ticket_tiers = [
                    ['id' => 'tier-ga', 'name' => 'General Admission', 'description' => 'Entry to the waterfront grounds and live stage.', 'priceJMD' => 0, 'priceUSD' => 15, 'availableStock' => 200, 'maxPerCustomer' => 6],
                    ['id' => 'tier-vip', 'name' => 'VIP Waterfront Lounge', 'description' => 'Express entry and reserved seating.', 'priceJMD' => 0, 'priceUSD' => 45, 'availableStock' => 45, 'maxPerCustomer' => 4],
                ];
                $usEvent->save();
            }
        }
    }
}
