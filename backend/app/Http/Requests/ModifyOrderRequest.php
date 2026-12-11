<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Order;
use App\Services\OrderPlacementService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * A customer changing their own order (items, pickup window, dietary needs). Only the customer who placed the order,
 * or a system admin, modifies it here; hosts use the operations endpoints for corrections. Anyone else, or an unknown
 * order, gets the same 404 the controller returned, before validation.
 */
class ModifyOrderRequest extends FormRequest
{
    private ?Order $ownedOrder = null;

    public function authorize(): bool
    {
        $this->ownedOrder = Order::withoutGlobalScopes()->whereKey((string) $this->route('order'))->first();

        return $this->ownedOrder !== null && app(OrderPlacementService::class)->isUserAuthorizedForOrder($this->ownedOrder, $this->user());
    }

    protected function failedAuthorization(): never
    {
        throw new HttpResponseException(response()->json(['error' => 'Order not found.'], 404));
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'items' => ['sometimes', 'array', 'max:60'],
            'items.*.order_item_id' => ['nullable', 'string', 'max:64'],
            'items.*.menu_item_id' => ['nullable', 'string', 'max:64'],
            'items.*.quantity' => ['required', 'integer', 'min:0', 'max:20'],
            'items.*.selected_choices' => ['nullable', 'array'],
            'items.*.removed_ingredients' => ['nullable', 'array', 'max:30'],
            'items.*.removed_ingredients.*' => ['string', 'max:60'],
            'items.*.custom_donation_amount' => ['nullable'],
            'items.*.special_instructions' => ['nullable', 'string', 'max:300'],
            'pickup_window' => ['sometimes', 'nullable', 'string', 'max:11'],
            'dietary_requirements' => ['sometimes', 'nullable', 'array', 'max:20'],
            'dietary_requirements.*' => ['string', 'max:40'],
            'reason' => ['nullable', 'string', 'max:300'],
        ];
    }

    public function order(): Order
    {
        return $this->ownedOrder ?? throw new \LogicException('The order is loaded when the request is authorized.');
    }
}
