<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Compliance\ComplianceAuthority;
use App\Models\Compliance\ComplianceRequirement;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Auth\Access\Response;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A review step on an authority or requirement (submit, approve, request changes, reset) with an optional comment.
 * An unknown record answers 404 before the gate; approving needs the approve ability, the other steps the edit one.
 */
class TransitionComplianceRecordRequest extends AdminAbilityRequest
{
    private ComplianceAuthority|ComplianceRequirement|null $reviewedRecord = null;

    public function record(): ComplianceAuthority|ComplianceRequirement
    {
        return $this->reviewedRecord ??= ComplianceRecordRequest::findRecord((string) $this->route('type'), (int) $this->route('id'));
    }

    protected function ability(): string
    {
        return $this->route('action') === 'approve' ? Admin::COMPLIANCE_APPROVE : Admin::COMPLIANCE_EDIT;
    }

    public function authorize(): Response
    {
        $this->record();

        return parent::authorize();
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'comment' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
