<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\DataExportLog;
use App\Models\Event;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * GDPR-aware attendee/customer data export for event hosts.
 *
 * Builds one row per order (an order is the attendee's purchase/attendance record)
 * containing contact details, ticket types, attendance status and food preferences.
 * All queries are chunked so large events do not exhaust memory, and every export
 * is recorded in the append-only data_export_logs audit table.
 */
class AttendeeDataExportService
{
    public const CHUNK_SIZE = 500;

    /** Hard cap for the printable PDF report so it stays renderable. */
    public const PDF_ROW_LIMIT = 5000;

    /** Order statuses a host may filter by. */
    public const FILTERABLE_STATUSES = ['pending', 'paid', 'confirmed', 'partially_refunded', 'refunded', 'rejected', 'cancelled', 'expired'];

    /** Derived attendance states exposed to the `attendance` filter. */
    public const ATTENDANCE_FILTERS = ['attended', 'not_attended'];

    /**
     * Column headers shared by every export format (order is contractual for CSV consumers).
     *
     * @return array<int, string>
     */
    public function headers(): array
    {
        return [
            'Order Number',
            'Ticket Code',
            'Customer Name',
            'Email',
            'Phone',
            'Account Linked',
            'Data Consent',
            'Ticket Types',
            'Ticket Quantity',
            'Order Status',
            'Attendance Status',
            'Checked In At',
            'Order Date',
            'Total',
            'Currency',
            'Payment Method',
            'Food Items',
            'Dietary Requirements',
            'Fulfillment Method',
            'Pickup Window',
            'Delivery Location',
            'Complimentary',
            'Waiver Accepted',
            'Registration Answers',
        ];
    }

    /**
     * Base filtered query for an event's orders. Ownership is enforced by the
     * caller (EventManagementService::findEvent); this only scopes to the event.
     *
     * @param  array<string, mixed>  $filters  Validated export filters
     */
    public function query(Event $event, array $filters = []): Builder
    {
        $query = Order::withoutGlobalScopes()
            ->where('event_id', $event->id)
            ->whereNull('deleted_at');

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['date_from'])) {
            $query->whereDate('created_at', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('created_at', '<=', $filters['date_to']);
        }

        $attendance = $filters['attendance'] ?? null;
        if ($attendance === 'attended') {
            $query->whereNotNull('checked_in_at');
        } elseif ($attendance === 'not_attended') {
            $query->whereNull('checked_in_at');
        }

        // Ticket-type filter: the order must contain a ticket line whose name or
        // tier id matches (case-insensitive on the name).
        $ticketType = trim((string) ($filters['ticket_type'] ?? ''));
        if ($ticketType !== '') {
            $query->whereHas('items', function (Builder $items) use ($ticketType) {
                $items->where('line_type', OrderItem::TICKET)
                    ->where(function (Builder $q) use ($ticketType) {
                        $q->where('ticket_tier_id', $ticketType)
                            ->orWhereRaw('LOWER(name) = ?', [mb_strtolower($ticketType)]);
                    });
            });
        }

        // Free-text search across the attendee-facing identifiers.
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
            $query->where(function (Builder $q) use ($like) {
                $q->where('customer_name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('customer_phone', 'like', $like)
                    ->orWhere('order_number', 'like', $like)
                    ->orWhere('ticket_code', 'like', $like);
            });
        }

        return $query->orderBy('created_at')->orderBy('id');
    }

    /**
     * Number of rows the export will contain (for audit logging before streaming).
     *
     * @param  array<string, mixed>  $filters
     */
    public function count(Event $event, array $filters = []): int
    {
        return (int) $this->query($event, $filters)->count();
    }

    /**
     * Distinct ticket names sold for this event — feeds the filter dropdown.
     *
     * @return array<int, string>
     */
    public function ticketTypesFor(Event $event): array
    {
        return OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.event_id', $event->id)
            ->whereNull('orders.deleted_at')
            ->where('order_items.line_type', OrderItem::TICKET)
            ->select('order_items.name')
            ->distinct()
            ->orderBy('order_items.name')
            ->pluck('order_items.name')
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Stream one export row per order, chunked. Memory stays flat regardless of
     * event size because items are eager-loaded per chunk.
     *
     * @param  array<string, mixed>  $filters
     * @return \Generator<int, array<int, string>>
     */
    public function rows(Event $event, array $filters = [], bool $anonymize = false, ?int $limit = null): \Generator
    {
        $emitted = 0;

        // lazy() hydrates one chunk at a time, keeping memory flat on large events.
        foreach ($this->query($event, $filters)
            ->with(['items' => fn ($q) => $q->orderBy('created_at')])
            ->lazy(self::CHUNK_SIZE) as $order) {
            if ($limit !== null && $emitted >= $limit) {
                break;
            }
            yield $this->rowFor($order, $anonymize);
            $emitted++;
        }
    }

    /**
     * Collect rows into memory (bounded by $limit) — used by the printable PDF report.
     *
     * @param  array<string, mixed>  $filters
     * @return array{headers: array<int, string>, rows: array<int, array<int, string>>, truncated: bool}
     */
    public function collectRows(Event $event, array $filters = [], bool $anonymize = false, int $limit = self::PDF_ROW_LIMIT): array
    {
        $rows = [];
        $total = $this->count($event, $filters);

        foreach ($this->rows($event, $filters, $anonymize, $limit) as $row) {
            $rows[] = $row;
        }

        return [
            'headers' => $this->headers(),
            'rows' => $rows,
            'truncated' => $total > count($rows),
            'total' => $total,
        ];
    }

    /**
     * Build the export row for one order. Never exposes raw ticket tokens or
     * other secrets — only attendee-facing and operational fields.
     *
     * @return array<int, string>
     */
    public function rowFor(Order $order, bool $anonymize = false): array
    {
        $items = $order->relationLoaded('items') ? $order->items : $order->items()->get();

        $ticketItems = $items->filter(fn (OrderItem $i) => $i->line_type === OrderItem::TICKET
            || strtolower((string) $i->category) === 'tickets'
            || ! empty($i->ticket_tier_id));
        $foodItems = $items->filter(fn (OrderItem $i) => $i->line_type !== OrderItem::TICKET
            && $i->line_type !== OrderItem::PACKAGE
            && strtolower((string) $i->category) !== 'tickets');

        // Names only — quantity is already exported in its own column.
        $ticketNames = $ticketItems->pluck('name')->filter()->unique()->implode('; ');
        $foodSummary = $foodItems->map(fn (OrderItem $i) => trim($i->quantity.' × '.$i->name))->implode('; ');

        $dietary = $order->dietary_requirements;
        $dietaryText = is_array($dietary)
            ? collect($dietary)->map(fn ($v, $k) => is_int($k) ? $v : $k.': '.$v)->implode('; ')
            : (string) ($dietary ?? '');

        [$name, $email, $phone] = $this->contactFields($order, $anonymize);

        $intakeText = '';
        if (! $anonymize && is_array($order->registration_answers) && $order->registration_answers !== []) {
            $intakeText = collect($order->registration_answers)
                ->filter(fn ($a) => is_array($a) && filled($a['label'] ?? null) && filled($a['answer'] ?? null))
                ->map(fn ($a) => $a['label'].': '.$a['answer'])
                ->implode('; ');
        }

        return [
            $order->order_number,
            $order->ticket_code,
            $name,
            $email,
            $phone,
            $order->user_id ? 'yes' : 'no',
            $this->consentStatus($order),
            $ticketNames !== '' ? $ticketNames : 'Event Admission',
            (string) max(1, (int) $ticketItems->sum(fn (OrderItem $i) => (int) $i->quantity) ?: 1),
            (string) $order->status,
            $this->attendanceStatus($order),
            $order->checked_in_at?->toDateTimeString() ?? '',
            $order->created_at?->toDateTimeString() ?? '',
            number_format(((int) ($order->total_minor ?? round(((float) ($order->total_amount ?? 0)) * 100))) / 100, 2, '.', ''),
            (string) ($order->currency ?? 'USD'),
            (string) ($order->method ?? ''),
            $foodSummary,
            $dietaryText,
            (string) ($order->food_fulfillment_method ?? ''),
            (string) ($order->pickup_window ?? ''),
            (string) ($order->delivery_location ?? ''),
            $order->is_complimentary ? 'yes' : 'no',
            $order->waiver_accepted_at?->toDateTimeString() ?? '',
            $intakeText,
        ];
    }

    /**
     * Contact fields, optionally pseudonymized for GDPR data-minimization exports.
     * Anonymization is deterministic per order so the same attendee still correlates
     * within the file, but the original PII cannot be recovered from the output.
     *
     * @return array{0: string, 1: string, 2: string} [name, email, phone]
     */
    private function contactFields(Order $order, bool $anonymize): array
    {
        $name = (string) ($order->customer_name ?? '');
        $email = (string) ($order->email ?? '');
        $phone = (string) ($order->customer_phone ?? '');

        if (! $anonymize) {
            return [$name, $email, $phone];
        }

        $seed = (string) ($order->id ?: $order->order_number);
        $alias = 'Attendee-'.substr(hash('sha256', $seed.'|name'), 0, 10);

        return [
            $alias,
            $email !== '' ? 'redacted-'.substr(hash('sha256', $seed.'|'.mb_strtolower($email)), 0, 12).'@anonymized.invalid' : '',
            $phone !== '' ? '***'.substr(preg_replace('/\D/', '', $phone) ?: '', -2) : '',
        ];
    }

    /**
     * Consent/ lawful-basis note for the row. Orders placed by a registered account
     * carry the account holder's acceptance of the platform terms; guest checkouts
     * rely on the event's published privacy notice.
     */
    private function consentStatus(Order $order): string
    {
        return $order->user_id ? 'account_terms' : 'guest_checkout_notice';
    }

    private function attendanceStatus(Order $order): string
    {
        if ($order->checked_in_at !== null) {
            return 'attended';
        }

        return match ((string) $order->status) {
            'cancelled', 'refunded', 'rejected', 'expired' => 'cancelled',
            default => 'registered',
        };
    }

    /**
     * Record an export in the append-only audit log.
     *
     * @param  array<string, mixed>  $filters
     */
    public function logExport(Event $event, User $actor, string $format, array $filters, int $rowCount, bool $anonymized, Request $request, string $status = 'completed', ?string $error = null): DataExportLog
    {
        return DataExportLog::create([
            'organizer_id' => (string) $event->organizer_id,
            'event_id' => (string) $event->id,
            'user_id' => (string) $actor->id,
            'format' => $format,
            'filters' => $filters,
            'row_count' => $rowCount,
            'anonymized' => $anonymized,
            'status' => $status,
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 1000),
            'error' => $error,
        ]);
    }

    /**
     * Write CSV rows to an open stream handle.
     *
     * @param  resource  $out
     * @param  array<string, mixed>  $filters
     */
    public function writeCsvRows($out, Event $event, array $filters = [], bool $anonymize = false, ?int $limit = null): int
    {
        fputcsv($out, $this->headers());
        $count = 0;

        foreach ($this->rows($event, $filters, $anonymize, $limit) as $row) {
            fputcsv($out, $row);
            $count++;
        }

        return $count;
    }

    /**
     * Write a streamed JSON document: { event, generated_at, filters, count, attendees: [...] }.
     *
     * @param  resource  $out
     * @param  array<string, mixed>  $filters
     */
    public function writeJsonRows($out, Event $event, array $filters = [], bool $anonymize = false): int
    {
        $meta = [
            'event' => ['id' => (string) $event->id, 'title' => (string) $event->title],
            'generated_at' => now()->toIso8601String(),
            'format' => 'attendee_export_v1',
            'filters' => $filters,
            'anonymized' => $anonymize,
            'gdpr_note' => 'Export generated for the event organizer under GDPR data-portability provisions. Handle as personal data.',
        ];

        fwrite($out, '{"meta":'.json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).',"attendees":[');

        $count = 0;
        $first = true;
        $keys = $this->asciiKeys();
        foreach ($this->rows($event, $filters, $anonymize) as $row) {
            if (! $first) {
                fwrite($out, ',');
            }
            $first = false;
            // Emit each attendee as an object keyed by header for API consumers.
            fwrite($out, json_encode(array_combine($keys, $row), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $count++;
        }

        fwrite($out, '],"count":'.$count.'}');

        return $count;
    }

    /**
     * Stable snake_case keys for JSON output, parallel to headers().
     *
     * @return array<int, string>
     */
    public function asciiKeys(): array
    {
        return [
            'order_number', 'ticket_code', 'customer_name', 'email', 'phone',
            'account_linked', 'data_consent', 'ticket_types', 'ticket_quantity',
            'order_status', 'attendance_status', 'checked_in_at', 'order_date',
            'total', 'currency', 'payment_method', 'food_items',
            'dietary_requirements', 'fulfillment_method', 'pickup_window',
            'delivery_location', 'is_complimentary', 'waiver_accepted_at', 'registration_answers',
        ];
    }

    /**
     * Validate and normalize raw query parameters into the filter array.
     *
     * @return array{filters: array<string, mixed>, format: string, anonymize: bool}
     */
    public function normalizeFilters(Request $request): array
    {
        $data = $request->validate([
            'format' => ['nullable', 'in:csv,json,pdf'],
            'ticket_type' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'in:'.implode(',', self::FILTERABLE_STATUSES)],
            'attendance' => ['nullable', 'in:'.implode(',', self::ATTENDANCE_FILTERS)],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'anonymize' => ['nullable', 'boolean'],
            'search' => ['nullable', 'string', 'max:120'],
        ]);

        $filters = [
            'ticket_type' => $data['ticket_type'] ?? null,
            'status' => $data['status'] ?? null,
            'attendance' => $data['attendance'] ?? null,
            'date_from' => isset($data['date_from']) ? Carbon::parse($data['date_from'])->toDateString() : null,
            'date_to' => isset($data['date_to']) ? Carbon::parse($data['date_to'])->toDateString() : null,
            'search' => $data['search'] ?? null,
        ];

        // Optional free-text search across name/email/phone/order number.
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $filters['search'] = $search;
        } else {
            unset($filters['search']);
        }

        return [
            'filters' => array_filter($filters, fn ($v) => $v !== null && $v !== ''),
            'format' => strtolower((string) ($data['format'] ?? 'csv')),
            'anonymize' => ! empty($data['anonymize']),
        ];
    }
}
