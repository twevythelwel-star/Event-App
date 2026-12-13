<?php

namespace Tests\Feature;

use App\Models\ContentApproval;
use App\Models\Event;
use App\Models\EventMedia;
use App\Models\ImageSourceReference;
use App\Models\LibraryPhoto;
use App\Models\Organizer;
use App\Models\PublishingRecord;
use App\Models\SocialPost;
use App\Models\SocialPostImage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Content & image storage: provenance tracking on every image kind, historical source references,
 * and the social-post lifecycle (draft → pending → approved → scheduled → published/failed) with
 * approval records and per-channel publishing records.
 */
class ContentStorageTest extends TestCase
{
    use RefreshDatabase;

    private function organizer(): Organizer
    {
        return Organizer::create(['name' => 'Content Org', 'slug' => uniqid('org-')]);
    }

    private function event(Organizer $organizer): Event
    {
        return Event::allTenants()->create([
            'organizer_id' => $organizer->id,
            'slug' => uniqid('evt-'),
            'title' => 'Content Night',
            'date_str' => 'Saturday, November 28, 2026',
            'time_str' => '6:00 PM - 11:00 PM',
            'venue_name' => 'Pier',
            'venue_address' => 'Kingston',
            'organizer_name' => $organizer->name,
            'organizer_phone' => '+18765550000',
            'advance_order_deadline' => now()->addWeek(),
            'status' => 'published',
        ]);
    }

    public function test_event_media_and_flyer_track_image_provenance(): void
    {
        $organizer = $this->organizer();
        $event = $this->event($organizer);

        $media = EventMedia::create([
            'event_id' => $event->id,
            'media_type' => 'gallery',
            'original_path' => 'tenants/x/event-media/a.jpg',
            'mime_type' => 'image/jpeg', 'size_bytes' => 1000, 'width' => 1600, 'height' => 1000,
            'alt_text' => 'Crowd at the pier',
            'provenance' => 'ai_generated',
            'provenance_detail' => 'sd-cli / dreamshaper',
            'generation_meta' => ['model' => 'dreamshaper-8', 'prompt' => 'festival crowd'],
        ]);
        $this->assertSame('AI-generated artwork', $media->provenanceLabel());
        $this->assertSame('dreamshaper-8', $media->generation_meta['model']);

        $event->forceFill([
            'flyer_path' => 'tenants/x/flyers/a.jpg',
            'flyer_provenance' => 'historical_photo',
        ])->save();
        $this->assertSame('Historical photograph', $event->fresh()->flyerProvenanceLabel());
    }

    public function test_source_references_attach_to_media_library_photos_and_event_flyers(): void
    {
        $organizer = $this->organizer();
        $event = $this->event($organizer);
        $user = User::create(['name' => 'Admin', 'email' => uniqid('a').'@example.test', 'password' => bcrypt('p'), 'status' => 'active']);

        $media = EventMedia::create([
            'event_id' => $event->id, 'media_type' => 'cover', 'original_path' => 'p.jpg',
            'mime_type' => 'image/jpeg', 'size_bytes' => 1000, 'width' => 1600, 'height' => 1000,
            'alt_text' => 'Pier at dusk', 'provenance' => 'historical_photo',
        ]);
        $photo = LibraryPhoto::create([
            'subject' => 'concert', 'title' => 'Reggae night', 'alt_text' => 'Crowd', 'path' => 'p.jpg',
            'mime' => 'image/jpeg', 'width' => 1600, 'height' => 1000, 'size_bytes' => 100,
            'source' => 'historical_photo', 'licence' => 'CC BY-SA 4.0', 'model_release' => 'not_needed',
            'status' => 'approved', 'uploaded_by' => $user->id,
        ]);

        $ref1 = ImageSourceReference::create([
            'imageable_type' => EventMedia::class, 'imageable_id' => $media->id,
            'kind' => 'archive', 'title' => 'Kingston Gleaner photo archive', 'credit' => 'KGA', 'created_by' => $user->id,
        ]);
        $ref2 = ImageSourceReference::create([
            'imageable_type' => LibraryPhoto::class, 'imageable_id' => $photo->id,
            'kind' => 'museum', 'title' => 'Museum of Kingston exhibit', 'created_by' => $user->id,
        ]);
        $ref3 = ImageSourceReference::create([
            'imageable_type' => Event::class, 'imageable_id' => $event->id, 'image_role' => 'flyer',
            'kind' => 'organizer_archive', 'title' => 'Organizer\'s own photo collection', 'created_by' => $user->id,
        ]);

        $this->assertSame($media->id, $media->sourceReferences()->first()->imageable_id);
        $this->assertSame($photo->id, $photo->sourceReferences()->first()->imageable_id);
        $this->assertSame($event->id, $event->flyerSourceReferences()->first()->imageable_id);
        $this->assertSame('Archive', $ref1->kindLabel());
        // The photo's provenance maps onto the canonical categories.
        $this->assertSame('historical_photo', $photo->provenanceKey());
    }

