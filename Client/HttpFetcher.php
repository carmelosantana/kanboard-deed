<?php

namespace Kanboard\Plugin\Deed\Client;

use Closure;
use RuntimeException;
use Throwable;

class HttpFetcher
{
    private const MAX_BODY_BYTES = 1024 * 1024;
    private const MAX_REDIRECTS = 2;
    private const HOST_INTERVAL = 2.0;
    private const TIMEOUT = 10;
    /** Test stacks only: the one local server every request goes to instead (see fixtureUrlFromEnvironment). */
    public const FIXTURE_ENV = 'DEED_FIXTURE_URL';

    private readonly Closure $transfer;
    private readonly Closure $clock;
    private readonly Closure $sleeper;
    /** @var array<string, true> */
    private array $activeHosts = [];
    /** @var array<string, float|null> */
    private array $completedAt = [];
    private ?float $deadline = null;

    /**
     * The transfer executes cURL options, invokes their callbacks and returns
     * the HTTP status. The clock and sleeper use seconds.
     *
     * With a fixture URL (test stacks only), every request goes to that one server instead, the registry host kept as
     * the first path segment: https://rdap.example/domain/x becomes <fixture>/rdap.example/domain/x. The registry URL is
     * checked as before, but nothing is looked up or sent anywhere else. Empty or null means off.
     */
    public function __construct(
        private readonly string $version,
        private readonly string $applicationUrl,
        private readonly Resolver $resolver = new Resolver(),
        ?Closure $transfer = null,
        ?Closure $clock = null,
        ?Closure $sleeper = null,
        private readonly ?string $fixtureUrl = null
    ) {
        $this->transfer = $transfer ?? $this->executeCurl(...);
        $this->clock = $clock ?? static fn (): float => microtime(true);
        $this->sleeper = $sleeper ?? static fn (float $seconds) => usleep((int) ceil($seconds * 1000000));
    }

