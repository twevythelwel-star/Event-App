<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Receives browser CSP violation reports (Content-Security-Policy-Report-Only).
 * The payload is untrusted browser-generated JSON; we log a bounded summary so
 * enforcement can be enabled once legitimate violations are understood.
 */
class CspReportController extends Controller
{
    public function store(Request $request): Response
    {
        $payload = $request->json()->all();

        // Browsers send either {"csp-report": {...}} or a reports array.
        $report = $payload['csp-report'] ?? $payload['reports'][0]['body'] ?? $payload;

        Log::warning('csp.violation', [
            'directive' => $report['violated-directive'] ?? $report['effectiveDirective'] ?? null,
            'blocked_uri' => $report['blocked-uri'] ?? $report['blockedURL'] ?? null,
            'document_uri' => $report['document-uri'] ?? $report['documentURL'] ?? null,
            'source_file' => $report['source-file'] ?? $report['sourceFile'] ?? null,
            'line_number' => $report['line-number'] ?? $report['lineNumber'] ?? null,
            'user_agent' => substr((string) $request->userAgent(), 0, 200),
        ]);

        return response()->noContent();
    }
}
