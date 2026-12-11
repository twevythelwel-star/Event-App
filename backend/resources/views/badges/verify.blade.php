@extends('layouts.app')

@section('title', 'Badge — ' . $event->title . ' — EventBite')
@section('page-title', 'Badge')

@section('content')
<div class="eb-stack iu-max-width-32rem iu-margin-0-auto iu-gap-var-space-4">
    <section class="eb-panel card iu-padding-var-space-5 iu-text-align-center" aria-labelledby="badge-name">
        <p class="eb-help-text eb-m-0">{{ $event->title }}</p>
        <h1 class="iu-margin-var-space-2-0" id="badge-name">{{ $name }}</h1>
        <span class="eb-badge">{{ $tier }}</span>
        <p class="eb-help-text iu-margin-top-var-space-3">This is a genuine EventBite name badge. It is not a ticket and does not admit anyone.</p>
    </section>
</div>
@endsection
