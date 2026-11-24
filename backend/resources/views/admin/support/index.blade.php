@extends('layouts.admin')

@section('title', 'Support Requests')
@section('breadcrumbs')<span aria-hidden="true">›</span><span aria-current="page">Support Requests</span>@endsection
@section('heading', 'Support Requests')
@section('subheading', 'General account and platform questions submitted from Settings → Privacy & support.')

@section('content')
    <div class="ac-card">
        <form class="ac-filters" method="GET" action="{{ route('admin.console.support.index') }}" role="search">
            <div class="ac-field grow">
                <label for="q">Search</label>
                <input class="ac-input" id="q" name="q" type="search" value="{{ $filters['q'] ?? '' }}" placeholder="Subject, message or requester">
            </div>
            <div class="ac-field">
                <label for="status">Status</label>
                <select class="ac-select" id="status" name="status">
                    <option value="">Any</option>
                    @foreach($statuses as $status)<option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>{{ ucfirst(str_replace('_', ' ', $status)) }}</option>@endforeach
                </select>
            </div>
            <button type="submit" class="ac-btn">Filter</button>
        </form>

        @if($requests->isEmpty())
            <p class="ac-empty">No support requests{{ ($filters['status'] ?? '') ? ' with that status' : '' }}.</p>
        @else
            <div class="ac-table-wrap">
                <table class="ac-table">
                    <thead>
                        <tr><th>Requester</th><th>Subject</th><th>Category</th><th>Status</th><th>Submitted</th><th></th></tr>
                    </thead>
                    <tbody>
                        @foreach($requests as $req)
                            <tr>
                                <td>{{ $req->user?->name ?? '—' }}<br><small>{{ $req->user?->email }}</small></td>
                                <td>{{ $req->subject }}</td>
                                <td>{{ ucfirst($req->category) }}</td>
                                <td><span class="ac-badge {{ $req->status === 'open' ? 'warning' : ($req->status === 'resolved' ? 'success' : '') }}">{{ ucfirst(str_replace('_', ' ', $req->status)) }}</span></td>
                                <td>{{ $req->created_at?->format('M j, Y g:i A') }}</td>
                                <td><a class="ac-btn ac-btn-sm" href="#req-{{ $req->id }}">Open</a></td>
                            </tr>
                            <tr id="req-{{ $req->id }}">
                                <td colspan="6" style="background:var(--ac-surface-2, #f8fafc);">
                                    <p style="white-space:pre-wrap;">{{ $req->message }}</p>
                                    @if($req->admin_response)
                                        <p><strong>Response</strong> ({{ $req->responder?->name }}, {{ $req->responded_at?->format('M j, Y g:i A') }}):<br>{{ $req->admin_response }}</p>
                                    @endif
                                    <form method="POST" action="{{ route('admin.console.support.update', $req) }}" class="ac-form-actions" style="margin-top:10px;">
                                        @csrf
                                        <select name="status" class="ac-select">
                                            @foreach($statuses as $status)<option value="{{ $status }}" @selected($req->status === $status)>{{ ucfirst(str_replace('_', ' ', $status)) }}</option>@endforeach
                                        </select>
                                        <textarea name="admin_response" class="ac-input" rows="2" placeholder="Reply shown to the requester (optional)">{{ old('admin_response') }}</textarea>
                                        <button type="submit" class="ac-btn">Save</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {{ $requests->links() }}
        @endif
    </div>
@endsection
