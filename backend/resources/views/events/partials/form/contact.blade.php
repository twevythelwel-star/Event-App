<x-studio-section section="contact" title="Contact"
                  subtitle="Printed on tickets and receipts so guests can reach you.">
    <div class="eb-grid-2">
        <x-form-field name="organizer_name" label="Host or organization name" :value="$e?->organizer_name ?? auth()->user()?->name" :required="true" />
        <x-form-field name="organizer_phone" type="tel" label="Phone" :value="$e?->organizer_phone ?? auth()->user()?->phone" :required="true" />
        <x-form-field name="organizer_whatsapp" type="tel" label="WhatsApp (optional)" :value="$e?->organizer_whatsapp" />
        <x-form-field name="organizer_email" type="email" label="Support email (optional)" :value="$e?->organizer_email ?? auth()->user()?->email" />
    </div>
</x-studio-section>
