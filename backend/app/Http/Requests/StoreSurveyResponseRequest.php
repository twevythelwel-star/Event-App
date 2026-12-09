<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Order;
use App\Services\Surveys\PostEventSurveyService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * An answer to the post-event NPS survey. The signed route is the proof of purchase, so there is no user check;
 * authorize() resolves the order the link was signed for and answers 404 for one that is gone or not eligible,
 * before the answer is validated, as the controller did.
 */
class StoreSurveyResponseRequest extends FormRequest
{
    private ?Order $surveyedOrder = null;

    /** The order the survey link was signed for, or a 404 when it is not (or no longer) eligible. */
    public static function eligibleOrderOrFail(string $orderId): Order
    {
        $order = Order::withoutGlobalScopes()->whereNull('deleted_at')
            ->whereIn('status', PostEventSurveyService::ELIGIBLE_STATUSES)
            ->with(['event' => fn ($q) => $q->withoutGlobalScopes()])->findOrFail($orderId);
        abort_if($order->event === null, 404);

        return $order;
    }

    public function authorize(): bool
    {
        $this->surveyedOrder = self::eligibleOrderOrFail((string) $this->route('order'));

        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'score' => ['required', 'integer', 'between:0,10'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function order(): Order
    {
        return $this->surveyedOrder ?? self::eligibleOrderOrFail((string) $this->route('order'));
    }
}