    /**
     * DEED_FIXTURE_URL from the process environment only (php-fpm passes it with an env[] line), never from a request
     * or a setting, so only whoever runs the server can turn it on. Null when unset or empty.
     */
    public static function fixtureUrlFromEnvironment(): ?string
    {
        $value = getenv(self::FIXTURE_ENV, true);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Run $work with one time limit across all its requests. Past it, a fetch fails with deadline_exceeded.
     * A name lookup cannot be cut short, so the last one may run a little over.
     */
    public function within(float $seconds, Closure $work): mixed
    {
        $this->deadline = ($this->clock)() + $seconds;
        try {
            return $work();
        } finally {
            $this->deadline = null;
        }
    }

    /** @param array<string, string> $headers Optional cache validators. */
    public function fetch(string $url, array $headers = []): HttpResponse
    {
        $requestHeaders = ['Accept: application/rdap+json, application/json'];
        $headers = array_change_key_case($headers);
        foreach (['If-None-Match', 'If-Modified-Since'] as $name) {
            $value = $headers[strtolower($name)] ?? null;
            if ($value !== null) {
                if (preg_match('/[\x00-\x1f\x7f]/', $value)) {
                    throw new RuntimeException('invalid_header');
                }
                $requestHeaders[] = $name.': '.$value;
            }
        }

        $fixture = $this->fixtureOrigin();
        for ($redirects = 0; ; ++$redirects) {
            [$url, $host, $port] = $this->httpsTarget($url);
            $this->remaining();
            if ($fixture === null) {
                $response = $this->request($url, $host, $port, $this->checkedAddress($host), $requestHeaders, CURLPROTO_HTTPS);
            } else {
                $authority = $host.($port === 443 ? '' : ':'.$port);
                $target = $fixture.'/'.$authority.substr($url, strlen('https://'.$authority));
                $response = $this->request($target, $host, $port, null, $requestHeaders, CURLPROTO_HTTP | CURLPROTO_HTTPS);
            }
            $location = $response->header('Location');
            if (!in_array($response->status, [301, 302, 303, 307, 308], true) || $location === null) {
                return $response;
            }
            if ($redirects === self::MAX_REDIRECTS) {
                throw new RuntimeException('too_many_redirects');
            }
            $url = $this->redirectUrl($url, $location);
        }
    }

    /** The fixture's scheme, host and port, null when off; anything more than an origin fails closed. */
    private function fixtureOrigin(): ?string
    {
        if ($this->fixtureUrl === null || $this->fixtureUrl === '') {
            return null;
        }
        $parts = preg_match('/[\x00-\x20\x7f\\\\]/', $this->fixtureUrl) ? false : parse_url($this->fixtureUrl);
        $scheme = strtolower(is_array($parts) ? ($parts['scheme'] ?? '') : '');
        if (!is_array($parts) || !in_array($scheme, ['http', 'https'], true) || empty($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || !in_array($parts['path'] ?? '/', ['', '/'], true)) {
            throw new RuntimeException('invalid_fixture_url');
        }

        return $scheme.'://'.strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /** @return array{string, string, int} Canonical URL, host and port. */
    private function httpsTarget(string $url): array
    {
        if (preg_match('/[\x00-\x20\x7f]/', $url) || str_contains($url, "\\")) {
            throw new RuntimeException('invalid_url');
        }

        $parts = parse_url($url);
        if ($parts === false || strtolower($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            throw new RuntimeException('invalid_url');
        }

        $host = strtolower($parts['host']);
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $ip = substr($host, 1, -1);
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                throw new RuntimeException('invalid_url');
            }
            $host = '['.inet_ntop(inet_pton($ip)).']';
        } else {
            $host = str_ends_with($host, '.') ? substr($host, 0, -1) : $host;
            if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
                && (filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
                    || str_ends_with($host, '.')
                    // Reject alternate numeric spellings that cURL could interpret as IPv4 literals.
                    || preg_match('/^(?:0x[0-9a-f]*|[0-9]+)(?:\.(?:0x[0-9a-f]*|[0-9]+))*$/D', $host))) {
                throw new RuntimeException('invalid_url');
            }
        }

        $port = $parts['port'] ?? 443;
        if ($port === 0) {
            throw new RuntimeException('invalid_url');
        }
        $authority = 'https://'.$host.($port === 443 ? '' : ':'.$port);
        $path = $this->normalisePath($parts['path'] ?? '/');
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';

        return [$authority.$path.$query, $host, $port];
    }

    private function checkedAddress(string $host): string
    {
        $literal = trim($host, '[]');
        $addresses = filter_var($literal, FILTER_VALIDATE_IP) !== false ? [$literal] : $this->resolver->resolve($host);
        if ($addresses === []) {
            throw new RuntimeException('unresolved_host');
        }

        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
                throw new RuntimeException('blocked_address');
            }
            $bytes = inet_pton($address);
            $firstByte = ord($bytes[0]);
            $isIpv4 = strlen($bytes) === 4;
            // PHP's global-range filter omits these special-use ranges.
            $blockedIpv4 = $isIpv4 && ($firstByte >= 224 || str_starts_with($bytes, "\xc0\x58\x63"));
            $blockedIpv6 = !$isIpv4 && (($firstByte & 0xe0) !== 0x20 || str_starts_with($bytes, "\x3f\xff"));
            if ($blockedIpv4 || $blockedIpv6) {
                throw new RuntimeException('blocked_address');
            }
        }

