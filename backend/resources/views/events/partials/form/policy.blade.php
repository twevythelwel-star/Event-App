<x-studio-section section="policy" title="Cancellations and refunds"
                  subtitle="Set this event's policy. Leave either field blank to inherit your organizer settings.">
    <div class="eb-grid-2">
        <x-form-field name="refund_policy_deadline_hours" type="number" label="Refund requests close (hours before event)"
                      tip="Guests can ask for a refund up to this many hours before the event starts. 0 means until it starts."
                      :value="old('refund_policy_deadline_hours', $e?->refund_policy_deadline_hours)" :min="0" :max="720"
                      help="Use 0 to allow requests until the event starts." />
        <x-form-field name="refund_policy_notes" type="textarea" label="Event cancellation and refund terms" :rows="3"
                      :value="old('refund_policy_notes', $e?->refund_policy_notes)" />
    </div>
</x-studio-section>
