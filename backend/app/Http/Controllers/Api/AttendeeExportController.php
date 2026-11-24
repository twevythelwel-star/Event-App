<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Services\AttendeeDataExportService;
use App\Services\EventManagementService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * GDPR-compliant attendee/customer data export for event hosts.
 *
 * GET /api/v1/host/events/{eventId}/attendees/export?format=csv|json|pdf
 *   &ticket_type=&status=&attendance=&date_from=&date_to=&anonymize=&search=
 *
 * Ownership is enforced per event by EventManagementService::findEvent — a host
 * can only export attendees for events they manage. Every export (successful or
 * not) is written to the append-only data_export_logs audit table.
 */
class AttendeeExportController extends Controller
{
    public function __construct(
        protected AttendeeDataExportService $exports,
        protected EventManagementService $events,
    ) {}

    public function export(Request $request, string $eventId): StreamedResponse|Response
    {
        $event = $this->events->findEvent($request->user(), $eventId);

        ['filters' => $filters, 'format' => $format, 'anonymize' => $anonymize] = $this->exports->normalizeFilters($request);

        // Count first so the audit record carries the true row count even though
        // the payload itself is streamed.
        $rowCount = $this->exports->count($event, $filters);

        $filenameBase = 'eventbite-'.Str::slug($event->title).'-attendees-'.now()->format('Ymd-His');

        try {
            return match ($format) {
                'json' => $this->jsonExport($request, $event, $filters, $anonymize, $rowCount, $filenameBase),
                'pdf' => $this->pdfExport($request, $event, $filters, $anonymize, $rowCount, $filenameBase),
                default => $this->csvExport($request, $event, $filters, $anonymize, $rowCount, $filenameBase),
            };
        } catch (\Throwable $e) {
            $this->exports->logExport($event, $request->user(), $format, $filters, 0, $anonymize, $request, 'failed', $e->getMessage());
            throw $e;
        }
    }

    private function csvExport(Request $request, Event $event, array $filters, bool $anonymize, int $rowCount, string $filenameBase): StreamedResponse
    {
        $filename = $filenameBase.'.csv';

        $response = response()->streamDownload(function () use ($event, $filters, $anonymize) {
            $out = fopen('php://output', 'w');
            // UTF-8 BOM so Excel opens the file with correct encoding.
            fwrite($out, "\xEF\xBB\xBF");
            $this->exports->writeCsvRows($out, $event, $filters, $anonymize);
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);

        $this->exports->logExport($event, $request->user(), 'csv', $filters, $rowCount, $anonymize, $request);

        return $response;
    }

    private function jsonExport(Request $request, Event $event, array $filters, bool $anonymize, int $rowCount, string $filenameBase): StreamedResponse
    {
        $filename = $filenameBase.'.json';

        $response = response()->streamDownload(function () use ($event, $filters, $anonymize) {
            $out = fopen('php://output', 'w');
            $this->exports->writeJsonRows($out, $event, $filters, $anonymize);
            fclose($out);
        }, $filename, ['Content-Type' => 'application/json; charset=UTF-8']);

        $this->exports->logExport($event, $request->user(), 'json', $filters, $rowCount, $anonymize, $request);

        return $response;
    }

    /**
     * Printable HTML report — the browser's "Save as PDF" produces the PDF artifact,
     * consistent with the existing live-report export. Capped at PDF_ROW_LIMIT rows.
     */
    private function pdfExport(Request $request, Event $event, array $filters, bool $anonymize, int $rowCount, string $filenameBase): Response
    {
        $report = $this->exports->collectRows($event, $filters, $anonymize);

        $this->exports->logExport($event, $request->user(), 'pdf', $filters, count($report['rows']), $anonymize, $request);

        return response()->view('host.attendee-export-report', [
            'event' => $event,
            'headers' => $report['headers'],
            'rows' => $report['rows'],
            'filters' => $filters,
            'anonymize' => $anonymize,
            'totalRows' => $report['total'],
            'truncated' => $report['truncated'],
            'generatedAt' => now(),
        ]);
    }
}
