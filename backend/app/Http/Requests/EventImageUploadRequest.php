<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The placement fields shared by a host's event image uploads: a focal point and an optional crop, all as
 * percentages of the image. Which events the host may change is decided by the service the controller calls.
 */
abstract class EventImageUploadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    protected function placementRules(): array
    {
        return [
            'position_x' => ['sometimes', 'integer', 'between:0,100'],
            'position_y' => ['sometimes', 'integer', 'between:0,100'],
            'crop_x' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100'],
            'crop_y' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100'],
            'crop_width' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
            'crop_height' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    /** The focal point on one axis ('x' or 'y'), centred when not sent. */
    public function focalPoint(string $axis): int
    {
        return (int) $this->validated('position_'.$axis, 50);
    }

    /**
     * The crop, only when all four edges were sent.
     *
     * @return array{x: int, y: int, width: int, height: int}|null
     */
    public function crop(): ?array
    {
        $data = $this->validated();
        if (! isset($data['crop_x'], $data['crop_y'], $data['crop_width'], $data['crop_height'])) {
            return null;
        }

        return [
            'x' => (int) $data['crop_x'],
            'y' => (int) $data['crop_y'],
            'width' => (int) $data['crop_width'],
            'height' => (int) $data['crop_height'],
        ];
    }
}
