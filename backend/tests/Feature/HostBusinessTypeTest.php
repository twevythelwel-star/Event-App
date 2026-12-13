<?php

namespace Tests\Feature;

use App\Enums\BusinessType;
use App\Models\HostApplication;
use App\Models\Organizer;
use App\Models\User;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HostBusinessTypeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
    }

    private function user(string $who): User
    {
        return User::where('email', "{$who}@islandevents.example")->firstOrFail();
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'organization_name' => 'Harbour View Cookhouse',
            'country' => 'US',
            'contact_phone' => '+1 876 555 0142',
            'business_type' => 'home_based_food',
        ], $overrides);
    }

    public function test_application_requires_one_of_the_six_business_types(): void
    {
        $attendee = $this->user('attendee');

        $this->actingAs($attendee)->postJson(route('host.apply.submit'), $this->payload(['business_type' => null]))
            ->assertUnprocessable()->assertJsonValidationErrors('business_type');
        $this->actingAs($attendee)->postJson(route('host.apply.submit'), $this->payload(['business_type' => 'food_truck']))
            ->assertUnprocessable()->assertJsonValidationErrors('business_type');
        $this->assertSame(0, HostApplication::where('user_id', $attendee->id)->count());

        $this->assertCount(6, BusinessType::cases());
    }

    public function test_business_type_is_stored_on_the_application_and_shown_to_reviewers(): void
    {
        $attendee = $this->user('attendee');

        $this->actingAs($attendee)->postJson(route('host.apply.submit'), $this->payload(['business_type' => 'pop_up_vendor']))
            ->assertCreated();

        $application = HostApplication::where('user_id', $attendee->id)->firstOrFail();
        $this->assertSame('pop_up_vendor', $application->business_type);
        $this->assertSame(BusinessType::POP_UP_VENDOR, $application->businessType());

        $this->actingAs($this->user('admin'))->get(route('admin.host-applications'))
            ->assertOk()->assertSee('Pop-up kitchen / vendor');
    }

    public function test_approval_carries_the_business_type_onto_the_organizer(): void
    {
        $attendee = $this->user('attendee');
        $admin = $this->user('admin');

        $this->actingAs($attendee)->postJson(route('host.apply.submit'), $this->payload(['business_type' => 'cultural_food_specialist']))
            ->assertCreated();
        $application = HostApplication::where('user_id', $attendee->id)->firstOrFail();

        $this->actingAs($admin)->post(route('admin.host-applications.approve', $application->id))->assertRedirect();

        $organizer = Organizer::where('name', 'Harbour View Cookhouse')->firstOrFail();
        $this->assertSame('cultural_food_specialist', $organizer->business_type);
        $this->assertSame(BusinessType::CULTURAL_FOOD_SPECIALIST, $organizer->businessType());
    }

    public function test_apply_form_offers_all_six_business_types(): void
    {
        $this->actingAs($this->user('attendee'))->get(route('host.apply'))
            ->assertOk()
            ->assertSee('name="business_type"', false)
            ->assertSee('Established restaurant')
            ->assertSee('Startup restaurant')
            ->assertSee('Home-based food business')
            ->assertSee('Pop-up kitchen / vendor')
            ->assertSee('Cultural food specialist')
            ->assertSee('Independent chef / caterer');
    }
}
