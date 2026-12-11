<div>
    <!-- Be present above all else. - Naval Ravikant -->
</div>
@extends('layouts.admin')

@section('title', 'Business Suite Entitlements')
@section('heading', 'Business Suite Entitlements')
@section('subheading', 'Provision or revoke portfolio access for an organizer. Changes require a system administrator and a recorded reason.')
@section('breadcrumbs')<span> / Business Suite Entitlements</span>@endsection

@section('content')
    <div class="ac-alert" role="note">
        Subscription checkout and automated billing are not configured. This page only records an administrator-managed entitlement; it does not charge or verify a subscription.
    </div>

    @if(session('success'))<div class="ac-alert" role="status">{{ session('success') }}</div>@endif
    @if($errors->any())<div class="ac-alert" role="alert">{{ $errors->first() }}</div>@endif

    <section class="ac-card iu-margin-18px-0 iu-padding-18px" aria-labelledby="organizers-heading">
        <h2 id="organizers-heading">Organizers</h2>
        <div class="iu-overflow-auto">
            <table class="ac-table">
                <caption class="sr-only">Organizer Business Suite entitlement settings</caption>
                <thead><tr><th scope="col">Organizer</th><th scope="col">Entitlement</th><th scope="col">Active since</th><th scope="col">Update access</th></tr></thead>
                <tbody>
                @forelse($organizers as $organizer)
                    <tr>
                        <th scope="row">{{ $organizer->name }}</th>
                        <td>{{ $organizer->business_suite_enabled ? 'Active' : 'Inactive' }}</td>
                        <td>{{ $organizer->business_suite_enabled ? ($organizer->business_suite_since?->format('Y-m-d') ?? 'Recorded') : '—' }}</td>
                        <td>
                            <form method="POST" action="{{ route('admin.console.organizers.business-suite.update', $organizer->id) }}" class="iu-display-grid iu-gap-8px">
                                @csrf
                                <label>Entitlement
                                    <select class="ac-input" name="enabled" required>
                                        <option value="1" @selected($organizer->business_suite_enabled)>Active</option>
                                        <option value="0" @selected(! $organizer->business_suite_enabled)>Inactive</option>
                                    </select>
                                </label>
                                <label>Reason
                                    <input class="ac-input" name="reason" minlength="8" maxlength="500" required value="{{ old('reason') }}" aria-label="Reason for changing {{ $organizer->name }} entitlement">
                                </label>
                                <button class="ac-btn ac-btn-primary" type="submit">Save entitlement</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4">No organizers found.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        {{ $organizers->links() }}
    </section>
@endsection
