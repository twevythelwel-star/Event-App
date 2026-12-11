{{-- Shown on every legal page: draft status until legal review, and the "not legal advice" statement. --}}
@unless(\App\Support\LegalPages::counselReviewed())
    <x-alert type="warning" title="Draft wording">
        This wording has not yet been reviewed by qualified US legal counsel. It must be reviewed before EventBite is released to the public.
    </x-alert>
@endunless
<aside class="eb-card iu-padding-1rem-1-25rem iu-border-left-4px-solid-var-color-accent" role="note" aria-label="Not legal advice">
    <p class="iu-margin-0-0-0-5rem iu-font-weight-700">General information, not legal advice</p>
    <p class="iu-margin-0-0-0-5rem">{{ \App\Support\LegalPages::NOT_LEGAL_ADVICE }}</p>
    <p class="eb-m-0">{{ \App\Support\LegalPages::NO_GUARANTEE }}</p>
</aside>
