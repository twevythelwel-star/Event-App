<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\LibraryPhoto;
use App\Services\Discovery\HomeSections;
use App\Services\PhotoLibrary;
use App\Support\ResponsiveImage;
use App\Support\VisualAssets;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * @deprecated The separate mobile view tree is gone. These discovery pages now render the unified,
 *             responsive views in resources/views/pages/ for every device — no User-Agent detection.
 *             Kept only to serve the canonical /explore and /food-experience routes.
 */
class MobileController extends Controller
{
    /**
     * Category cards on /mobile/explore. Each card shows, in order of preference: an approved photo from the
     * event photography library (PhotoLibrary, labelled "Illustrative photo"), or the matching original artwork
     * from the visual asset library (VisualAssets::heroFor). No stock-photo URLs are hard-coded here.
     */
    public function explore(): View
    {
        $library = app(PhotoLibrary::class);
        $categories = [
            ['name' => 'Live Music & Dancing', 'icon' => '🎵',
                'subjects' => ['live_band', 'music_festival', 'dj_set', 'outdoor_concert']],
            ['name' => 'Food Festivals', 'icon' => '🍽️',
                'subjects' => ['caribbean_food_festival', 'international_food_festival', 'food_vendor_gathering']],
            ['name' => 'Cultural Celebrations', 'icon' => '🎭',
                'subjects' => ['cultural_celebration', 'cultural_heritage']],
            ['name' => 'Family & Community', 'icon' => '👨‍👩‍👧‍👦',
                'subjects' => ['family_festival', 'community_gathering', 'family_entertainment_day']],
            ['name' => 'Nightlife', 'icon' => '🎉',
                'subjects' => ['nightlife', 'rooftop_party']],
            ['name' => 'Weddings & Private', 'icon' => '💒',
                'subjects' => ['wedding', 'private_party', 'formal_dinner']],
            ['name' => 'Sports & Outdoor', 'icon' => '⚽',
                'subjects' => ['sports_outdoor', 'outdoor_cookout', 'outdoor_picnic']],
            ['name' => 'Markets & Lifestyle', 'icon' => '🛍️',
                'subjects' => ['street_food_market', 'food_vendor_gathering', 'community_gathering']],
        ];

        foreach ($categories as &$category) {
            $category['image'] = $this->categoryImage($library, $category['name'], $category['subjects']);
            unset($category['subjects']);
        }
        unset($category);

        return view('pages.explore', compact('categories'));
    }

    /**
     * The food & experience page: upcoming events that actually sell food, and imagery from the photo library
     * (or the cuisine artwork) — never hot-linked stock photos.
     */
    public function foodExperience(): View
    {
        // upcoming() returns the events themselves; there is no 'events' key on it.
        $events = HomeSections::upcoming()
            ->filter(fn (Event $event) => $event->menuItems->isNotEmpty())
            ->take(4)
            ->values();

        $library = app(PhotoLibrary::class);
        $foodSubjects = ['caribbean_food_festival', 'international_food_festival', 'food_vendor_gathering',
            'street_food_market', 'outdoor_cookout', 'jamaican_fish_fry'];

        $heroImage = $this->firstLibraryImage($library, $foodSubjects)
            ?? $this->artworkImage('food festival', 'Food festival');

        // Four tiles: distinct approved library photos first, padded with cuisine artwork so the grid is never empty.
        $foodImages = $this->libraryImages($library, $foodSubjects, 4);
        $cuisineArt = ['caribbean', 'latin-american', 'asian', 'american', 'mediterranean', 'plant-based', 'desserts-drinks', 'african'];
        for ($i = 0; $foodImages->count() < 4 && isset($cuisineArt[$i]); $i++) {
            $art = VisualAssets::cuisine($cuisineArt[$i]);
            if ($art !== null) {
                $foodImages->push(new ResponsiveImage($art['url'], alt: $art['alt']));
            }
        }

        return view('pages.food-experience', compact('events', 'heroImage', 'foodImages'));
    }

    /** The first approved library photo among the subjects, as a responsive image, or null. */
    private function firstLibraryImage(PhotoLibrary $library, array $subjects): ?ResponsiveImage
    {
        $photo = $this->firstLibraryPhoto($library, $subjects);

        return $photo ? ResponsiveImage::forLibraryPhoto($photo) : null;
    }

    /** @return Collection<int, ResponsiveImage> up to $limit distinct approved library photos of the subjects, as responsive images */
    private function libraryImages(PhotoLibrary $library, array $subjects, int $limit): Collection
    {
        $photos = $this->libraryPhotos($library, $subjects);

        return $photos->take($limit)->map(fn (LibraryPhoto $photo) => ResponsiveImage::forLibraryPhoto($photo))->values();
    }

    /** @return Collection<int, LibraryPhoto> one approved photo per subject, de-duplicated, in subject order */
    private function libraryPhotos(PhotoLibrary $library, array $subjects): Collection
    {
        $seen = [];
        $photos = collect();
        foreach ($subjects as $subject) {
            $photo = $library->forSubject($subject)->first();
            if ($photo !== null && ! isset($seen[$photo->id])) {
                $seen[$photo->id] = true;
                $photos->push($photo);
            }
        }

        return $photos->values();
    }

    private function firstLibraryPhoto(PhotoLibrary $library, array $subjects): ?LibraryPhoto
    {
        return $this->libraryPhotos($library, $subjects)->first();
    }

    /** A category card's image: an approved library photo of the kind, else the matching visual-assets artwork. */
    private function categoryImage(PhotoLibrary $library, string $name, array $subjects): ResponsiveImage
    {
        $photo = $this->firstLibraryPhoto($library, $subjects);
        if ($photo !== null) {
            return ResponsiveImage::forLibraryPhoto($photo);
        }

        return $this->artworkImage($name, $name);
    }

    /** Original artwork from the visual asset library as a ResponsiveImage (1600×900 hero artwork). */
    private function artworkImage(string $categoryKey, string $alt): ResponsiveImage
    {
        $art = VisualAssets::heroFor($categoryKey) ?? ['url' => asset('images/event-placeholder.svg'), 'alt' => $alt];

        return new ResponsiveImage($art['url'], alt: $art['alt'] !== '' ? $art['alt'] : $alt, width: 1600, height: 900);
    }
}
