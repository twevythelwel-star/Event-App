<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A partial update of a reward campaign: the same fields as creating one, but the name and points need only be
 * valid when they are sent.
 */
class UpdateRewardCampaignRequest extends StoreRewardCampaignRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'points_reward' => ['sometimes', 'required', 'integer', 'min:1', 'max:1000000'],
        ];
    }
}
