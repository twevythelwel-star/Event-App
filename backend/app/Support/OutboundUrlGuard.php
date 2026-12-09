<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use InvalidArgumentException;

/**
 * Checks a URL an organizer gave us before the server sends anything to it (SSRF guard): https only, no
 * credentials in the URL, the standard port, and every address the host resolves to must be public. The
 * address that passed is returned so the request can be pinned to it (no DNS rebinding between check and send).
 */
final class OutboundUrlGuard
{
    /** @var (Closure(string): list<string>)|null test seam for DNS */
    private static ?Closure $resolver = null;

    /** @param  (Closure(string): list<string>)|null  $resolver */
    public static function resolveUsing(?Closure $resolver): void
    {
        self::$resolver = $resolver;
    }

    /**
     * @return array{host: string, port: int, ip: string}
     *
     * @throws InvalidArgumentException with a reason fit to show the organizer
     */
    public static function check(string $url): array
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])) {
            throw new InvalidArgumentException('Use a full https:// address.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('Leave usernames and passwords out of the address; sign requests with the webhook secret instead.');
        }
        $port = (int) ($parts['port'] ?? 443);
        if ($port !== 443) {
            throw new InvalidArgumentException('Webhooks are sent to the standard https port (443) only.');
        }
        $host = strtolower(trim((string) $parts['host'], '[]'));
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.internal') || str_ends_with($host, '.local')) {
            throw new InvalidArgumentException('That address points inside a private network.');
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : self::resolve($host);
        if ($addresses === []) {
            throw new InvalidArgumentException('That host name could not be found.');
        }
        foreach ($addresses as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                throw new InvalidArgumentException('That address points inside a private network.');
            }
        }

        return ['host' => $host, 'port' => $port, 'ip' => $addresses[0]];
    }

    /** @return list<string> */
    private static function resolve(string $host): array
    {
        if (self::$resolver !== null) {
            return (self::$resolver)($host);
        }
        $ips = gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (! empty($record['ipv6'])) {
                $ips[] = (string) $record['ipv6'];
            }
        }

        return array_values(array_unique($ips));
    }
}
