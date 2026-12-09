<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Models\Compliance\ComplianceAuthority;
use App\Models\Compliance\ComplianceJurisdiction;
use App\Models\Compliance\ComplianceRequirement;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rule;

/**
 * The editable fields of a compliance authority or requirement. Requirements may only cite an authority of their
 * own jurisdiction or one above it.
 */
abstract class ComplianceRecordRequest extends AdminAbilityRequest
{
    /** The authority or requirement a route names; an unknown one answers 404. */
    public static function findRecord(string $type, int $id): ComplianceAuthority|ComplianceRequirement
    {
        return match ($type) {
            'authority' => ComplianceAuthority::findOrFail($id),
            'requirement' => ComplianceRequirement::findOrFail($id),
            default => abort(404),
        };
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public static function recordRules(string $type, ComplianceJurisdiction $jurisdiction): array
    {
        $url = ['nullable', 'url:https,http', 'max:500'];
        $common = [
            'source_url' => $url, 'source_title' => ['nullable', 'string', 'max:255'], 'source_confirmed_official' => ['nullable', 'boolean'],
            'effective_date' => ['nullable', 'date'], 'last_verified_date' => ['nullable', 'date', 'before_or_equal:today'],
            'next_review_date' => ['nullable', 'date', 'after:today'],
            'research_notes' => ['nullable', 'string', 'max:5000'], 'admin_notes' => ['nullable', 'string', 'max:5000'],
        ];

        return $common + ($type === 'authority' ? [
            'area' => ['required', Rule::in(array_keys(ComplianceAuthority::AREAS))],
            'name' => ['required', 'string', 'max:255'], 'role' => ['required', 'string', 'max:255'],
            'website_url' => $url, 'legislation_url' => $url, 'legislation_title' => ['nullable', 'string', 'max:255'],
        ] : [
            'authority_id' => ['nullable', Rule::exists('compliance_authorities', 'id')->whereIn('jurisdiction_id', collect($jurisdiction->lineage())->pluck('id')->all())],
            'summary' => ['nullable', 'string', 'max:5000'], 'value' => ['nullable', 'string', 'max:120'],
            'conditions' => ['nullable', 'string', 'max:5000'], 'required_documents' => ['nullable', 'string', 'max:5000'],
            'legislation_citation' => ['nullable', 'string', 'max:255'],
        ]);
    }

    /**
     * The validated fields; the "official source" box only changes when the form says it was shown.
     *
     * @return array<string, mixed>
     */
    public function recordData(): array
    {
        $data = $this->validated();
        if ($this->has('source_confirmed_official_submitted')) {
            $data['source_confirmed_official'] = $this->boolean('source_confirmed_official');
        }

        return $data;
    }
}
