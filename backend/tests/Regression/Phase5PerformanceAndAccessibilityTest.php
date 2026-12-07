<?php

declare(strict_types=1);

namespace Tests\Regression;

use App\Models\User;
use Database\Seeders\CulturalCatalogSeeder;
use Database\Seeders\DemoAccountsSeeder;
use Database\Seeders\FishFryEventsSeeder;
use Database\Seeders\UsLocationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class Phase5PerformanceAndAccessibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_zero_unassociated_labels_exist_across_all_blade_views(): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(resource_path('views'), \FilesystemIterator::SKIP_DOTS)
        );

        $violations = [];
        foreach ($iterator as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $contents = (string) file_get_contents($file->getPathname());
            if (preg_match_all('/<label\b([^>]*)>([\s\S]*?)<\/label>/i', $contents, $matches, PREG_SET_ORDER)) {
                foreach ($matches as $match) {
                    $attrs = $match[1];
                    $inner = $match[2];
                    $hasFor = (bool) preg_match('/\bfor\s*=/i', $attrs);
                    $wrapsControl = (bool) preg_match('/<(input|select|textarea)\b|<x-(input|select|textarea|checkbox)\b/i', $inner);
                    if (! $hasFor && ! $wrapsControl) {
                        $violations[] = str_replace(resource_path('views'), '', $file->getPathname()).': '.trim(preg_replace('/\s+/', ' ', $match[0]));
                    }
                }
            }
        }

        $this->assertSame([], $violations, 'Every <label> must either declare for="..." or wrap a form control.');
    }

    public function test_critical_css_icon_button_matches_bundle_dimensions_without_swap_shift(): void
    {
        $critical = (string) file_get_contents(public_path('css/critical.css'));
        $buttonsModule = (string) file_get_contents(public_path('css/03-buttons-forms.css'));

        $this->assertLessThan(20 * 1024, strlen($critical), 'Inline critical CSS remains within the 20 KB head budget.');
        $this->assertMatchesRegularExpression('/\.eb-btn-icon[\s\S]{0,120}?width:\s*44px;\s*height:\s*44px;/', $critical);
        $this->assertMatchesRegularExpression('/\.eb-btn-icon[\s\S]{0,120}?width:\s*44px;\s*height:\s*44px;/', $buttonsModule);
    }

    public function test_coarse_pointer_touch_targets_meet_44px_minimum_in_app_and_admin_bundles(): void
    {
        $appBundle = (string) file_get_contents(public_path('css/bundle-app.min.css'));
        $adminBundle = (string) file_get_contents(public_path('css/bundle-admin.min.css'));

        $this->assertStringContainsString('@media (pointer:coarse)', str_replace(': ', ':', $appBundle));
        $this->assertMatchesRegularExpression('/@media\s*\(pointer:\s*coarse\)\s*\{[^}]*\.eb-btn-sm[^{]*\{[^}]*min-height:\s*44px/', $appBundle);
        $this->assertMatchesRegularExpression('/@media\s*\(pointer:\s*coarse\)\s*\{[\s\S]*?\.ac-btn-sm\{(?=[^}]*min-height:\s*44px)(?=[^}]*min-width:\s*44px)[^}]*\}/', $adminBundle);
    }

    public function test_admin_layout_defers_google_fonts_and_supports_escape_drawer_close(): void
    {
        $this->seed([UsLocationSeeder::class, FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
        $admin = User::where('email', 'admin@islandevents.example')->firstOrFail();

        $html = $this->actingAs($admin)
            ->get('/admin/host-applications')
            ->assertOk()
            ->getContent();

        $this->assertLessThan(strpos($html, 'data-csp-load="stylesheet.swap"'), strpos($html, 'js/csp-actions.js'));
        $this->assertStringContainsString('media="print" data-csp-load="stylesheet.swap"', $html);
        $this->assertStringContainsString("event.key === 'Escape'", $html);
    }

    public function test_select_filter_group_and_avatar_components_emit_accessible_and_intrinsic_markup(): void
    {
        $selectHtml = Blade::render('<x-select name="sort_order" label="Sort by" :options="[[\'value\' => \'date\', \'label\' => \'Date\']]" />');
        $this->assertStringContainsString('for="eb-select-sort-order"', $selectHtml);
        $this->assertStringContainsString('id="eb-select-sort-order"', $selectHtml);

        $filterHtml = Blade::render('<x-filter-group name="category" label="Category" :options="[[\'value\' => \'music\', \'label\' => \'Music\']]" />');
        $this->assertStringContainsString('role="group"', $filterHtml);
        $this->assertStringContainsString('aria-labelledby="eb-filter-label-category"', $filterHtml);
        $this->assertStringNotContainsString('<label class="eb-filter-label">', $filterHtml);

        $avatarHtml = Blade::render('<x-avatar name="Ada Lovelace" src="/icons/eventbite-app-64.png" size="lg" />');
        $this->assertStringContainsString('width="56"', $avatarHtml);
        $this->assertStringContainsString('height="56"', $avatarHtml);
    }

    public function test_menu_studio_and_country_picker_serve_responsive_optimized_pictures(): void
    {
        $this->seed([CulturalCatalogSeeder::class, FishFryEventsSeeder::class, DemoAccountsSeeder::class]);
        $host = User::where('email', 'host@islandevents.example')->firstOrFail();

        $studioHtml = $this->actingAs($host)
            ->get(route('events.menu-studio', 'evt-kingston-harbour-fry'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('/images/optimized/jerk_chicken-small.webp', $studioHtml);

        $createHtml = $this->actingAs($host)
            ->get(route('events.create'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Noto+Color+Emoji&display=swap" rel="stylesheet" media="print" data-csp-load="stylesheet.swap"', $createHtml);
        $this->assertStringContainsString('for="studio-menu-__I__-name"', $createHtml);
        $this->assertStringContainsString('id="studio-menu-__I__-name"', $createHtml);
    }
}
