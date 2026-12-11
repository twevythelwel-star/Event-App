<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AccountSetting;
use App\Models\Order;
use App\Models\SecurityAuditLog;
use App\Models\SupportRequest;
use App\Models\User;

/**
 * The account data export (Settings → Privacy, GDPR): profile, orders, non-sensitive settings, notification
 * preferences, support history and recent security events, as one JSON document.
 */
final class AccountDataExport
{
    /**
     * The export document. Only the user's own records; sensitive settings are excluded.
     *
     * @return array<string, mixed>
     */
    public function for(User $user): array
    {
        return [
            'exported_at' => now()->toIso8601String(),
            'format' => 'eventbite-account-export/v1',
            'account' => [
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'avatar_url' => $user->avatar_url,
                'preferred_display_currency' => $user->preferred_display_currency,
                'status' => $user->status,
                'email_verified_at' => $user->email_verified_at?->toIso8601String(),
                'created_at' => $user->created_at?->toIso8601String(),
            ],
            'orders' => Order::allTenants()->where('user_id', $user->id)
                ->with(['event' => fn ($q) => $q->allTenants()->select('id', 'title')])
                ->latest('created_at')->get()
                ->map(fn ($o) => [
                    'order_number' => $o->order_number,
                    'ticket_code' => $o->ticket_code,
                    'event' => $o->event?->title,
                    'customer_name' => $o->customer_name,
                    'email' => $o->email,
                    'method' => $o->method,
                    'status' => $o->status,
                    'fulfillment_status' => $o->fulfillment_status,
                    'currency' => $o->currency,
                    'subtotal_minor' => $o->subtotal_minor,
                    'discount_minor' => $o->discount_minor,
                    'fees_minor' => $o->fees_minor,
                    'tax_minor' => $o->tax_minor,
                    'total_minor' => $o->total_minor,
                    'amount_paid_minor' => $o->amount_paid_minor,
                    'refunded_minor' => $o->refunded_minor,
                    'created_at' => $o->created_at?->toIso8601String(),
                ])->all(),
            'settings' => AccountSetting::where('user_id', $user->id)
                ->where('is_sensitive', false)->get(['category', 'setting_key', 'setting_value'])
                ->map(fn ($s) => ['category' => $s->category, 'key' => $s->setting_key, 'value' => $s->setting_value])->all(),
            'notification_preferences' => AccountSettingsService::notificationPreferences($user),
            'support_requests' => SupportRequest::where('user_id', $user->id)
                ->latest('created_at')->get(['category', 'subject', 'message', 'status', 'admin_response', 'created_at', 'responded_at'])
                ->map(fn ($r) => $r->toArray())->all(),
            'security_events' => SecurityAuditLog::where('user_id', $user->id)
                ->latest('created_at')->limit(200)->get(['action', 'details', 'outcome', 'created_at'])
                ->map(fn ($l) => $l->toArray())->all(),
        ];
    }
}