        return $addresses[0];
    }

    /** A null address means the fixture: no DNS pin. $host still keys the per-server spacing. */
    private function request(string $url, string $host, int $port, ?string $address, array $requestHeaders, int $protocols): HttpResponse
    {
        $body = '';
        $headers = [];
        $bodyTooLarge = false;
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => $protocols,
            CURLOPT_PROXY => '',
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_USERAGENT => 'Kanboard-Deed/'.$this->version.' (+'.$this->applicationUrl.')',
            CURLOPT_HTTPHEADER => $requestHeaders,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $headers = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[strtolower($name)] = trim($value, " \t\r\n");
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$bodyTooLarge): int {
                if (strlen($body) + strlen($chunk) > self::MAX_BODY_BYTES) {
                    $bodyTooLarge = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        // IP literals already identify the checked destination without a DNS override.
        if ($address !== null && filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) === false) {
            $pinnedAddress = str_contains($address, ':') ? '['.$address.']' : $address;
            $options[CURLOPT_RESOLVE] = [$host.':'.$port.':'.$pinnedAddress];
        }

        if (isset($this->activeHosts[$host])) {
            throw new RuntimeException('host_request_in_progress');
        }
        $this->activeHosts[$host] = true;
        try {
            if (array_key_exists($host, $this->completedAt)) {
                $last = $this->completedAt[$host];
                $elapsed = $last === null ? 0.0 : max(0.0, ($this->clock)() - $last);
                if ($elapsed < self::HOST_INTERVAL) {
                    $this->remaining(self::HOST_INTERVAL - $elapsed);
                    ($this->sleeper)(self::HOST_INTERVAL - $elapsed);
                }
            }
            $remaining = $this->remaining();
            if ($remaining !== null) {
                unset($options[CURLOPT_TIMEOUT]);
                $options[CURLOPT_TIMEOUT_MS] = (int) (min(self::TIMEOUT, $remaining) * 1000);
            }
            $status = ($this->transfer)($options);
        } catch (RuntimeException $error) {
            if ($bodyTooLarge) {
                throw new RuntimeException('body_too_large', 0, $error);
            }
            $this->remaining();
            throw $error;
        } finally {
            try {
                $completedAt = ($this->clock)();
            } catch (Throwable) {
                // Preserve the transfer outcome and wait the full interval next time.
                $completedAt = null;
            }
            $this->completedAt[$host] = $completedAt;
            unset($this->activeHosts[$host]);
        }

        return new HttpResponse($status, $body, $headers, $completedAt === null ? null : (int) $completedAt);
    }

    /** Seconds left after $wait, or null without a deadline. */
    private function remaining(float $wait = 0): ?float
    {
        if ($this->deadline === null) {
            return null;
        }
        $remaining = $this->deadline - ($this->clock)() - $wait;
        // Under a millisecond would reach cURL as 0, which means no limit.
        if ($remaining < 0.001) {
            throw new RuntimeException('deadline_exceeded');
        }

        return $remaining;
    }

    private function executeCurl(array $options): int
    {
        $curl = curl_init();
        if ($curl === false) {
            throw new RuntimeException('http_transfer_failed');
        }

        if (!curl_setopt_array($curl, $options) || curl_exec($curl) === false) {
            throw new RuntimeException('http_transfer_failed');
        }

        return curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    }

    private function redirectUrl(string $url, string $location): string
    {
        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $location)) {
            return $location;
        }
        if (str_starts_with($location, '//')) {
            return 'https:'.$location;
        }

        $parts = parse_url($url);
        $origin = 'https://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        if ($location === '' || str_starts_with($location, '#')) {
            return $url;
        }
        if (str_starts_with($location, '?')) {
            return $origin.$parts['path'].$location;
        }
        if (str_starts_with($location, '/')) {
            return $origin.$location;
        }

        $directory = substr($parts['path'], 0, strrpos($parts['path'], '/') + 1);
        return $origin.$directory.$location;
    }

    private function normalisePath(string $path): string
    {
        $segments = [];
        foreach (explode('/', substr($path, 1)) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '.') {
                $segments[] = $segment;
            }
        }
        if (str_ends_with($path, '/.') || str_ends_with($path, '/..')) {
            $segments[] = '';
        }

        return '/'.implode('/', $segments);
    }
}
