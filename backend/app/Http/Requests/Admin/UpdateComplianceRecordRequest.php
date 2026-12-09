<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Compliance\ComplianceAuthority;
use App\Models\Compliance\ComplianceRequirement;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Changes to an authority or requirement. The gate is asked first, then an unknown record answers 404, then the input
 * is validated against the record's jurisdiction, in the controller's order.
 */
class UpdateComplianceRecordRequest extends ComplianceRecordRequest
{
    protected function ability(): string
    {
        return Admin::COMPLIANCE_EDIT;
    }

    private ComplianceAuthority|ComplianceRequirement|null $editedRecord = null;

    public function record(): ComplianceAuthority|ComplianceRequirement
    {
        return $this->editedRecord ??= self::findRecord((string) $this->route('type'), (int) $this->route('id'));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return self::recordRules((string) $this->route('type'), $this->record()->jurisdiction);
    }
}
