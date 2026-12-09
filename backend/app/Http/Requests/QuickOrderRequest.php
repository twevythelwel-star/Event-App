<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** A 1-tap mid-event food order (quote or place): dish quantities, an optional table and a retry-safe key. */
class QuickOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:30'],
            'items.*' => ['integer', 'min:0', 'max:20'],
            'table' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9 \-]+$/'],
            'idempotency_key' => ['nullable', 'uuid'],
        ];
    }

    /** @return array<string, int> menu item id => quantity (zeros dropped) */
    public function quantities(): array
    {
        return collect((array) $this->validated('items'))->map(fn ($q) => (int) $q)
            ->filter(fn (int $q) => $q > 0)->mapWithKeys(fn (int $q, $id) => [(string) $id => $q])->all();
    }

    public function table(): ?string
    {
        $table = trim((string) $this->validated('table', ''));

        return $table === '' ? null : $table;
    }
}
