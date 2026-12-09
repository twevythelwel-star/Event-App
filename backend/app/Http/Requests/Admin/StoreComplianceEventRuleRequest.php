<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Compliance\ComplianceEventRule;
use App\Models\Compliance\ComplianceJurisdiction;
use App\Models\Compliance\ComplianceRequirement;
use App\Support\AdminAuthorization as Admin;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * An event-checklist rule for one jurisdiction. Rules that need the validated values together (a local requirement
 * cannot be "not required", the source must be official or confirmed) stay with the controller.
 */
class StoreComplianceEventRuleRequest extends AdminAbilityRequest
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
        return [
            'topic' => ['required', Rule::in([...array_keys(ComplianceRequirement::TOPICS), 'local'])],
            'title' => ['required_if:topic,local', 'nullable', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:2000'],
            'effect' => ['required', Rule::in(array_keys(ComplianceEventRule::EFFECTS))],
            'location' => ['required', Rule::in(array_keys(ComplianceEventRule::LOCATIONS))],
            'include_descendants' => ['nullable', 'boolean'],
            'event_types' => ['nullable', 'array'], 'event_types.*' => ['string', 'max:128'],
            'food_modes' => ['nullable', 'array'], 'food_modes.*' => [Rule::in(array_keys(ComplianceEventRule::FOOD_MODES))],
            'alcohol_modes' => ['nullable', 'array'], 'alcohol_modes.*' => [Rule::in(array_keys(ComplianceEventRule::ALCOHOL_MODES))],
            'caterer' => ['nullable', Rule::in(['any', 'yes', 'no'])],
            'alcohol_vendor' => ['nullable', Rule::in(['any', 'yes', 'no'])],
            'requirement_id' => ['nullable', Rule::exists('compliance_requirements', 'id')->where('jurisdiction_id', $this->jurisdiction()->id)],
            'source_url' => ['required', 'url:https', 'max:500'],
            'source_title' => ['nullable', 'string', 'max:255'],
            'source_confirmed_official' => ['nullable', 'boolean'],
        ];
    }

    private function jurisdiction(): ComplianceJurisdiction
    {
        /** @var ComplianceJurisdiction */
        return $this->route('jurisdiction');
    }
}
