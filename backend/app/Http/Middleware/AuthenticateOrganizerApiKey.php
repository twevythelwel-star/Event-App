<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Integrations\OrganizerApiKeyService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Organizer REST API: "Authorization: Bearer ebk_..." identifies one organizer; every query is limited to it.
 * Sets the request attributes organizer_api_key and api_organizer_id.
 */
class AuthenticateOrganizerApiKey
{
    public function __construct(private readonly OrganizerApiKeyService $keys) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->bearerToken();
        $key = $token !== '' ? $this->keys->authenticate($token) : null;
        if ($key === null) {
            return response()->json(['message' => 'A valid API key is required (Authorization: Bearer ebk_...).'], 401,
                ['WWW-Authenticate' => 'Bearer']);
        }

        $request->attributes->set('organizer_api_key', $key);
        $request->attributes->set('api_organizer_id', (string) $key->organizer_id);

        return $next($request);
    }
}
