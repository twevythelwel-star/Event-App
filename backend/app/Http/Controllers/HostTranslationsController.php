<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\EventTranslation;
use App\Services\AuditLogService;
use App\Services\EventManagementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Host-managed translations for the languages declared on the event
 * (`events.languages` holds locale codes like "es", "ht", "fr"). Only the
 * content fields are translated — UI chrome stays in the site language.
 */
class HostTranslationsController extends Controller
{
    public function edit(Request $request, string $event): View
    {
        $eventModel = $this->event($request, $event);
        $declared = $this->declaredLocales($eventModel);
        $translations = EventTranslation::where('event_id', $eventModel->id)->get()->keyBy(fn ($t) => mb_strtolower($t->locale));

        return view('host.event-translations', [
            'event' => $eventModel,
            'declared' => $declared,
            'translations' => $translations,
        ]);
    }

    public function save(Request $request, string $event): RedirectResponse
    {
        $eventModel = $this->event($request, $event);
        $declared = $this->declaredLocales($eventModel);

        $data = $request->validate([
            'translations' => ['nullable', 'array'],
            'translations.*.locale' => ['required', 'string', 'max:16'],
            'translations.*.title' => ['nullable', 'string', 'max:160'],
            'translations.*.summary' => ['nullable', 'string', 'max:2000'],
            'translations.*.description' => ['nullable', 'string', 'max:10000'],
            'translations.*.venue_instructions' => ['nullable', 'string', 'max:500'],
        ]);

        $saved = 0;
        foreach (($data['translations'] ?? []) as $row) {
            $locale = Str::lower(trim((string) $row['locale']));
            if (! in_array($locale, $declared, true)) {
                continue; // only languages the host declared on the event
            }
            $fields = collect(['title', 'summary', 'description', 'venue_instructions'])
                ->mapWithKeys(fn ($f) => [$f => filled($row[$f] ?? null) ? trim((string) $row[$f]) : null])
                ->all();
            if (collect($fields)->every(fn ($v) => $v === null)) {
                EventTranslation::where('event_id', $eventModel->id)->where('locale', $locale)->delete();

                continue;
            }
            EventTranslation::updateOrCreate(
                ['event_id' => $eventModel->id, 'locale' => $locale],
                $fields + ['updated_at' => now()]
            );
            $saved++;
        }

        AuditLogService::log(
            action: 'event_translations_saved',
            targetEntity: 'events',
            targetId: $eventModel->id,
            details: "{$saved} translation(s) saved.",
            actor: $request->user(),
            organizerId: $eventModel->organizer_id,
        );

        return back()->with('status', 'Translations saved.');
    }

    /** @return list<string> lowercased locale codes declared on the event */
    private function declaredLocales(Event $event): array
    {
        return collect($event->languages ?? [])
            ->map(fn ($l) => Str::lower(trim((string) $l)))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function event(Request $request, string $event): Event
    {
        return app(EventManagementService::class)->findEvent($request->user(), $event);
    }
}
