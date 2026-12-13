@extends('layouts.admin')

@section('title', 'Image Reports')
@section('breadcrumbs')<span aria-hidden="true">›</span><span aria-current="page">Image Reports</span>@endsection
@section('heading', 'Image Reports')
@section('subheading', 'Images users reported on event pages. A reported image stays hidden until you restore it or uphold the report.')

@section('content')
    <div class="ac-card">
        @if($reports->isEmpty())
            <p class="ac-empty">No images are waiting for review.</p>
        @else
            <div class="ac-table-wrap">
                <table class="ac-table">
                    <thead>
                        <tr><th>Image</th><th>Event</th><th>Reported by</th><th>Reason</th><th>Reported</th><th></th></tr>
                    </thead>
                    <tbody>
                        @foreach($reports as $report)
                            <tr>
                                <td><span class="ac-badge">{{ ucfirst($report->kind) }}</span></td>
                                <td>
                                    @if($report->event)
                                        <a href="{{ route('admin.console.events.show', $report->event) }}#images-heading">{{ $report->event->title }}</a>
                                    @else
                                        —
                                    @endif
                                </td>
                                <td>{{ $report->reporter?->name ?? '—' }}<br><small>{{ $report->reporter?->email }}</small></td>
                                <td>{{ $report->reason }}</td>
                                <td>{{ $report->created_at?->format('M j, Y g:i A') }}</td>
                                <td>
                                    @if($canModerate($report))
                                        <form method="POST" action="{{ route('admin.console.image-reports.resolve', $report) }}" class="ac-form-actions">
                                            @csrf
                                            <input type="hidden" name="decision" value="restore">
                                            <input type="text" name="note" class="ac-input" placeholder="Note (optional)" maxlength="500">
                                            <button type="submit" class="ac-btn ac-btn-sm">Restore image</button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.console.image-reports.resolve', $report) }}" class="ac-form-actions">
                                            @csrf
                                            <input type="hidden" name="decision" value="uphold">
                                            <button type="submit" class="ac-btn ac-btn-sm ac-btn-danger" data-confirm="Uphold this report? The image stays hidden.">Uphold report</button>
                                        </form>
                                    @else
                                        <small>You cannot moderate this event.</small>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $reports->links() }}
        @endif
    </div>
@endsection
