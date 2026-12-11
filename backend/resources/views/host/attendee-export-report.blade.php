<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Attendee Export — {{ $event->title }}</title>
<style>
    body { font-family: Arial, sans-serif; color: #111; margin: 32px; font-size: 11px; }
    h1 { font-size: 20px; margin-bottom: 4px; }
    h2 { font-size: 15px; margin-top: 20px; border-bottom: 1px solid #ccc; padding-bottom: 4px; }
    .meta { color: #555; margin-bottom: 16px; }
    table { width: 100%; border-collapse: collapse; margin-top: 8px; table-layout: fixed; }
    th, td { border: 1px solid #ddd; padding: 4px 6px; text-align: left; vertical-align: top; word-wrap: break-word; }
    th { background: #f3f4f6; }
    .notice { background: #fff8e1; border: 1px solid #f0e0a0; padding: 8px 10px; margin: 12px 0; font-size: 11px; }
    @media print { body { margin: 10mm; } }
</style>
</head>
<body>
    <h1>Attendee Data Export — {{ $event->title }}</h1>
    <div class="meta">
        Event ID: {{ $event->id }} · Generated {{ $generatedAt->format('Y-m-d H:i:s') }} ·
        Rows shown: {{ number_format(count($rows)) }} of {{ number_format($totalRows) }}
        @if($truncated) · <strong>Report truncated at {{ number_format(\App\Services\AttendeeDataExportService::PDF_ROW_LIMIT) }} rows — use CSV/JSON for the full dataset.</strong> @endif
    </div>

    <div class="meta">
        Filters:
        @forelse($filters as $key => $value)
            <span class="iu-margin-right-12px"><strong>{{ str_replace('_', ' ', $key) }}:</strong> {{ $value }}</span>
        @empty
            None (all attendees)
        @endforelse
        · Anonymized: {{ $anonymize ? 'Yes' : 'No' }}
    </div>

    <div class="notice">
        This report contains personal data exported under GDPR data-portability provisions.
        Store it securely and delete it when no longer needed. Do not share it publicly.
    </div>

    <table>
        <thead>
            <tr>
                @foreach($headers as $header)
                    <th>{{ $header }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $row)
                <tr>
                    @foreach($row as $cell)
                        <td>{{ $cell }}</td>
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($headers) }}">No attendees match the selected filters.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
