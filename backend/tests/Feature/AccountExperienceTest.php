<?php

namespace Tests\Feature;

use App\Models\SupportRequest;
use App\Models\User;
use App\Services\AccountSettingsService;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The standardized account experience: profile photo, notification preferences,
 * session revocation and self-service account closure — plus the role boundaries
 * that keep administrators from using the attendee closure path.
 */
class AccountExperienceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
    }

    private function user(string $email): User
    {
        return User::where('email', $email)->firstOrFail();
    }

    public function test_settings_page_shows_every_account_section(): void
    {
        $this->actingAs($this->user('attendee@islandevents.example'))
            ->get('/settings')
            ->assertOk()
            ->assertSee('id="profile"', false)
            ->assertSee('id="security"', false)
            ->assertSee('id="notifications"', false)
            ->assertSee('id="payments"', false)
            ->assertSee('id="activity"', false)
            ->assertSee('id="privacy"', false)
            ->assertSee('Payment methods')
            ->assertSee('Close account');
    }

    public function test_profile_photo_url_is_saved_and_returned(): void
    {
        $user = $this->user('attendee@islandevents.example');

        $this->actingAs($user)->post('/settings/profile', [
            'name' => $user->name,
            'email' => $user->email,
            'avatar_url' => 'https://cdn.example.com/me.png',
        ])->assertRedirect();

        $this->assertSame('https://cdn.example.com/me.png', $user->fresh()->avatar_url);
    }

    public function test_invalid_photo_url_is_rejected(): void
    {
        $user = $this->user('attendee@islandevents.example');

        $this->actingAs($user)->post('/settings/profile', [
            'name' => $user->name,
            'email' => $user->email,
            'avatar_url' => 'javascript:alert(1)',
        ])->assertSessionHasErrors('avatar_url');
    }

    public function test_notification_preferences_persist_and_marketing_is_opt_in(): void
    {
        $user = $this->user('attendee@islandevents.example');

        // Defaults: service messages on, marketing off.
        $this->assertTrue(AccountSettingsService::wantsNotification($user, 'order_updates'));
        $this->assertFalse(AccountSettingsService::wantsNotification($user, 'marketing'));

        $this->actingAs($user)->post('/settings/notifications', [
            'notifications' => [
                'event_reminders' => '1',
                'waitlist_alerts' => '0',
                'marketing' => '1',
                'order_updates' => '0', // forged attempt — locked categories cannot be disabled
            ],
        ])->assertRedirect();

        $this->assertTrue(AccountSettingsService::wantsNotification($user->fresh(), 'event_reminders'));
        $this->assertFalse(AccountSettingsService::wantsNotification($user->fresh(), 'waitlist_alerts'));
        $this->assertTrue(AccountSettingsService::wantsNotification($user->fresh(), 'marketing'));
        $this->assertTrue(AccountSettingsService::wantsNotification($user->fresh(), 'order_updates'));

        // Preferences are stored per-user and audited.
        $this->assertDatabaseHas('account_settings', [
            'user_id' => $user->id, 'category' => 'notifications', 'setting_key' => 'marketing', 'setting_value' => '1',
        ]);
        $this->assertDatabaseHas('security_audit_logs', ['action' => 'notification_preferences_updated', 'user_id' => $user->id]);
    }

    public function test_reminder_preference_is_suppressed_when_disabled(): void
    {
        $user = $this->user('attendee@islandevents.example');
        AccountSettingsService::saveNotificationPreferences($user, ['event_reminders' => '0']);

        $this->assertFalse(AccountSettingsService::wantsNotification($user->fresh(), 'event_reminders'));

        AccountSettingsService::saveNotificationPreferences($user, ['event_reminders' => '1']);
        $this->assertTrue(AccountSettingsService::wantsNotification($user->fresh(), 'event_reminders'));
    }

    public function test_revoke_other_sessions_endpoint_responds(): void
    {
        $this->actingAs($this->user('attendee@islandevents.example'))
            ->post('/settings/sessions/revoke-others')
            ->assertRedirect();

        $this->assertDatabaseHas('security_audit_logs', ['action' => 'sessions_revoked']);
    }

    public function test_account_closure_requires_exact_confirmation(): void
    {
        $user = $this->user('attendee@islandevents.example');

        $this->actingAs($user)->post('/settings/deactivate', ['confirm' => 'yes'])
            ->assertSessionHasErrors('account');
        $this->assertSame('active', $user->fresh()->status);
    }

    public function test_attendee_can_close_their_own_account(): void
    {
        $user = $this->user('attendee@islandevents.example');

        $this->actingAs($user)->post('/settings/deactivate', ['confirm' => 'DELETE'])
            ->assertRedirect(route('login'));

        $this->assertTrue($user->fresh()->isDeactivated());
        $this->assertDatabaseHas('security_audit_logs', ['action' => 'account_deactivated', 'user_id' => $user->id]);
    }

    public function test_administrator_cannot_self_close_via_attendee_path(): void
    {
        $admin = $this->user('admin@islandevents.example');

        $this->actingAs($admin)->post('/settings/deactivate', ['confirm' => 'DELETE'])
            ->assertSessionHasErrors('account');

        $this->assertSame('active', $admin->fresh()->status);
    }

    public function test_guests_are_redirected_from_settings(): void
    {
        $this->get('/settings')->assertRedirect();
    }

    public function test_avatar_upload_stores_image_and_updates_profile(): void
    {
        Storage::fake('public');
        $user = $this->user('attendee@islandevents.example');

        $this->actingAs($user)->post('/settings/avatar', [
            'avatar' => UploadedFile::fake()->image('me.png', 800, 800),
        ])->assertRedirect();

        $user->refresh();
        $this->assertNotNull($user->avatar_url);
        $this->assertStringContainsString('/storage/avatars/', $user->avatar_url);
        Storage::disk('public')->assertExists('avatars/'.$user->id.'/'.basename(parse_url($user->avatar_url, PHP_URL_PATH)));
        $this->assertDatabaseHas('security_audit_logs', ['action' => 'avatar_updated', 'user_id' => $user->id]);
    }

    public function test_avatar_upload_rejects_non_images(): void
    {
        Storage::fake('public');
        $user = $this->user('attendee@islandevents.example');

        $this->actingAs($user)->post('/settings/avatar', [
            'avatar' => UploadedFile::fake()->create('evil.php', 10, 'application/x-php'),
        ])->assertSessionHasErrors('avatar');

        $this->assertNull($user->fresh()->avatar_url);
    }

    public function test_avatar_removal_clears_url_and_file(): void
    {
        Storage::fake('public');
        $user = $this->user('attendee@islandevents.example');

        $this->actingAs($user)->post('/settings/avatar', [
            'avatar' => UploadedFile::fake()->image('me.jpg', 400, 400),
        ]);
        $path = 'avatars/'.$user->id.'/'.basename(parse_url($user->fresh()->avatar_url, PHP_URL_PATH));
        Storage::disk('public')->assertExists($path);

        $this->actingAs($user)->delete('/settings/avatar')->assertRedirect();
        $this->assertNull($user->fresh()->avatar_url);
        Storage::disk('public')->assertMissing($path);
    }

    public function test_support_request_is_stored_and_audited(): void
    {
        $user = $this->user('attendee@islandevents.example');

        $this->actingAs($user)->post('/settings/support', [
            'category' => 'billing',
            'subject' => 'Charged twice for fish fry',
            'message' => 'I see two pending charges on my card for the same order.',
        ])->assertRedirect();

        $this->assertDatabaseHas('support_requests', [
            'user_id' => $user->id, 'category' => 'billing', 'status' => 'open',
            'subject' => 'Charged twice for fish fry',
        ]);
        $this->assertDatabaseHas('security_audit_logs', ['action' => 'support_request_submitted', 'user_id' => $user->id]);
    }

    public function test_support_request_validation_requires_real_content(): void
    {
        $user = $this->user('attendee@islandevents.example');

        $this->actingAs($user)->post('/settings/support', [
            'category' => 'not-a-category',
            'subject' => 'hi',
            'message' => 'short',
        ])->assertSessionHasErrors(['category', 'subject', 'message']);
    }

    public function test_account_data_export_returns_json_of_own_records(): void
    {
        $user = $this->user('attendee@islandevents.example');

        $response = $this->actingAs($user)->getJson('/settings/export');
        $response->assertOk()
            ->assertJsonStructure(['exported_at', 'account' => ['name', 'email'], 'orders', 'settings', 'notification_preferences', 'support_requests', 'security_events']);
        $this->assertSame($user->email, $response->json('account.email'));
        $this->assertDatabaseHas('security_audit_logs', ['action' => 'account_data_exported', 'user_id' => $user->id]);
    }

    public function test_admin_can_view_and_respond_to_support_requests(): void
    {
        $user = $this->user('attendee@islandevents.example');
        $admin = $this->user('admin@islandevents.example');

        $this->actingAs($user)->post('/settings/support', [
            'category' => 'account', 'subject' => 'Cannot sign in', 'message' => 'Password reset emails never arrive.',
        ]);
        $request = SupportRequest::where('user_id', $user->id)->firstOrFail();

        $this->actingAs($admin)->get('/admin/console/support')->assertOk()->assertSee('Cannot sign in');
        $this->actingAs($admin)->post("/admin/console/support/{$request->id}", [
            'status' => 'resolved', 'admin_response' => 'Please try again — reset emails can take a few minutes.',
        ])->assertRedirect();

        $request->refresh();
        $this->assertSame('resolved', $request->status);
        $this->assertSame($admin->id, $request->responded_by);
        $this->assertNotNull($request->admin_response);
    }

    public function test_non_admin_cannot_open_support_inbox(): void
    {
        $this->actingAs($this->user('attendee@islandevents.example'))
            ->get('/admin/console/support')->assertForbidden();
    }
}
