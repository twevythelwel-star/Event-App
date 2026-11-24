<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\EventPassProduct;
use App\Models\Organizer;
use App\Models\PassPurchase;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\EventManagementService;
use App\Services\Passes\PassService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Host management for membership / season / multi-event passes.
 * Passes are organizer-scoped: a product defines a validity window, and each
 * issued credential admits its holder once per covered event. Issuance is
 * host-driven for now — paid self-serve checkout plugs into `order_id` later.
 */
class HostPassController extends Controller
{
    public function index(Request $request): View
    {
        $orgIds = $this->manageableIds($request);
        $organizers = $orgIds === null
            ? Organizer::orderBy('name')->get()
            : Organizer::whereIn('id', $orgIds)->orderBy('name')->get();

        $products = EventPassProduct::whereIn('organizer_id', $organizers->pluck('id'))
            ->withCount(['purchases' => fn ($q) => $q->where('status', 'active')])
            ->with(['organizer:id,name'])->latest()->get();

        $recentPurchases = PassPurchase::whereIn('organizer_id', $organizers->pluck('id'))
            ->with(['product:id,name', 'holder:id,name,email'])->latest()->limit(25)->get();

        return view('host.passes', compact('organizers', 'products', 'recentPurchases'));
    }

    public function storeProduct(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'organizer_id' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'price_minor' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'currency' => ['nullable', 'string', 'size:3'],
            'valid_from' => ['required', 'date'],
            'valid_until' => ['required', 'date', 'after_or_equal:valid_from'],
            'max_redemptions' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);
        $this->assertManages($request, $data['organizer_id']);

        EventPassProduct::create([
            'organizer_id' => $data['organizer_id'],
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'price_minor' => (int) ($data['price_minor'] ?? 0),
            'currency' => strtoupper($data['currency'] ?? 'USD'),
            'valid_from' => $data['valid_from'],
            'valid_until' => $data['valid_until'],
            'max_redemptions' => $data['max_redemptions'] ?? null,
            'is_active' => true,
        ]);

        AuditLogService::log(action: 'pass_product_created', targetEntity: 'event_pass_products',
            targetId: (string) $data['organizer_id'], details: "Pass product \"{$data['name']}\" created.",
            actor: $request->user(), organizerId: $data['organizer_id']);

        return back()->with('status', 'Pass product created.');
    }

    public function toggleProduct(Request $request, string $product): RedirectResponse
    {
        $row = EventPassProduct::findOrFail($product);
        $this->assertManages($request, (string) $row->organizer_id);
        $row->forceFill(['is_active' => ! $row->is_active])->save();

        return back()->with('status', $row->is_active ? 'Pass product activated.' : 'Pass product deactivated — existing passes still work until revoked individually.');
    }

    public function issue(Request $request, string $product): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:190']]);
        $productModel = EventPassProduct::findOrFail($product);
        $this->assertManages($request, (string) $productModel->organizer_id);
        abort_unless($productModel->is_active, 422);

        $holder = User::where('email', $data['email'])->first();
        if (! $holder) {
            return back()->withErrors(['email' => 'No EVENTBite account uses that email. The attendee must register first.']);
        }

        $purchase = app(PassService::class)->issue($productModel, $holder, $request->user());

        AuditLogService::log(action: 'pass_issued', targetEntity: 'pass_purchases', targetId: (string) $purchase->id,
            details: "Pass \"{$productModel->name}\" issued to {$holder->email}.",
            actor: $request->user(), organizerId: (string) $productModel->organizer_id);

        return back()->with('status', "Pass issued to {$holder->name} — they can find it in My wallet.");
    }

    public function revoke(Request $request, string $purchase): RedirectResponse
    {
        $row = PassPurchase::findOrFail($purchase);
        $this->assertManages($request, (string) $row->organizer_id);
        $row->forceFill(['status' => 'revoked'])->save();

        AuditLogService::log(action: 'pass_revoked', targetEntity: 'pass_purchases', targetId: (string) $row->id,
            details: 'Pass credential revoked.', actor: $request->user(), organizerId: (string) $row->organizer_id);

        return back()->with('status', 'Pass revoked — it will be rejected at the gate.');
    }

    /** @return Collection<int, string>|null */
    private function manageableIds(Request $request)
    {
        return app(EventManagementService::class)->manageableOrganizerIds($request->user());
    }

    private function assertManages(Request $request, string $organizerId): void
    {
        $ids = $this->manageableIds($request);
        abort_unless($ids === null || $ids->contains($organizerId), 403);
    }
}
