@extends('layouts.app')

@section('title', 'How was ' . $event->title . '? — EventBite')
@section('page-title', 'Quick survey')

@section('content')
<div class="eb-stack" style="gap: var(--layout-section-gap); max-width: 40rem; margin: 0 auto;">
    <x-page-header :title="'How was ' . $event->title . '?'" description="Your answer goes privately to the organizer and helps them plan the next one." />

    @if(session('status'))
        <x-alert type="success">{{ session('status') }}</x-alert>
    @endif

    @if($response)
        <section class="eb-panel card" style="padding: var(--space-5);" aria-labelledby="survey-thanks">
            <h2 id="survey-thanks" class="eb-card-title card-title">Thank you!</h2>
            <p class="eb-help-text">You answered {{ $response->score }} out of 10.</p>
            @if($response->reengagementCode)
                <div class="eb-panel" style="padding: var(--space-4); border: 2px dashed var(--color-border); text-align: center;">
                    <p class="eb-m-0">Here's {{ $response->reengagementCode->amount }}% off tickets{{ $nextEvent ? ' for ' . $nextEvent->title : '' }}:</p>
                    <p style="font-size: 1.6rem; font-weight: 800; letter-spacing: .08em; margin: var(--space-2) 0;"><code>{{ $response->reengagementCode->code }}</code></p>
                    <p class="eb-help-text eb-m-0">One use. Valid until {{ $response->reengagementCode->ends_at?->timezone($nextEvent?->timezone ?? config('app.timezone'))->format('F j, Y') }}.</p>
                    @if($nextEvent)
                        <x-button variant="primary" :href="route('events.show', $nextEvent->id)" class="eb-mt-3">See {{ $nextEvent->title }}</x-button>
                    @endif
                </div>
            @endif
        </section>
    @else
        <form method="POST" action="{{ $action }}" class="eb-panel card eb-stack" style="padding: var(--space-5); gap: var(--space-4);">
            @csrf
            <fieldset class="eb-m-0" style="border: 0; padding: 0;">
                <legend class="eb-label">How likely are you to recommend {{ $event->title }} to a friend?</legend>
                <div class="eb-cluster" style="gap: var(--space-1); flex-wrap: wrap; margin-top: var(--space-2);" role="radiogroup">
                    @for($i = 0; $i <= 10; $i++)
                        <label class="eb-btn eb-btn-secondary eb-btn-sm" style="min-width: 2.6rem; justify-content: center;">
                            <input type="radio" name="score" value="{{ $i }}" required @checked((string) old('score') === (string) $i) style="margin-right: .25rem;">{{ $i }}
                        </label>
                    @endfor
                </div>
                <div class="eb-cluster eb-help-text" style="justify-content: space-between; margin-top: var(--space-1);"><span>0 · Not likely</span><span>10 · Very likely</span></div>
                @error('score')<p class="eb-field-error">{{ $message }}</p>@enderror
            </fieldset>
            <div class="eb-form-group eb-m-0">
                <label class="eb-label" for="survey-comment">Anything the organizer should know? (optional)</label>
                <textarea class="eb-input" id="survey-comment" name="comment" rows="4" maxlength="1000">{{ old('comment') }}</textarea>
                @error('comment')<p class="eb-field-error">{{ $message }}</p>@enderror
            </div>
            <div><button type="submit" class="eb-btn eb-btn-primary">Send my answer</button></div>
        </form>
    @endif
</div>
@endsection
