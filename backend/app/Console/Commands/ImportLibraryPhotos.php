<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\PhotoLibrary;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;

/**
 * Bulk-import generated photographs into the event photo library.
 *
 * Drop the generator's output into a folder — one image per file, named after the subject key
 * (e.g. `venue_rooftop-01.jpg`, `reggae_concert_02.png`) or described in a manifest.json beside
 * them — then run this command. Every file lands as `pending_review` with source `generated`, so
 * the usual two-person review in Admin -> Photo Library still decides what anyone sees.
 *
 * manifest.json (optional), keyed by file name:
 *   {"venue_rooftop-01.jpg": {"subject": "venue_rooftop", "title": "Rooftop party, golden hour",
 *     "alt_text": "Guests mingling on a string-lit rooftop terrace at sunset",
 *     "focal_x": 50, "focal_y": 40, "identifiable_people": true, "model_release": "not_needed"}}
 */
class ImportLibraryPhotos extends Command
{
    protected $signature = 'photos:import
        {directory : Folder containing the generated images}
        {--user= : User id or email recorded as the uploader (default: first system administrator)}
        {--manifest= : Path to manifest.json (default: <directory>/manifest.json)}';

    protected $description = 'Import a folder of generated event photos into the photo library as pending review';

    private const EXTS = ['jpg', 'jpeg', 'png', 'webp'];

    public function handle(PhotoLibrary $library): int
    {
        $dir = base_path($this->argument('directory'));
        if (! is_dir($dir)) {
            $this->error("Not a directory: {$dir}");

            return self::FAILURE;
        }

        $user = $this->resolveUser();
        if (! $user) {
            $this->error('No user to record as uploader. Pass --user=<id or email> or create an administrator first.');

            return self::FAILURE;
        }

        $manifest = $this->loadManifest($dir);
        $importedHashes = $this->loadLedger($dir);
        $subjects = PhotoLibrary::subjects();
        // Longest keys first so venue_festival_grounds wins over a shorter prefix.
        $keys = array_keys($subjects);
        usort($keys, fn ($a, $b) => strlen($b) <=> strlen($a));

        $files = collect(File::files($dir))
            ->filter(fn ($f) => in_array(strtolower($f->getExtension()), self::EXTS, true))
            ->sortBy(fn ($f) => $f->getFilename())
            ->values();

        if ($files->isEmpty()) {
            $this->warn('No .jpg/.jpeg/.png/.webp files found.');

            return self::FAILURE;
        }

        $imported = 0;
        $skipped = 0;
        $perSubject = [];

        foreach ($files as $file) {
            $name = $file->getFilename();
            $hash = (string) hash_file('sha256', $file->getPathname());
            if (isset($importedHashes[$hash])) {
                $this->line("Skipped {$name}: already imported as {$importedHashes[$hash]}.");
                $skipped++;

                continue;
            }
            $meta = is_array($manifest[$name] ?? null) ? $manifest[$name] : [];

            $subject = $this->subjectFor($meta['subject'] ?? null, pathinfo($name, PATHINFO_FILENAME), $keys, $subjects);
            if ($subject === null) {
                $this->warn("Skipped {$name}: no subject. Name it <subject-key>-01.jpg or add it to manifest.json.");
                $skipped++;

                continue;
            }

            $label = $subjects[$subject]['label'];
            try {
                $photo = $library->store(
                    new UploadedFile($file->getPathname(), $name, $this->mimeFor($name), null, true),
                    [
                        'subject' => $subject,
                        'title' => $meta['title'] ?? "{$label} ".($perSubject[$subject] = ($perSubject[$subject] ?? 0) + 1),
                        'alt_text' => $meta['alt_text'] ?? "Illustrative photo of {$label} for an event listing",
                        'focal_x' => $meta['focal_x'] ?? 50,
                        'focal_y' => $meta['focal_y'] ?? 50,
                        'source' => 'generated',
                        'source_detail' => $meta['source_detail'] ?? 'Local AI image generation (EventBite photo-library brief)',
                        'source_url' => $meta['source_url'] ?? null,
                        'licence' => $meta['licence'] ?? 'Generated image — commercial use covered by the generator licence',
                        'licence_url' => $meta['licence_url'] ?? null,
                        'identifiable_people' => $meta['identifiable_people'] ?? true,
                        'model_release' => $meta['model_release'] ?? 'not_needed',
                    ],
                    $user->id,
                );
                $imported++;
                $importedHashes[$hash] = $name;
                $this->line("Imported {$name} -> {$subject} (photo #{$photo->id}, pending review)");
            } catch (\Throwable $e) {
                $this->warn("Skipped {$name}: {$e->getMessage()}");
                $skipped++;
            }
        }

        $this->saveLedger($dir, $importedHashes);
        $this->info("Done: {$imported} imported, {$skipped} skipped. Review them under Admin -> Photo Library.");

        return $imported > 0 ? self::SUCCESS : self::FAILURE;
    }

    /** sha256 => file name of everything this folder has already imported, so re-runs never duplicate. */
    private function loadLedger(string $dir): array
    {
        $path = $dir.DIRECTORY_SEPARATOR.'.imported.json';
        $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /** @param array<string, string> $ledger */
    private function saveLedger(string $dir, array $ledger): void
    {
        if ($ledger === []) {
            return;
        }
        file_put_contents($dir.DIRECTORY_SEPARATOR.'.imported.json', json_encode($ledger, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    private function resolveUser(): ?User
    {
        $ref = $this->option('user');
        if ($ref) {
            return User::where('id', $ref)->orWhere('email', strtolower((string) $ref))->first();
        }

        return User::where('is_system_admin', true)->orderBy('id')->first()
            ?? User::orderBy('id')->first();
    }

    /** @return array<string, array> manifest entries keyed by file name */
    private function loadManifest(string $dir): array
    {
        $path = $this->option('manifest') ?: $dir.DIRECTORY_SEPARATOR.'manifest.json';
        if (! is_file($path)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    /** @param list<string> $keys subject keys, longest first @param array<string, array> $subjects */
    private function subjectFor(?string $explicit, string $base, array $keys, array $subjects): ?string
    {
        if ($explicit !== null && PhotoLibrary::isSubject($explicit)) {
            return $explicit;
        }
        $base = strtolower($base);
        foreach ($keys as $key) {
            if ($base === $key || str_starts_with($base, $key.'-') || str_starts_with($base, $key.'_')) {
                return $key;
            }
        }

        return null;
    }

    private function mimeFor(string $name): string
    {
        return match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };
    }
}
