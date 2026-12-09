<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AdminPermission;
use App\Models\SecurityAuditLog;
use App\Models\SystemPlatformSetting;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The QR code, notification, fraud prevention and feature flag pages of the admin console: each shows its
 * settings, saves a change with an audit entry, and is closed to administrators who cannot manage settings.
 */
class AdminOperationalSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function systemAdmin(): User
    {
        $user = User::create(['name' => 'Root Admin', 'email' => 'root@islandevents.example', 'password' => bcrypt('password'), 'status' => 'active', 'is_system_admin' => true]);
        UserRole::create(['user_id' => $user->id, 'role' => 'system_admin', 'is_active' => true, 'assigned_at' => now()]);

        return $this->enrollTwoFactor($user);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, mixed>, 2: string, 3: array<string, mixed>}>
     */
    public static function pages(): array
    {
        return [
            'qr codes' => ['qr-codes', ['qr_design_version' => 3, 'qr_default_preset' => 'neon', 'qr_enforce_design_rules' => '1'], 'qr_code_configuration_changed', ['qr_design_version' => 3, 'qr_default_preset' => 'neon', 'qr_enforce_design_rules' => true]],
            'notifications' => ['notifications', ['email_notifications_enabled' => '1', 'sms_notifications_enabled' => '0', 'push_notifications_enabled' => '1'], 'notification_settings_changed', ['email_notifications_enabled' => true, 'sms_notifications_enabled' => false, 'push_notifications_enabled' => true]],
            'fraud prevention' => ['fraud', ['fraud_detection_enabled' => '1', 'max_orders_per_ip_hour' => 7, 'max_amount_per_order_minor' => 250000, 'require_3ds_above_minor' => 50000], 'fraud_prevention_changed', ['fraud_detection_enabled' => true, 'max_orders_per_ip_hour' => 7, 'max_amount_per_order_minor' => 250000, 'require_3ds_above_minor' => 50000]],
            'feature flags' => ['feature-flags', ['feature_flags' => ['enable_waitlist', 'enable_gift_cards']], 'feature_flags_changed', ['feature_flags' => ['enable_waitlist', 'enable_gift_cards']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $expected
     */
    #[DataProvider('pages')]
    public function test_a_system_admin_sees_and_saves_the_page(string $path, array $input, string $auditAction, array $expected): void
    {
        $root = $this->systemAdmin();

        $this->actingAs($root)->get("/admin/console/{$path}")->assertOk()
            ->assertSee('the platform does not apply them yet')
            ->assertSee('href="'.url("/admin/console/{$path}").'"', false);

        $this->actingAs($root)->from("/admin/console/{$path}")->post("/admin/console/{$path}", $input)
            ->assertRedirect("/admin/console/{$path}")
            ->assertSessionHas('success');

        $settings = SystemPlatformSetting::firstOrFail();
        foreach ($expected as $field => $value) {
            $this->assertSame($value, $settings->{$field}, $field);
        }
        $this->assertTrue(SecurityAuditLog::where('action', $auditAction)->where('user_id', $root->id)->exists());
    }

    #[DataProvider('pages')]
    public function test_an_administrator_who_cannot_manage_settings_is_refused(string $path): void
    {
        $admin = User::create(['name' => 'Scoped Admin', 'email' => 'scoped@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        UserRole::create(['user_id' => $admin->id, 'role' => 'admin', 'is_active' => true, 'assigned_at' => now()]);
        AdminPermission::create(['user_id' => $admin->id, 'scope' => 'all', 'can_support_orders' => true]);
        $admin = $this->enrollTwoFactor($admin->fresh());

        $this->actingAs($admin)->get("/admin/console/{$path}")->assertForbidden();
        $this->actingAs($admin)->post("/admin/console/{$path}", [])->assertForbidden();
    }
}
