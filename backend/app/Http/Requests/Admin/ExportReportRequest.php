<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Support\AdminAuthorization as Admin;

/**
 * A report export for a period; needs the export ability rather than the view one.
 */
class ExportReportRequest extends ReportPeriodRequest
{
    protected function ability(): string
    {
        return Admin::REPORTS_EXPORT;
    }
}