    public function test_library_photo_legacy_sources_map_to_canonical_provenance(): void
    {
        $this->assertSame('ai_generated', (new LibraryPhoto(['source' => 'generated']))->provenanceKey());
        $this->assertSame('licensed_third_party', (new LibraryPhoto(['source' => 'licensed']))->provenanceKey());
        $this->assertSame('licensed_third_party', (new LibraryPhoto(['source' => 'commissioned']))->provenanceKey());
        $this->assertSame('organizer_supplied', (new LibraryPhoto(['source' => 'organizer_supplied']))->provenanceKey());
    }

    public function test_social_post_lifecycle_images_approvals_and_publishing_records(): void
    {
        $organizer = $this->organizer();
        $event = $this->event($organizer);
        $creator = User::create(['name' => 'Host', 'email' => uniqid('h').'@example.test', 'password' => bcrypt('p'), 'status' => 'active']);
        $reviewer = User::create(['name' => 'Reviewer', 'email' => uniqid('r').'@example.test', 'password' => bcrypt('p'), 'status' => 'active']);

        $post = SocialPost::create([
            'organizer_id' => $organizer->id,
            'event_id' => $event->id,
            'created_by' => $creator->id,
            'channel' => 'instagram',
            'caption' => 'Thank you for an amazing night!',
            'status' => 'pending_approval',
        ]);
        $this->assertSame('Pending approval', $post->statusLabel());
        $this->assertSame('Instagram', $post->channelLabel());
        $this->assertFalse($post->isPublishable());

        // Attach the event flyer and a gallery photo as post images.
        $media = EventMedia::create([
            'event_id' => $event->id, 'media_type' => 'gallery', 'original_path' => 'g.jpg',
            'mime_type' => 'image/jpeg', 'size_bytes' => 1000, 'width' => 1600, 'height' => 1000,
            'alt_text' => 'Crowd', 'provenance' => 'ai_generated',
        ]);
        SocialPostImage::create(['social_post_id' => $post->id, 'imageable_type' => Event::class, 'imageable_id' => $event->id, 'role' => 'primary']);
        SocialPostImage::create(['social_post_id' => $post->id, 'imageable_type' => EventMedia::class, 'imageable_id' => $media->id, 'role' => 'supporting']);
        $this->assertCount(2, $post->images()->get());
        $this->assertSame(Event::class, $post->images()->first()->imageable_type);

        // Approval decision recorded; post moves to approved.
        ContentApproval::create([
            'approvable_type' => SocialPost::class, 'approvable_id' => $post->id,
            'requested_by' => $creator->id, 'reviewed_by' => $reviewer->id,
            'decision' => 'approved', 'decided_at' => now(),
        ]);
        $post->forceFill(['status' => 'approved', 'approved_by' => $reviewer->id, 'approved_at' => now()])->save();
        $this->assertSame('Approved', $post->fresh()->approvals()->first()->decisionLabel());
        $this->assertTrue($post->fresh()->isPublishable());

        // Schedule, then record a failed publish attempt and a successful one.
        $post->forceFill(['status' => 'scheduled', 'scheduled_at' => now()->addDay()])->save();
        $this->assertFalse(SocialPost::dueForPublish()->whereKey($post->id)->exists(), 'scheduled future post is not due');
        PublishingRecord::create([
            'publishable_type' => SocialPost::class, 'publishable_id' => $post->id,
            'channel' => 'instagram', 'status' => 'failed', 'error' => 'No integration configured', 'attempted_at' => now(),
        ]);
        PublishingRecord::create([
            'publishable_type' => SocialPost::class, 'publishable_id' => $post->id,
            'channel' => 'instagram', 'status' => 'published', 'provider' => 'meta_graph',
            'provider_reference' => 'ig_123', 'completed_at' => now(),
        ]);
        $post->forceFill(['status' => 'published', 'published_at' => now(), 'provider' => 'meta_graph', 'provider_post_id' => 'ig_123'])->save();

        $this->assertSame('Published', $post->fresh()->statusLabel());
        $this->assertSame(2, $post->publications()->count());
        $this->assertSame('ig_123', $post->publications()->where('status', 'published')->first()->provider_reference);
        $this->assertSame($organizer->id, $organizer->socialPosts()->first()->id ? $post->organizer_id : null);
        $this->assertEquals($post->id, $event->socialPosts()->first()->id);
    }
}
