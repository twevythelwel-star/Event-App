<?php

declare(strict_types=1);

namespace App\Services\AI;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Thin, defensive wrapper around the configured chat-completion provider.
 *
 * Every call is optional by design: when the provider is disabled, unconfigured
 * or failing, complete() returns null and callers serve their deterministic
 * fallback instead — the co-pilot never hard-fails because the AI is down.
 * Answers are cached by a hash of purpose + prompt so repeated identical
 * requests do not bill the provider twice.
 */
final class AICoPilotService
{
    /**
     * Whether a remote provider is configured and enabled.
     */
    public function available(): bool
    {
        if (! config('ai.enabled', true)) {
            return false;
        }

        return match ((string) config('ai.provider', 'null')) {
            'openai' => filled(config('ai.openai.api_key')),
            'anthropic' => filled(config('ai.anthropic.api_key')),
            default => false,
        };
    }

    /**
     * The active provider name ("openai", "anthropic", or "none").
     */
    public function provider(): string
    {
        return $this->available() ? (string) config('ai.provider') : 'none';
    }

    /**
     * Ask the model for a completion.
     *
     * @param  array{json?: bool, max_tokens?: int, temperature?: float}  $options
     * @return string|null The model's text, or null when unavailable/failed.
     */
    public function complete(string $purpose, string $systemPrompt, string $userPrompt, array $options = []): ?string
    {
        if (! $this->available()) {
            return null;
        }

        $ttl = (int) config('ai.cache_ttl', 3600);
        if ($ttl > 0) {
            $cacheKey = 'ai:copilot:'.sha1($purpose.'|'.$systemPrompt.'|'.$userPrompt.'|'.json_encode($options));
            $cached = Cache::store((string) config('ai.cache_store', 'file'))->get($cacheKey);
            if (is_string($cached)) {
                return $cached;
            }
        } else {
            $cacheKey = null;
        }

        try {
            $text = match ($this->provider()) {
                'openai' => $this->openAiComplete($systemPrompt, $userPrompt, $options),
                'anthropic' => $this->anthropicComplete($systemPrompt, $userPrompt, $options),
                default => null,
            };
        } catch (\Throwable $e) {
            Log::warning('AI co-pilot request failed', [
                'purpose' => $purpose,
                'provider' => $this->provider(),
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if ($text === null || $text === '') {
            return null;
        }

        if ($cacheKey !== null) {
            Cache::store((string) config('ai.cache_store', 'file'))->put($cacheKey, $text, $ttl);
        }

        return $text;
    }

    /**
     * Ask for a JSON object; returns the decoded array or null on any failure.
     *
     * @return array<string, mixed>|null
     */
    public function completeJson(string $purpose, string $systemPrompt, string $userPrompt, array $options = []): ?array
    {
        $options['json'] = true;
        $text = $this->complete($purpose, $systemPrompt, $userPrompt, $options);
        if ($text === null) {
            return null;
        }

        // Models sometimes wrap JSON in prose or code fences — extract the object.
        if (preg_match('/\{.*\}/s', $text, $m)) {
            $decoded = json_decode($m[0], true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        Log::warning('AI co-pilot returned non-JSON output', ['purpose' => $purpose]);

        return null;
    }

    /**
     * @param  array{json?: bool, max_tokens?: int, temperature?: float}  $options
     */
    private function openAiComplete(string $systemPrompt, string $userPrompt, array $options): ?string
    {
        $payload = [
            'model' => (string) config('ai.openai.model', 'gpt-4o-mini'),
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userPrompt],
            ],
            'temperature' => $options['temperature'] ?? 0.6,
            'max_tokens' => $options['max_tokens'] ?? 1600,
        ];
        if (! empty($options['json'])) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        $response = Http::withToken((string) config('ai.openai.api_key'))
            ->acceptJson()
            ->timeout((int) config('ai.timeout', 20))
            ->retry(2, 400, throw: false)
            ->post(rtrim((string) config('ai.openai.base_url'), '/').'/chat/completions', $payload);

        if (! $response->successful()) {
            Log::warning('AI provider returned an error', [
                'provider' => 'openai',
                'status' => $response->status(),
            ]);

            return null;
        }

        return $response->json('choices.0.message.content');
    }

    /**
     * @param  array{json?: bool, max_tokens?: int, temperature?: float}  $options
     */
    private function anthropicComplete(string $systemPrompt, string $userPrompt, array $options): ?string
    {
        $payload = [
            'model' => (string) config('ai.anthropic.model', 'claude-sonnet-4-5'),
            'system' => $systemPrompt,
            'messages' => [['role' => 'user', 'content' => $userPrompt]],
            'max_tokens' => $options['max_tokens'] ?? (int) config('ai.anthropic.max_tokens', 1500),
            'temperature' => $options['temperature'] ?? 0.6,
        ];

        $response = Http::withToken((string) config('ai.anthropic.api_key'))
            ->acceptJson()
            ->withHeaders(['anthropic-version' => (string) config('ai.anthropic.api_version', '2023-06-01')])
            ->timeout((int) config('ai.timeout', 20))
            ->retry(2, 400, throw: false)
            ->post(rtrim((string) config('ai.anthropic.base_url'), '/').'/messages', $payload);

        if (! $response->successful()) {
            Log::warning('AI provider returned an error', [
                'provider' => 'anthropic',
                'status' => $response->status(),
            ]);

            return null;
        }

        $content = $response->json('content.0.text');

        return is_string($content) ? $content : null;
    }
}
