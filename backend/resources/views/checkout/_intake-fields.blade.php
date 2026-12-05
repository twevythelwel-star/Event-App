{{-- Host-defined intake: custom registration questions + waiver, shared by the
     signed-in and guest review forms. Answers post as answers[question_id]. --}}
@php
    $intakeQuestions = collect(is_array($event->registration_questions ?? null) ? $event->registration_questions : [])
        ->filter(fn ($q) => is_array($q) && filled($q['id'] ?? null) && filled($q['label'] ?? null))
        ->values();
    $intakeWaiver = trim((string) ($event->waiver_text ?? ''));
@endphp
@if($intakeQuestions->isNotEmpty() || $intakeWaiver !== '')
    <h2 class="eb-text-section-title" style="margin: var(--space-5) 0 var(--space-3);">A few questions for the host</h2>
    @foreach($intakeQuestions as $question)
        @php
            $qid = 'answers[' . $question['id'] . ']';
            $qtype = (string) ($question['type'] ?? 'text');
            $qrequired = (bool) ($question['required'] ?? false);
        @endphp
        @if($qtype === 'select' && ! empty($question['options']) && is_array($question['options']))
            <div class="eb-form-group">
                <label class="eb-label" for="{{ $qid }}">{{ $question['label'] }}@if($qrequired) <span aria-hidden="true">*</span>@endif</label>
                <select class="eb-input" id="{{ $qid }}" name="{{ $qid }}" @if($qrequired) required @endif>
                    <option value="">Choose…</option>
                    @foreach($question['options'] as $option)
                        <option value="{{ $option }}" @selected(old($qid) === $option)>{{ $option }}</option>
                    @endforeach
                </select>
                @error($qid)<div class="eb-field-error" role="alert"><span>{{ $message }}</span></div>@enderror
            </div>
        @elseif($qtype === 'textarea')
            <div class="eb-form-group">
                <label class="eb-label" for="{{ $qid }}">{{ $question['label'] }}@if($qrequired) <span aria-hidden="true">*</span>@endif</label>
                <textarea class="eb-input" id="{{ $qid }}" name="{{ $qid }}" rows="3" maxlength="2000" @if($qrequired) required @endif>{{ old($qid) }}</textarea>
                @error($qid)<div class="eb-field-error" role="alert"><span>{{ $message }}</span></div>@enderror
            </div>
        @else
            <x-form-field :name="$qid" :label="$question['label']" :required="$qrequired"
                :value="old($qid)" :error="$errors->first($qid)" />
        @endif
    @endforeach
    @if($intakeWaiver !== '')
        <div class="eb-form-group" style="margin-top: var(--space-3);">
            <label class="eb-label" for="waiver_accepted" style="display: flex; gap: var(--space-2); align-items: flex-start;">
                <input type="checkbox" id="waiver_accepted" name="waiver_accepted" value="1" @checked(old('waiver_accepted')) style="margin-top: 3px;">
                <span>I have read and accept the waiver below</span>
            </label>
            <div class="eb-checkout-instructions" style="margin-top: var(--space-2); white-space: pre-line; max-height: 220px; overflow-y: auto;">{{ $intakeWaiver }}</div>
            @error('waiver_accepted')<div class="eb-field-error" role="alert"><span>{{ $message }}</span></div>@enderror
        </div>
    @endif
@endif
