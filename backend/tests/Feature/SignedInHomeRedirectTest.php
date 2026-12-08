<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * A signed-in visitor to the homepage goes to the dashboard of their active role, as User::getActiveRole() resolves it.
 * Regression: the redirect once trusted current_context_role as stored, so a revoked role still chose the dashboard.
 */
class SignedInHomeRedirectTest extends TestCase
{
    use RefreshDatabase;

    private function userWith(string $contextRole, ?string $heldRole, bool $roleActive = true): User
    {
        $user = User::create([
            'name' => 'Visitor',
            'email' => uniqid('visitor').'@example.test',
            'password' => bcrypt('password'),
            'status' => 'active',
            'current_context_role' => $contextRole,
        ]);
        if ($heldRole !== null) {
            UserRole::create(['user_id' => $user->id, 'role' => $heldRole, 'is_active' => $roleActive, 'assigned_at' => now()]);
        }

        return $user;
    }

    #[TestWith(['system_admin', 'system-admin.dashboard'])]
    #[TestWith(['admin', 'admin.dashboard'])]
    #[TestWith(['event_host', 'host.dashboard'])]
    #[TestWith(['attendee', 'attendee.dashboard'])]
    public function test_redirects_to_the_dashboard_of_the_active_role(string $role, string $dashboard): void
    {
        $this->actingAs($this->userWith($role, $role))->get('/')->assertRedirect(route($dashboard));
    }

    public function test_falls_back_to_the_attendee_dashboard_when_the_active_role_was_revoked(): void
    {
        $this->actingAs($this->userWith('admin', 'admin', roleActive: false))->get('/')->assertRedirect(route('attendee.dashboard'));
    }
}
