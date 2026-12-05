<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AccountType;
use App\Models\OrganizerUser;
use App\Services\Pricing\HostTaxSummary;
use App\Services\TenantContext;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Year-end sales and tax summary across all of a host's events, with a CSV
 * export for their accountant. Scoped like the host dashboard: the active
 * organizer workspace, else every organizer the host belongs to.
 */
class HostTaxSummaryController extends Controller
{
    public function __construct(private readonly HostTaxSummary $summary) {}

    public function index(Request $request): View
    {
        $year = $this->year($request);

        return view('host.tax-summary', [
            'report' => $this->summary->forYear($this->organizerIds($request), $year),
            'years' => range((int) now()->year, (int) now()->year - 5),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $year = $this->year($request);
        $report = $this->summary->forYear($this->organizerIds($request), $year);

        return response()->streamDownload(function () use ($report): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Sales & tax summary', $report['year']]);
            fputcsv($out, ['Generated', now()->toDateTimeString()]);
            fputcsv($out, ['Amounts are in minor units (cents). Sales are counted by order date; refunds by the date issued.']);
            foreach ($report['currencies'] as $currency => $data) {
                fputcsv($out, []);
                fputcsv($out, [$currency]);
                fputcsv($out, ['Month', 'Orders', 'Gross sales', 'Tax collected', 'Fees', 'Refunds', 'Net']);
                foreach ($data['months'] as $row) {
                    fputcsv($out, [$row['month'], $row['orders'], $row['gross'], $row['tax'], $row['fees'], $row['refunds'], $row['net']]);
                }
                $total = $data['total'];
                fputcsv($out, ['Total', $total['orders'], $total['gross'], $total['tax'], $total['fees'], $total['refunds'], $total['net']]);
                fputcsv($out, []);
                fputcsv($out, ['Tax line', 'Rate (%)', 'Taxable amount', 'Tax collected']);
                foreach ($data['tax_lines'] as $line) {
                    fputcsv($out, [$line['label'], $line['rate_bp'] !== null ? $line['rate_bp'] / 100 : '', $line['basis'], $line['amount']]);
                }
            }
            fclose($out);
        }, "tax-summary-{$year}.csv", ['Content-Type' => 'text/csv']);
    }

    private function year(Request $request): int
    {
        $validated = $request->validate(['year' => ['nullable', 'integer', 'min:2000', 'max:'.((int) now()->year + 1)]]);

        return (int) ($validated['year'] ?? now()->year);
    }

    /**
     * @return list<string>|null
     */
    private function organizerIds(Request $request): ?array
    {
        $user = $request->user();
        $isAdmin = $user->hasRole(AccountType::SYSTEM_ADMIN);
        abort_unless($isAdmin || $user->hasRole(AccountType::EVENT_HOST), 403);

        $tenantId = TenantContext::id();
        if ($tenantId) {
            abort_unless($isAdmin || OrganizerUser::where('organizer_id', $tenantId)->where('user_id', $user->id)->where('is_active', true)->exists(), 403);

            return [(string) $tenantId];
        }

        if ($isAdmin) {
            return null;
        }

        return OrganizerUser::where('user_id', $user->id)->where('is_active', true)->pluck('organizer_id')->map('strval')->all();
    }
}
