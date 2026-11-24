<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Light theme support: token stylesheet, no-flash bootstrap, persistence key,
 * toggle component markup and settings-page integration.
 */
class ThemeSupportTest extends TestCase
{
    use RefreshDatabase;

    public function test_light_theme_token_stylesheet_is_complete(): void
    {
        $css = file_get_contents(public_path('css/01-tokens-light.css'));
        $this->assertIsString($css);

        // Core palette tokens must be redefined for the light canvas.
        foreach ([
            '--color-background:', '--color-surface:', '--color-surface-elevated:',
            '--color-text-primary:', '--color-text-secondary:', '--color-text-muted:',
            '--color-accent:', '--color-accent-text:', '--color-border:',
            '--color-border-focus:', '--color-success-text:', '--color-warning-text:',
            '--color-error-text:', '--color-info-text:',
            '--gradient-canvas-ambient:', '--gradient-accent-3d:',
            '--shadow-card:', '--shadow-focus:',
        ] as $token) {
            $this->assertStringContainsString($token, $css, "Missing light token {$token}");
        }

        // OS-level preference fallback and explicit attribute activation.
        $this->assertStringContainsString('prefers-color-scheme: light', $css);
        $this->assertStringContainsString('html[data-theme="light"]', $css);
        $this->assertStringContainsString('html:not([data-theme])', $css);
    }

    public function test_theme_assets_exist_and_share_the_storage_key(): void
    {
        foreach (['css/theme-toggle.css', 'js/theme-toggle.js', 'css/01-tokens-light.css'] as $asset) {
            $this->assertFileExists(public_path($asset), "Missing theme asset {$asset}");
        }

        $js = file_get_contents(public_path('js/theme-toggle.js'));
        $this->assertStringContainsString("'eventbite-theme'", $js);
        $this->assertStringContainsString('localStorage', $js);
        $this->assertStringContainsString('prefers-color-scheme', $js);
        $this->assertStringContainsString('data-theme', $js);

        // The no-flash bootstrap must run before first paint in both layouts.
        foreach (['layouts/app.blade.php', 'layouts/admin.blade.php'] as $layout) {
            $blade = file_get_contents(resource_path('views/'.$layout));
            $this->assertStringContainsString('data-theme', $blade);
            $this->assertStringContainsString('prefers-color-scheme', $blade);
            $this->assertStringContainsString('js/theme-toggle.js', $blade);
        }
    }

    public function test_theme_toggle_component_renders_all_three_options(): void
    {
        $html = view('components.theme-toggle', ['variant' => 'segmented', 'label' => 'Color theme'])->render();

        $this->assertStringContainsString('data-theme-toggle', $html);
        $this->assertStringContainsString('role="radiogroup"', $html);
        foreach (['system', 'light', 'dark'] as $pref) {
            $this->assertStringContainsString('data-theme-option="'.$pref.'"', $html);
            $this->assertStringContainsString('data-theme-set="'.$pref.'"', $html);
        }

        $icon = view('components.theme-toggle', ['variant' => 'icon'])->render();
        $this->assertStringContainsString('data-theme-set="toggle"', $icon);
    }

    public function test_public_pages_ship_the_theme_bootstrap(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('data-theme', false)
            ->assertSee('theme-toggle.js', false)
            ->assertSee('eventbite-theme', false)
            ->assertSee('data-theme-toggle', false);
    }

    public function test_settings_page_offers_theme_choice(): void
    {
        $user = User::create([
            'name' => 'Theme User',
            'email' => 'theme-user@example.test',
            'password' => bcrypt('password'),
            'status' => 'active',
        ]);

        $this->actingAs($user)
            ->get('/settings')
            ->assertOk()
            ->assertSee('Appearance', false)
            ->assertSee('data-theme-option="light"', false)
            ->assertSee('data-theme-option="dark"', false)
            ->assertSee('data-theme-option="system"', false);
    }
}
