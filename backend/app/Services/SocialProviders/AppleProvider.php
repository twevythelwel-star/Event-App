<?php

declare(strict_types=1);

namespace App\Services\SocialProviders;

use Illuminate\Support\Arr;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User;
use UnexpectedValueException;

/**
 * Sign in with Apple for Socialite, which has no Apple driver of its own.
 *
 * Apple returns the person's identity only in the id_token from its token
 * endpoint (there is no user-info endpoint). Because that token is fetched
 * directly from Apple over TLS with our client secret, its issuer, audience
 * and expiry are checked here (OpenID Connect Core §3.1.3.7) without fetching
 * Apple's signing keys. Asking for the name/email scopes makes Apple POST the
 * callback (response_mode=form_post); SocialAuthController::appleFormPost turns
 * that POST back into a same-site GET so the session and state check work.
 *
 * services.apple.client_secret is the ES256 client-secret JWT generated from
 * the Apple developer key (valid for up to six months).
 */
class AppleProvider extends AbstractProvider
{
    public const ISSUER = 'https://appleid.apple.com';

    /** @var list<string> */
    protected $scopes = ['name', 'email'];

    protected $scopeSeparator = ' ';

    protected function getAuthUrl($state): string
    {
        return $this->buildAuthUrlFromBase(self::ISSUER.'/auth/authorize', $state);
    }

    /**
     * @return array<string, mixed>
     */
    protected function getCodeFields($state = null): array
    {
        return array_merge(parent::getCodeFields($state), ['response_mode' => 'form_post']);
    }

    protected function getTokenUrl(): string
    {
        return self::ISSUER.'/auth/token';
    }

    public function user(): User
    {
        if ($this->user) {
            return $this->user;
        }

        if ($this->hasInvalidState()) {
            throw new InvalidStateException;
        }

        $response = $this->getAccessTokenResponse($this->getCode());

        $this->user = $this->mapUserToObject($this->getUserByToken((string) Arr::get($response, 'id_token', '')));

        return $this->user
            ->setToken((string) Arr::get($response, 'access_token', ''))
            ->setRefreshToken(Arr::get($response, 'refresh_token'))
            ->setExpiresIn(Arr::get($response, 'expires_in'));
    }

    /**
     * Read and check the claims of Apple's id_token.
     *
     * @param  string  $token  The id_token returned by Apple's token endpoint.
     * @return array{sub: string, email: ?string, email_verified: bool}
     */
    protected function getUserByToken($token): array
    {
        $segments = explode('.', (string) $token);
        if (count($segments) !== 3) {
            throw new UnexpectedValueException('Apple returned a malformed identity token.');
        }

        $claims = json_decode((string) base64_decode(strtr($segments[1], '-_', '+/'), true), true);
        if (! is_array($claims) || ! is_string($claims['sub'] ?? null) || $claims['sub'] === '') {
            throw new UnexpectedValueException('Apple returned an unreadable identity token.');
        }

        $audiences = (array) ($claims['aud'] ?? []);
        if (($claims['iss'] ?? null) !== self::ISSUER
            || ! in_array($this->clientId, $audiences, true)
            || (int) ($claims['exp'] ?? 0) < time()) {
            throw new UnexpectedValueException('Apple identity token failed issuer, audience or expiry checks.');
        }

        return [
            'sub' => $claims['sub'],
            'email' => is_string($claims['email'] ?? null) ? $claims['email'] : null,
            // Apple sends "true"/"false" strings or booleans; (bool) "false" would be true.
            'email_verified' => filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /**
     * @param  array{sub: string, email: ?string, email_verified: bool}  $user
     */
    protected function mapUserToObject(array $user): User
    {
        return (new User)->setRaw($user)->map([
            'id' => $user['sub'],
            'name' => null,
            'email' => $user['email'],
        ]);
    }
}
