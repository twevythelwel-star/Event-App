<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Compliance\ComplianceJurisdiction;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A new authority (agency) for a jurisdiction, saved as a draft.
 */
class StoreComplianceAuthorityRequest extends ComplianceRecordRequest
{
    protected function ability(): string
    {
        return Admin::COMPLIANCE_EDIT;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var ComplianceJurisdiction $jurisdiction */
        $jurisdiction = $this->route('jurisdiction');

        return self::recordRules('authority', $jurisdiction);
    }
}
