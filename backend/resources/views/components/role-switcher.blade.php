@props(['user'])

@php
    $authorizedRoles = $user ? $user->getAuthorizedRoles() : [];
    $activeRole = $user ? $user->getActiveRole()->value : 'attendee';

    $roleLabels = [
        'system_admin' => 'System Administrator',
        'admin' => 'Administrator',
        'event_host' => 'Event Host',
        'attendee' => 'Attendee',
    ];
@endphp

@if(count($authorizedRoles) > 1)
<div class="role-switcher-container iu-display-inline-flex iu-align-items-center">
    <form class="iu-display-flex iu-align-items-center iu-gap-0-5rem iu-margin-0" action="{{ route('context.switch') }}" method="POST">
        @csrf
        <label for="target_role" class="eb-text-label iu-color-var-color-text-secondary iu-font-size-0-78rem">
            Role:
        </label>
        <select
            name="target_role"
            id="target_role"
            data-csp-change="form.submit"
            class="eb-select iu-min-height-36px iu-padding-0-35rem-0-75rem iu-font-size-0-8125rem iu-font-weight-600 iu-width-auto"
           
        >
            @foreach($authorizedRoles as $role)
                <option value="{{ $role }}" {{ $role === $activeRole ? 'selected' : '' }}>
                    {{ $roleLabels[$role] ?? ucfirst($role) }}
                </option>
            @endforeach
        </select>
    </form>
</div>
@else
<div class="single-role-badge">
    <span class="eb-badge eb-badge-purple badge badge-scope">
        {{ $roleLabels[$activeRole] ?? ucfirst($activeRole) }}
    </span>
</div>
@endif
