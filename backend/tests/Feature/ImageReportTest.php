<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\EventMedia;
use App\Models\ImageReport;
use App\Models\User;
use App\Models\UserRole;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Image reports and host approval: a reported image is hidden from everyone until an administrator
 * restores it or upholds the report; images attached for an event (not uploaded by the host) stay
 * private until the host approves them.
 */
class ImageReportTest extends TestCase
{
    use RefreshDatabase;

    private const EVENT = 'evt-kingston-harbour-fry';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['media.disk' => 'local']);
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
        Event::allTenants()->whereKey(self::EVENT)->update(['status' => 'published', 'flyer_path' => null]);
    }

    private function user(string $who): User
    {
        return User::where('email', "{$who}@islandevents.example")->firstOrFail();
    }

    private function event(): Event
    {
        return Event::allTenants()->whereKey(self::EVENT)->firstOrFail();
    }

    private function systemAdmin(): User
    {
        $user = User::create(['name' => 'Root Admin', 'email' => 'root@islandevents.example', 'password' => bcrypt('password'), 'status' => 'active', 'is_system_admin' => true]);
        UserRole::create(['user_id' => $user->id, 'role' => 'system_admin', 'is_active' => true, 'assigned_at' => now()]);

        return $user;
    }

    private function uploadGalleryPhoto(): EventMedia
    {
        $this->actingAs($this->user('host'))->post(route('events.photos.store', self::EVENT), [
            'photo' => UploadedFile::fake()->image('venue.jpg', 1200, 800), 'alt_text' => 'The pavilion at dusk',
        ])->assertSessionHasNoErrors();

        return EventMedia::where('event_id', self::EVENT)->where('media_type', 'gallery')->firstOrFail();
    }

    public function test_a_reported_photo_is_hidden_until_an_administrator_reviews_it(): void
    {
        $media = $this->uploadGalleryPhoto();
        $reporter = $this->user('attendee');
        $mediaUrl = '/api/v1/media/event-media/'.$media->id;

        // Guests cannot report; a signed-in user can, and the photo disappears for everyone else at once.
        auth()->logout();
        $this->post(route('events.images.report', self::EVENT), [
            'kind' => 'gallery', 'target_id' => $media->id, 'reason' => 'This photo is not from this event',
        ])->assertRedirect();
        $this->assertDatabaseMissing('image_reports', ['target_id' => $media->id]);

        $this->actingAs($reporter)->post(route('events.images.report', self::EVENT), [
            'kind' => 'gallery', 'target_id' => $media->id, 'reason' => 'This photo is not from this event',
        ])->assertRedirect()->assertSessionHas('status');

        $this->assertSame('hidden', $media->fresh()->moderation_status);
        $this->assertDatabaseHas('image_reports', ['event_id' => self::EVENT, 'kind' => 'gallery', 'target_id' => $media->id, 'status' => 'pending_review']);
        $this->assertDatabaseHas('security_audit_logs', ['action' => 'image_report_filed']);

        auth()->logout();
        $this->get($mediaUrl)->assertNotFound();
        $this->get(route('events.show', self::EVENT))->assertDontSee('event-media/'.$media->id, false);
        $this->assertCount(0, $this->event()->visibleGallery());

        // The same person cannot file the same report twice.
        $this->actingAs($reporter)->post(route('events.images.report', self::EVENT), [
            'kind' => 'gallery', 'target_id' => $media->id, 'reason' => 'Reporting it again',
        ])->assertSessionHas('error');

        // An administrator upholds the report: the photo stays hidden and the report is closed.
        $admin = $this->systemAdmin();
        $report = ImageReport::where('target_id', $media->id)->firstOrFail();
        $this->actingAs($admin)->get(route('admin.console.image-reports.index'))->assertOk()->assertSee('This photo is not from this event');
        $this->actingAs($admin)->post(route('admin.console.image-reports.resolve', $report), ['decision' => 'uphold', 'note' => 'Confirmed: wrong event'])
            ->assertRedirect()->assertSessionHas('success');
        $this->assertSame('upheld', $report->fresh()->status);
        auth()->logout();
        $this->get($mediaUrl)->assertNotFound();

        // A different user reports it again; restoring brings the photo back for everyone.
        $other = User::create(['name' => 'Second Fan', 'email' => 'second@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        $this->actingAs($other)->post(route('events.images.report', self::EVENT), [
            'kind' => 'gallery', 'target_id' => $media->id, 'reason' => 'Looks fine to me but flagging anyway',
        ])->assertSessionHas('status');
        $report2 = ImageReport::where('status', 'pending_review')->firstOrFail();
        $this->actingAs($admin)->post(route('admin.console.image-reports.resolve', $report2), ['decision' => 'restore'])
            ->assertSessionHas('success');

        $this->assertSame('restored', $report2->fresh()->status);
        $this->assertSame('approved', $media->fresh()->moderation_status);
        auth()->logout();
        $this->get($mediaUrl)->assertOk();
    }

    public function test_a_reported_flyer_is_hidden_from_guests_until_reviewed(): void
    {
        $this->actingAs($this->user('host'))->post(route('events.flyer.upload', self::EVENT), [
            'flyer' => UploadedFile::fake()->image('flyer.png', 1200, 800),
        ])->assertSessionHas('status');
        $event = $this->event();
        $this->assertTrue($event->hasFlyer());
        $flyerUrl = '/api/v1/media/events/'.self::EVENT.'/flyer';

        $this->actingAs($this->user('attendee'))->post(route('events.images.report', self::EVENT), [
            'kind' => 'flyer', 'reason' => 'The flyer advertises a different date',
        ])->assertSessionHas('status');

        $this->assertSame('hidden', $this->event()->flyer_moderation_status);
        $this->assertFalse($this->event()->hasFlyer(), 'The generated cover shows instead of the reported flyer.');
        auth()->logout();
        $this->get($flyerUrl)->assertNotFound();

        // An administrator restores it and the flyer is public again.
        $report = ImageReport::where('kind', 'flyer')->firstOrFail();
        $this->actingAs($this->systemAdmin())->post(route('admin.console.image-reports.resolve', $report), ['decision' => 'restore'])
            ->assertSessionHas('success');
        auth()->logout();
        $this->get($flyerUrl)->assertOk();
    }

    public function test_photos_attached_for_an_event_wait_for_the_host_to_approve_them(): void
    {
        $host = $this->user('host');
        // An image attached for the event (platform side) lands as pending: private until the host says yes.
        $this->actingAs($host)->post(route('events.photos.store', self::EVENT), [
            'photo' => UploadedFile::fake()->image('attached.jpg', 1200, 800), 'alt_text' => 'Attached artwork',
        ])->assertSessionHasNoErrors();
        $media = EventMedia::where('event_id', self::EVENT)->firstOrFail();
        $media->forceFill(['moderation_status' => 'pending'])->save();
        $mediaUrl = '/api/v1/media/event-media/'.$media->id;

        auth()->logout();
        $this->get($mediaUrl)->assertNotFound('Guests cannot see a photo awaiting approval.');
        $this->get(route('events.show', self::EVENT))->assertDontSee('Attached artwork');

        // The host sees it marked on their page and approves it.
        $this->actingAs($host)->get(route('events.edit', self::EVENT))
            ->assertSee('Awaiting your approval')->assertSee('Attached artwork');
        $this->actingAs($host)->post(route('events.photos.review', [self::EVENT, $media->id]), ['decision' => 'approve'])
            ->assertRedirect()->assertSessionHas('status');
        $this->assertSame('approved', $media->fresh()->moderation_status);
        auth()->logout();
        $this->get($mediaUrl)->assertOk();

        // Rejecting a pending photo deletes it and every stored file.
        $this->actingAs($host)->post(route('events.photos.store', self::EVENT), [
            'photo' => UploadedFile::fake()->image('second.jpg', 1200, 800), 'alt_text' => 'Second attached artwork',
        ])->assertSessionHasNoErrors();
        $second = EventMedia::where('event_id', self::EVENT)->where('media_type', 'gallery')->latest('created_at')->firstOrFail();
        $second->forceFill(['moderation_status' => 'pending'])->save();
        $this->actingAs($host)->post(route('events.photos.review', [self::EVENT, $second->id]), ['decision' => 'reject'])
            ->assertSessionHas('status');
        $this->assertDatabaseMissing('event_media', ['id' => $second->id]);

        // Another host cannot review photos on this event.
        $other = User::create(['name' => 'Other Host', 'email' => 'other@example.test', 'password' => bcrypt('password'), 'status' => 'active']);
        $this->actingAs($other)->post(route('events.photos.review', [self::EVENT, $media->id]), ['decision' => 'reject'])->assertNotFound();
    }

    public function test_a_pending_flyer_stays_private_until_the_host_approves_it(): void
    {
        $host = $this->user('host');
        $this->actingAs($host)->post(route('events.flyer.upload', self::EVENT), [
            'flyer' => UploadedFile::fake()->image('flyer.png', 1200, 800),
        ])->assertSessionHas('status');
        Event::allTenants()->whereKey(self::EVENT)->update(['flyer_moderation_status' => 'pending']);
        $flyerUrl = '/api/v1/media/events/'.self::EVENT.'/flyer';

        auth()->logout();
        $this->get($flyerUrl)->assertNotFound();
        $this->assertStringContainsString('flyer.svg', $this->event()->display_image_url, 'The generated cover shows while the flyer waits.');

        // The host previews and approves it from the edit page.
        $this->actingAs($host)->get(route('events.edit', self::EVENT))
            ->assertSee('A flyer was added for this event')->assertSee('Approve flyer');
        $this->actingAs($host)->post(route('events.flyer.review', self::EVENT), ['decision' => 'approve'])
            ->assertRedirect()->assertSessionHas('status');
        $this->assertTrue($this->event()->hasFlyer());
        auth()->logout();
        $this->get($flyerUrl)->assertOk();
    }
}
