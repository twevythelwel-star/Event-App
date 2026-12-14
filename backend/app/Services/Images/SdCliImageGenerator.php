<?php

declare(strict_types=1);

namespace App\Services\Images;

use Symfony\Component\Process\Process;

/**
 * Generates images with a local stable-diffusion.cpp binary (sd-cli) — offline, no per-image cost.
 * The binary and model paths come from config/image_generation.php; a missing binary or model
 * fails the job immediately with a clear reason rather than hanging the queue.
 */
class SdCliImageGenerator implements ImageGenerator
{
    public function generate(string $prompt, array $params = []): string
    {
        $cfg = (array) config('image_generation.sd_cli', []);
        $binary = (string) ($cfg['binary'] ?? '');
        $model = (string) ($cfg['model'] ?? '');
        if ($binary === '' || ! is_file($binary)) {
            throw new \RuntimeException('Image generation is not configured: sd-cli binary not found.');
        }
        if ($model === '' || ! is_file($model)) {
            throw new \RuntimeException('Image generation is not configured: model file not found.');
        }

        $output = $params['output_path'] ?? $this->tempOutputPath();
        @mkdir(dirname($output), 0775, true);

        $command = [
            $binary,
            '-m', $model,
            '-o', $output,
            '-p', $prompt,
            '-n', (string) ($params['negative_prompt'] ?? $cfg['negative_prompt'] ?? ''),
            '-W', (string) (int) ($params['width'] ?? $cfg['width'] ?? 1024),
            '-H', (string) (int) ($params['height'] ?? $cfg['height'] ?? 768),
            '--steps', (string) (int) ($params['steps'] ?? $cfg['steps'] ?? 20),
            '--cfg-scale', (string) ($params['cfg_scale'] ?? $cfg['cfg_scale'] ?? 7),
            // sd-cli seeds every run with 42, so the same brief would always give the same picture.
            '--seed', (string) (int) ($params['seed'] ?? random_int(1, 2_147_483_647)),
        ];
        $vae = (string) ($cfg['vae'] ?? '');
        if ($vae !== '' && is_file($vae)) {
            array_push($command, '--vae', $vae);
        }
        foreach (['sampling_method' => '--sampling-method', 'scheduler' => '--scheduler'] as $key => $flag) {
            $value = (string) ($params[$key] ?? $cfg[$key] ?? '');
            if ($value !== '') {
                array_push($command, $flag, $value);
            }
        }
        if ($params['vae_on_cpu'] ?? $cfg['vae_on_cpu'] ?? true) {
            $command[] = '--vae-on-cpu';
        }

        $process = new Process($command, base_path(), null, null, (float) ($cfg['timeout'] ?? 900));
        $process->run();

        if (! $process->isSuccessful() || ! is_file($output) || filesize($output) === 0) {
            $tail = trim((string) $process->getErrorOutput()) ?: trim((string) $process->getOutput());
            @unlink($output);
            throw new \RuntimeException('Image generation failed: '.mb_strimwidth($tail !== '' ? $tail : 'no output file', 0, 400, '…'));
        }

        return $output;
    }

    private function tempOutputPath(): string
    {
        return storage_path('app/'.(string) config('image_generation.work_dir', 'image-generation').'/'.bin2hex(random_bytes(8)).'.png');
    }
}
