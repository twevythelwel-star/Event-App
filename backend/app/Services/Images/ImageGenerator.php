<?php

declare(strict_types=1);

namespace App\Services\Images;

/**
 * Produces one image file for a generation job. Implementations must write a real image file
 * (JPEG/PNG/WebP) and return its absolute path; anything else is a generation failure.
 */
interface ImageGenerator
{
    /**
     * @param  array{width?: int, height?: int, steps?: int, cfg_scale?: float, negative_prompt?: string|null, model?: string|null}  $params
     * @return string Absolute path to the generated image file.
     */
    public function generate(string $prompt, array $params = []): string;
}
