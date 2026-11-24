<?php

namespace Tests\Feature;

use App\Models\LibraryPhoto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class LibraryPhotoImportTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = 'storage/app/library-import-test';
        File::ensureDirectoryExists(base_path($this->dir));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(base_path($this->dir));
        parent::tearDown();
    }

    private function makeImage(string $name, int $w = 1600, int $h = 1000): void
    {
        $img = imagecreatetruecolor($w, $h);
        // Vary the fill per filename: identical files hash the same and the importer dedupes them.
        $seed = crc32($name);
        imagefill($img, 0, 0, imagecolorallocate($img, 20 + ($seed % 60), 40 + (($seed >> 8) % 60), 80 + (($seed >> 16) % 60)));
        $path = base_path($this->dir.'/'.$name);
        str_ends_with($name, '.png') ? imagepng($img, $path) : imagejpeg($img, $path, 90);
        imagedestroy($img);
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'Root Admin', 'email' => 'root@example.test',
            'password' => bcrypt('password'), 'status' => 'active', 'is_system_admin' => true,
        ]);
    }

    public function test_imports_generated_photos_as_pending_review(): void
    {
        $admin = $this->admin();
        $this->makeImage('venue_rooftop-01.png');
        $this->makeImage('venue_rooftop-02.png');
        $this->makeImage('reggae_concert_01.png');
        $this->makeImage('unrelated-name.png'); // no subject prefix -> skipped

        $this->artisan('photos:import', ['directory' => $this->dir, '--user' => (string) $admin->id])
            ->expectsOutputToContain('3 imported')
            ->assertExitCode(0);

        $this->assertSame(3, LibraryPhoto::count());
        $rooftop = LibraryPhoto::where('subject', 'venue_rooftop')->get();
        $this->assertCount(2, $rooftop);
        foreach ($rooftop as $photo) {
            $this->assertSame('pending_review', $photo->status);
            $this->assertSame('generated', $photo->source);
            $this->assertSame($admin->id, $photo->uploaded_by);
            $this->assertNotNull($photo->variants);
        }
        $this->assertSame('reggae_concert', LibraryPhoto::firstWhere('subject', 'reggae_concert')->subject);
    }

    public function test_manifest_overrides_subject_title_and_alt_text(): void
    {
        $admin = $this->admin();
        $this->makeImage('img001.png');
        file_put_contents(base_path($this->dir.'/manifest.json'), json_encode([
            'img001.png' => [
                'subject' => 'venue_beach',
                'title' => 'Beach fish fry setup at dusk',
                'alt_text' => 'Food tables and string lights on a beach at dusk',
                'focal_x' => 30,
                'focal_y' => 60,
            ],
        ]));

        $this->artisan('photos:import', ['directory' => $this->dir])
            ->assertExitCode(0);

        $photo = LibraryPhoto::sole();
        $this->assertSame('venue_beach', $photo->subject);
        $this->assertSame('Beach fish fry setup at dusk', $photo->title);
        $this->assertSame('Food tables and string lights on a beach at dusk', $photo->alt_text);
        $this->assertSame(30, $photo->focal_x);
        $this->assertSame(60, $photo->focal_y);
        $this->assertSame($admin->id, $photo->uploaded_by); // default: first system admin
    }

    public function test_fails_when_no_images_or_no_user(): void
    {
        $this->artisan('photos:import', ['directory' => $this->dir])
            ->assertExitCode(1);

        $this->makeImage('venue_park-01.png');
        $this->artisan('photos:import', ['directory' => $this->dir])
            ->expectsOutputToContain('No user to record as uploader')
            ->assertExitCode(1);
    }
}
