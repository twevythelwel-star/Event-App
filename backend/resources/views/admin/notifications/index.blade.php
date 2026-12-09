@extends('layouts.admin')

@section('title', 'Notifications')
@section('breadcrumbs')<span aria-hidden="true">›</span><span aria-current="page">Notifications</span>@endsection
@section('heading', 'Notifications')
@section('subheading', 'Which channels EventBite may use to reach people. Provider credentials are kept in the server environment and never appear here.')

@section('content')
    @php
        $value = fn (string $field) => old($field, $settings->{$field});
        $channels = [
            'email_notifications_enabled' => ['Email', 'Messages sent to people\'s email addresses.'],
            'sms_notifications_enabled' => ['Text messages', 'Messages sent to phone numbers people gave.'],
            'push_notifications_enabled' => ['Push notifications', 'Alerts on devices where someone has allowed them.'],
        ];
    @endphp
    @include('admin.partials.not-yet-applied')
    <form method="POST" action="{{ route('admin.console.notifications.update') }}">
        @csrf
        <section class="ac-card" aria-labelledby="channels-heading">
            <div class="ac-card-head"><h2 id="channels-heading">Channels</h2></div>
            <div class="ac-card-body">
                @foreach($channels as $field => [$label, $hint])
                    <label class="ac-check">
                        <input type="hidden" name="{{ $field }}" value="0">
                        <input type="checkbox" name="{{ $field }}" value="1" @checked((bool) $value($field))>
                        <span><strong>{{ $label }}</strong><span class="ac-cell-sub">{{ $hint }}</span></span>
                    </label>
                @endforeach
                <div class="ac-form-actions"><button class="ac-btn ac-btn-primary" type="submit" data-loading-text="Saving…">Save notification settings</button></div>
            </div>
        </section>
    </form>
@endsection
