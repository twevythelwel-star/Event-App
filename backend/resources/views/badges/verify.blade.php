@extends('layouts.app')

@section('title', 'Badge — ' . $event->title . ' — EventBite')
@section('page-title', 'Badge')

@section('content')
<div class="eb-stack" style="max-width: 32rem; margin: 0 auto; gap: var(--space-4);">
    <section class="eb-panel card" style="padding: var(--space-5); text-align: center;" aria-labelledby="badge-name">
        <p class="eb-help-text eb-m-0">{{ $event->title }}</p>
        <h1 id="badge-name" style="margin: var(--space-2) 0;">{{ $name }}</h1>
        <span class="eb-badge">{{ $tier }}</span>
        <p class="eb-help-text" style="margin-top: var(--space-3);">This is a genuine EventBite name badge. It is not a ticket and does not admit anyone.</p>
    </section>
</div>
@endsection
