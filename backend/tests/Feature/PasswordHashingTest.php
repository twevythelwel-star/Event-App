<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Passwords are hashed with the configured hasher (config/hashing.php), never PHP's own default: in production that
 * is bcrypt at 12 rounds, and in the test suite 4 (phpunit.xml), which keeps seeding demo accounts fast.
 */
class PasswordHashingTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_accounts_are_hashed_with_the_configured_rounds(): void
    {
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);

        foreach (['attendee', 'host', 'admin'] as $who) {
            $password = User::where('email', "{$who}@islandevents.example")->value('password');

            $this->assertSame('2y', password_get_info($password)['algo']);
            $this->assertSame(4, password_get_info($password)['options']['cost']);
            $this->assertTrue(Hash::check(DemoAccountsSeeder::DEMO_PASSWORD, $password));
        }
    }

    public function test_a_changed_password_is_hashed_with_the_configured_rounds_and_the_old_one_stops_working(): void
    {
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
        $attendee = User::where('email', 'attendee@islandevents.example')->firstOrFail();

        $this->actingAs($attendee)->post('/settings/password', [
            'current_password' => DemoAccountsSeeder::DEMO_PASSWORD,
            'new_password' => 'harbour-lights-2027',
            'new_password_confirmation' => 'harbour-lights-2027',
        ])->assertSessionHasNoErrors();

        $stored = $attendee->fresh()->password;
        $this->assertSame(4, password_get_info($stored)['options']['cost']);
        $this->assertTrue(Hash::check('harbour-lights-2027', $stored));
        $this->assertFalse(Hash::check(DemoAccountsSeeder::DEMO_PASSWORD, $stored));
    }
}
