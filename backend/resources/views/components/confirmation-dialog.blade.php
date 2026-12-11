@props(['id', 'title', 'message', 'confirmAction', 'confirmText' => 'Confirm', 'isDestructive' => false])

<div
    id="{{ $id }}"
    class="eb-modal-backdrop modal-backdrop iu-display-none"
    role="dialog"
    aria-modal="true"
    aria-labelledby="{{ $id }}-title"
   
>
    <div class="eb-modal">
        <h3 id="{{ $id }}-title" class="eb-h3 iu-margin-bottom-var-space-2" style="color: {{ $isDestructive ? 'var(--color-error-text)' : 'var(--color-text-primary)' }}">
            {{ $title }}
        </h3>
        <p class="eb-text-body iu-margin-bottom-var-space-6">
            {{ $message }}
        </p>
        <div class="iu-display-flex iu-justify-content-flex-end iu-gap-var-space-3">
            <button type="button" class="eb-btn eb-btn-secondary" data-csp-click="dom.hide" data-csp-target="{{ $id }}">
                Cancel
            </button>
            <form class="eb-m-0" action="{{ $confirmAction }}" method="POST">
                @csrf
                <button type="submit" class="eb-btn {{ $isDestructive ? 'eb-btn-destructive' : 'eb-btn-primary' }}" data-prevent-double-submit="true">
                    {{ $confirmText }}
                </button>
            </form>
        </div>
    </div>
</div>
