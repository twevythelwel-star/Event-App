<x-studio-section section="overview" title="Basics"
                  subtitle="What people see first on the event page and in search.">
    @if(!$e && auth()->user()?->hasRole(\App\Enums\AccountType::SYSTEM_ADMIN) && !\App\Services\TenantContext::id())
        {{-- System administrators create events on behalf of an organizer; the server checks the choice. --}}
        <x-form-field name="organizer_id" type="select" label="Organizer" :required="true" placeholder="Choose the organizer this event belongs to"
                      :options="\App\Models\Organizer::orderBy('name')->pluck('name', 'id')->all()" />
    @endif
    <div class="eb-grid-2">
        <x-form-field name="title" label="Event name" :value="$e?->title" :required="true" placeholder="e.g. Summer Food and Music Festival" />
        <x-form-field name="tagline" label="Tagline" :value="$e?->tagline" placeholder="One line about the event" />
    </div>
    <x-form-field name="slug" label="Web address (optional)" :value="$e?->slug" placeholder="summer-food-festival-2027"
                  tip="The /events/… link guests will visit. Leave empty and EventBite makes one from the name."
                  help="Lower-case letters, numbers and dashes. Left empty, one is made from the name." />
    <x-form-field name="description" type="textarea" label="Description" :value="$e?->description" :rows="5"
                  help="Programme, parking, entry rules and anything guests should know." />
    <div class="eb-grid-2">
        <x-form-field name="category" id="eb-field-category" label="Event category" :value="$e?->category" type="select" :options="['Community'=>'Community','Food'=>'Food & drink','Music'=>'Music','Culture'=>'Arts & culture','Sports'=>'Sports','Fundraiser'=>'Fundraiser','Market'=>'Market','Workshop'=>'Workshop','Other'=>'Other']" placeholder="Choose a category" />
        @php $photoSubject = old('photo_subject', $e?->photo_subject); @endphp
        <div class="eb-field">
            <label class="eb-label" for="eb-field-photo-subject">What kind of event is this? <span class="eb-help-text">(optional)</span><x-tooltip text="Picks an illustrative photo for guests until you upload your own flyer. It also helps guests find events like yours." /></label>
            <select id="eb-field-photo-subject" name="photo_subject" class="eb-input" aria-describedby="eb-photo-subject-help">
                <option value="">Not specified</option>
                @foreach(\App\Services\PhotoLibrary::subjectOptions() as $group => $options)
                    <optgroup label="{{ $group }}">@foreach($options as $value => $label)<option value="{{ $value }}" @selected($photoSubject === $value)>{{ $label }}</option>@endforeach</optgroup>
                @endforeach
            </select>
            <p id="eb-photo-subject-help" class="eb-help-text" style="margin:4px 0 0">Until you upload a flyer, guests may see an illustrative photo of this kind of event, labelled "Illustrative photo". Your own flyer always replaces it.</p>
        </div>
        <div class="studio-inline-note"><span>✦</span><p>A clear title and inviting description help guests understand what makes this gathering special.</p></div>
    </div>
</x-studio-section>
