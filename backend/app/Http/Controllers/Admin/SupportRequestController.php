<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SupportRequest;
use App\Services\AuditLogService;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Admin handling of general support requests submitted from account settings.
 * Order disputes live in the API support controller — this is the platform inbox.
 */
class SupportRequestController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize(Admin::USERS_VIEW);

        $filters = $request->validate([
            'status' => ['nullable', Rule::in(SupportRequest::STATUSES)],
            'q' => ['nullable', 'string', 'max:120'],
        ]);

        $query = SupportRequest::with(['user:id,name,email', 'responder:id,name'])
            ->latest('created_at');

        if ($status = $filters['status'] ?? null) {
            $query->where('status', $status);
        }
        if ($term = trim((string) ($filters['q'] ?? ''))) {
            $query->where(fn ($q) => $q->where('subject', 'like', "%{$term}%")
                ->orWhere('message', 'like', "%{$term}%")
                ->orWhereHas('user', fn ($u) => $u->where('email', 'like', "%{$term}%")->orWhere('name', 'like', "%{$term}%")));
        }

        return view('admin.support.index', [
            'requests' => $query->paginate(25)->withQueryString(),
            'filters' => $filters,
            'statuses' => SupportRequest::STATUSES,
        ]);
    }

    public function update(Request $request, SupportRequest $supportRequest): RedirectResponse
    {
        Gate::authorize(Admin::USERS_VIEW);
        $admin = $request->user();

        $data = $request->validate([
            'status' => ['required', Rule::in(SupportRequest::STATUSES)],
            'admin_response' => ['nullable', 'string', 'max:4000'],
        ]);

        $supportRequest->status = $data['status'];
        if (array_key_exists('admin_response', $data)) {
            $supportRequest->admin_response = $data['admin_response'];
        }
        // Any response text or a move to a terminal state counts as the admin reply.
        if (filled($supportRequest->admin_response) && $supportRequest->responded_at === null) {
            $supportRequest->responded_by = $admin->id;
            $supportRequest->responded_at = now();
        }
        if (in_array($data['status'], ['resolved', 'closed'], true) && $supportRequest->responded_at === null) {
            $supportRequest->responded_by = $admin->id;
            $supportRequest->responded_at = now();
        }
        $supportRequest->save();

        AuditLogService::log(
            action: 'support_request_updated',
            targetEntity: 'support_requests',
            targetId: (string) $supportRequest->id,
            details: "Admin set support request #{$supportRequest->id} to {$data['status']}.",
            actor: $admin
        );

        return redirect()->route('admin.console.support.index', ['status' => $data['status']])
            ->with('status', 'Support request updated.');
    }
}
