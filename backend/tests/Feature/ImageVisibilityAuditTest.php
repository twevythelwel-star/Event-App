<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Event;
use App\Models\Order;
use App\Models\Organizer;
use App\Models\User;
use App\Support\ResponsiveImage;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImageVisibilityAuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed([FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
    }

    public function test_responsive_image_preserves_object_fit_when_caller_passes_custom_style(): void
    {
        $image = new ResponsiveImage(
            src: '/images/event-placeholder.svg',
            width: 1200,
            height: 750,
            alt: 'Generated event artwork',
            focalX: 40,
            focalY: 30,
            generated: true,
        );

        $containHtml = Blade::render(
            '<x-responsive-image :image="$image" fit="contain" style="background: transparent; filter: drop-shadow(0 18px 40px rgba(0,0,0,.5));" />',
            ['image' => $image]
        );
        $this->assertStringContainsString('object-fit: contain', $containHtml);
        $this->assertStringContainsString('background: transparent', $containHtml);

        $coverHtml = Blade::render(
            '<x-responsive-image :image="$image" fit="cover" style="object-position: 50% 35%" />',
            ['image' => $image]
        );
        $this->assertStringContainsString('object-fit: cover', $coverHtml);
        $this->assertStringContainsString('object-position: 50% 35%', $coverHtml);
    }

    public function test_media_controller_falls_back_to_webp_or_original_when_variant_file_is_missing(): void
    {
        $host = User::where('email', 'host@islandevents.example')->firstOrFail();
        $event = Event::allTenants()->where('id', 'evt-kingston-harbour-fry')->firstOrFail();
        $event->update(['status' => 'published']);

        $this->actingAs($host)->post('/api/v1/host/events/'.$event->id.'/flyer', [
            'flyer' => UploadedFile::fake()->image('flyer.jpg', 1200, 800),
        ], ['Accept' => 'application/json'])->assertOk();

        $event->refresh();
        $variants = $event->flyer_variants;
        $variants['large']['avif'] = 'tenants/missing/nonexistent-large.avif';
        $event->forceFill(['flyer_variants' => $variants])->save();

        auth()->logout();
        $response = $this->get('/api/v1/media/events/'.$event->id.'/flyer?variant=large&format=avif&v=test');
        $response->assertOk();
        $this->assertTrue(
            str_starts_with((string) $response->headers->get('Content-Type'), 'image/'),
            'Missing AVIF variant must fall back to an existing image file instead of returning 404.'
        );
    }

    public function test_css_bundles_never_hide_skeleton_images_or_collapse_picture_wrappers(): void
    {
        $critical = (string) file_get_contents(public_path('css/critical.css'));
        $bundleApp = (string) file_get_contents(public_path('css/bundle-app.min.css'));
        $components = (string) file_get_contents(public_path('css/06-components.css'));

        $this->assertStringContainsString('.eb-picture', $critical);
        $this->assertStringContainsString('.eb-picture{display:contents}', $bundleApp);
        $this->assertStringNotContainsString('.eb-skeleton img { opacity: 0; }', $components);
        $this->assertStringNotContainsString('.eb-skeleton img{opacity:0}', $bundleApp);
        $this->assertStringNotContainsString('.eb-hero-art{position:relative;min-height:280px;display:none}', $bundleApp);
    }

    public function test_every_rendered_image_and_srcset_across_core_pages_has_a_valid_resolvable_source(): void
    {
        $event = Event::allTenants()->where('status', 'published')->firstOrFail();
        $organizer = Organizer::whereNotNull('slug')->first();
        $attendee = User::where('email', 'attendee@islandevents.example')->firstOrFail();

        $guestPages = array_filter([
            '/',
            '/events',
            '/explore',
            '/food-experience',
            '/events/'.$event->id,
            $organizer ? '/organizers/'.$organizer->slug : null,
            '/login',
        ]);

        $discoveredUrls = [];
        foreach ($guestPages as $uri) {
            $html = $this->get($uri)->assertOk()->getContent();
            $this->collectAndValidateImageMarkup((string) $html, $uri, $discoveredUrls);
        }

        $order = Order::where('user_id', $attendee->id)->first();
        $authPages = array_filter([
            '/my-tickets',
            '/wallet',
            '/events/'.$event->id.'/order/tickets',
            '/events/'.$event->id.'/order/food',
            $order ? '/tickets/'.$order->id : null,
        ]);

        foreach ($authPages as $uri) {
            $html = $this->actingAs($attendee)->get($uri)->assertOk()->getContent();
            $this->collectAndValidateImageMarkup((string) $html, $uri, $discoveredUrls);
        }

        $this->assertNotEmpty($discoveredUrls);

        auth()->logout();
        foreach (array_keys($discoveredUrls) as $url) {
            if (str_starts_with($url, 'data:image/')) {
                continue;
            }
            $path = (string) parse_url($url, PHP_URL_PATH);
            $query = (string) parse_url($url, PHP_URL_QUERY);
            $relative = $path.($query !== '' ? '?'.$query : '');

            $diskFile = public_path(ltrim($path, '/'));
            if (is_file($diskFile)) {
                $this->assertGreaterThan(0, filesize($diskFile), "Public image {$path} must not be empty.");

                continue;
            }

            $res = $this->get($relative);
            $this->assertSame(200, $res->getStatusCode(), "Expected HTTP 200 for image URL [{$relative}] (from [{$url}]), got {$res->getStatusCode()}.");
            $this->assertStringStartsWith('image/', (string) $res->headers->get('Content-Type'), "Image route {$relative} must return an image Content-Type.");
        }
    }

    /**
     * @param  array<string, bool>  $discoveredUrls
     */
    private function collectAndValidateImageMarkup(string $html, string $uri, array &$discoveredUrls): void
    {
        if (preg_match_all('/<img\b[^>]*>/i', $html, $imgTags)) {
            foreach ($imgTags[0] as $tag) {
                $this->assertMatchesRegularExpression('/\bsrc=(["\'])(.+?)\1/i', $tag, "Every <img> on {$uri} must have a non-empty src attribute: {$tag}");
                if (preg_match('/\bsrc=(["\'])(.+?)\1/i', $tag, $m)) {
                    $discoveredUrls[html_entity_decode($m[2], ENT_QUOTES)] = true;
                }
                if (preg_match('/\bsrcset=(["\'])(.+?)\1/i', $tag, $m)) {
                    foreach (explode(',', html_entity_decode($m[2], ENT_QUOTES)) as $entry) {
                        $candidate = trim(explode(' ', trim($entry))[0]);
                        if ($candidate !== '') {
                            $discoveredUrls[$candidate] = true;
                        }
                    }
                }
            }
        }

        if (preg_match_all('/<source\b[^>]*\bsrcset=(["\'])(.+?)\1/i', $html, $sources)) {
            foreach ($sources[2] as $srcset) {
                foreach (explode(',', html_entity_decode($srcset, ENT_QUOTES)) as $entry) {
                    $candidate = trim(explode(' ', trim($entry))[0]);
                    if ($candidate !== '') {
                        $discoveredUrls[$candidate] = true;
                    }
                }
            }
        }
    }
}
