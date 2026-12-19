<?php

namespace Kanboard\Plugin\Deed\Test;

use Kanboard\Plugin\Deed\Client\HttpFetcher;
use Kanboard\Plugin\Deed\Client\Resolver;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class HttpFetcherTest extends TestCase
{
    private array $requests = [];
    private array $responses = [];
    private array $sleeps = [];
    private float $now = 1700000000;
    /** How long each stubbed transfer takes. */
    private float $seconds = 0;

    public static function blockedAddresses(): array
    {
        return array_map(static fn ($address) => [$address], [
            '127.0.0.1', '10.20.30.40', '172.31.1.1', '192.168.1.1', '169.254.1.1',
            '::1', 'fd00::1', 'fe80::1', '0.0.0.0', '100.64.0.1', '192.0.2.1',
            '192.88.99.1', '198.18.0.1', '239.1.1.1', '::ffff:10.0.0.1', 'ff02::1', '3fff::1',
        ]);
    }

    /** @dataProvider blockedAddresses */
    public function testRejectsNonpublicAddressEvenAlongsidePublicAddress(string $address): void
    {
        $fetcher = $this->fetcher(['rdap.example' => ['8.8.8.8', $address]]);

        $this->expectExceptionMessage('blocked_address');
        $fetcher->fetch('https://rdap.example/domain/example.com');
    }

    public static function unsafeUrls(): array
    {
        return [
            ['http://rdap.example/', 'invalid_url'],
            ['https://127.0.0.1/', 'blocked_address'],
            ['https://[::1]/', 'blocked_address'],
            ['https://rdap.example@elsewhere.example/', 'invalid_url'],
            ['https://2130706433/', 'invalid_url'],
            ['https://missing.example/', 'unresolved_host'],
        ];
    }

    /** @dataProvider unsafeUrls */
    public function testRejectsUnsafeUrl(string $url, string $error): void
    {
        $fetcher = $this->fetcher();

        $this->expectExceptionMessage($error);
        $fetcher->fetch($url);
    }

    public function testRechecksRedirectDestination(): void
    {
        $this->responses = [[302, ['Location: //private.example/']]];
        $fetcher = $this->fetcher(['private.example' => ['192.168.0.2']]);

        try {
            $fetcher->fetch('https://rdap.example/');
            self::fail('Expected the redirect destination to be rejected');
        } catch (RuntimeException $error) {
            self::assertSame('blocked_address', $error->getMessage());
            self::assertCount(1, $this->requests);
        }
    }

    public function testFollowsTwoRedirectsAndRefusesAThird(): void
    {
        $this->responses = [
            [301, ['Location: ../second/']],
            [307, ['Location: ?third']],
            [308, ['Location: /fourth']],
        ];

        try {
            $this->fetcher()->fetch('https://rdap.example/path/first');
            self::fail('Expected the third redirect to be rejected');
        } catch (RuntimeException $error) {
            self::assertSame('too_many_redirects', $error->getMessage());
            self::assertSame([
                'https://rdap.example/path/first',
                'https://rdap.example/second/',
                'https://rdap.example/second/?third',
            ], array_column($this->requests, CURLOPT_URL));
        }
    }

    public function testAcceptsOneMiBAndRejectsOneMoreByte(): void
    {
        $chunk = str_repeat('a', 512 * 1024);
        $this->responses = [[200, [], [$chunk, $chunk]], [200, [], [$chunk, $chunk, 'a']]];
        $fetcher = $this->fetcher();

        self::assertSame(1024 * 1024, strlen($fetcher->fetch('https://rdap.example/')->body));
        $this->expectExceptionMessage('body_too_large');
        $fetcher->fetch('https://rdap.example/');
    }

    public function testPinsCheckedAddressAndSetsCurlOptions(): void
    {
        $this->responses = [[304, ['ETag: "v1"']]];
        $response = $this->fetcher(['rdap.example' => ['2606:4700::1111']])->fetch(
            'https://RDAP.example:8443/',
            ['If-None-Match' => '"v1"', 'If-Modified-Since' => 'Tue, 14 Nov 2023 22:13:20 GMT']
        );

        $options = $this->requests[0];
        self::assertSame(['rdap.example:8443:[2606:4700::1111]'], $options[CURLOPT_RESOLVE]);
        self::assertFalse($options[CURLOPT_FOLLOWLOCATION]);
        self::assertSame(CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
        self::assertSame('', $options[CURLOPT_PROXY]);
        self::assertSame(10, $options[CURLOPT_TIMEOUT]);
        self::assertSame('Kanboard-Deed/1.0.0 (+https://board.example/)', $options[CURLOPT_USERAGENT]);
        self::assertSame([
            'Accept: application/rdap+json, application/json',
            'If-None-Match: "v1"',
            'If-Modified-Since: Tue, 14 Nov 2023 22:13:20 GMT',
        ], $options[CURLOPT_HTTPHEADER]);
        self::assertSame(304, $response->status);
        self::assertSame('"v1"', $response->header('etag'));
    }

    public function testReturnsRetryAfterAndSpacesRequestsPerHostWithinAnInstance(): void
    {
        $this->responses = [
            [429, ['Retry-After: 120']],
            [200, ['Retry-After: Tue, 14 Nov 2023 22:15:20 GMT']],
            [200],
        ];
        $fetcher = $this->fetcher(['other.example' => ['1.1.1.1']]);
        $first = $fetcher->fetch('https://RDAP.example/');
        $other = $fetcher->fetch('https://other.example/');

        self::assertSame(429, $first->status);
        self::assertSame(120, $first->retryAfter());
        self::assertSame(120, $other->retryAfter());
        self::assertSame([], $this->sleeps);

        $fetcher->fetch('https://rdap.example./');
        self::assertCount(1, $this->sleeps);
        self::assertGreaterThanOrEqual(2.0, $this->sleeps[0]);
    }

    public function testFetcherInstancesHaveIndependentRequestTiming(): void
    {
        $this->responses = [[200], [200]];
        $this->fetcher()->fetch('https://rdap.example/');
        $this->fetcher()->fetch('https://rdap.example/');

        self::assertSame([], $this->sleeps);
    }

    public function testCompletionClockFailurePreservesResponseAndTransferError(): void
    {
        $this->responses = [[200], [200, [], [str_repeat('a', 1024 * 1024 + 1)]]];
        $fetcher = $this->fetcher(clock: function (): float {
            if ($this->requests !== []) {
                throw new RuntimeException('clock_failed');
            }
            return $this->now;
        });

        self::assertSame(200, $fetcher->fetch('https://rdap.example/')->status);
        $this->expectExceptionMessage('body_too_large');
        $fetcher->fetch('https://rdap.example/');
    }

    public function testResolverKeepsIpv4WhenAaaaLookupFails(): void
    {
        $resolver = $this->getMockBuilder(Resolver::class)->onlyMethods(['lookupA', 'lookupAaaa'])->getMock();
        $resolver->expects(self::once())->method('lookupA')->with('rdap.example')->willReturn(['8.8.8.8']);
        $resolver->expects(self::once())->method('lookupAaaa')->with('rdap.example')->willReturn(false);

        self::assertSame(['8.8.8.8'], $resolver->resolve('rdap.example'));
    }

    public function testPublicIpv6LiteralNeedsNoDnsOverride(): void
    {
        $this->responses = [[200]];
        $this->fetcher()->fetch('https://[2606:4700:0:0:0:0:0:1111]/');

        self::assertSame('https://[2606:4700::1111]/', $this->requests[0][CURLOPT_URL]);
        self::assertArrayNotHasKey(CURLOPT_RESOLVE, $this->requests[0]);
    }

    /** Catches: a deadline checked only between fetches, which lets every redirect take the full 10 seconds. */
    public function testADeadlineStopsNineSlowHopsAndShortensTheLastTimeout(): void
    {
        $names = [];
        for ($hop = 0; $hop < 9; ++$hop) {
            $names["h$hop.example"] = ['8.8.8.8'];
            $this->responses[] = [302, ['Location: https://h'.($hop + 1).'.example/']];
        }
        $this->seconds = 9.5;
        $fetcher = $this->fetcher($names);
        $start = $this->now;

        try {
            $fetcher->within(40, static function () use ($fetcher): void {
                foreach ([0, 3, 6] as $hop) {
                    try {
                        $fetcher->fetch("https://h$hop.example/");
                    } catch (RuntimeException $error) {
                        if ($error->getMessage() !== 'too_many_redirects') {
                            throw $error;
                        }
                    }
                }
            });
            self::fail('Expected the deadline to stop the hops');
        } catch (RuntimeException $error) {
            self::assertSame('deadline_exceeded', $error->getMessage());
        }
        self::assertLessThanOrEqual(40.0, $this->now - $start);
        self::assertSame([10000, 10000, 10000, 10000, 2000], array_column($this->requests, CURLOPT_TIMEOUT_MS));
    }

    /** Catches: sleeping out the per-host gap when the deadline falls inside it. */
    public function testADeadlineIsNotSpentWaitingForTheHostInterval(): void
    {
        $this->responses = [[200]];
        $fetcher = $this->fetcher();

        try {
            $fetcher->within(1.5, static function () use ($fetcher): void {
                $fetcher->fetch('https://rdap.example/');
                $fetcher->fetch('https://rdap.example/');
            });
            self::fail('Expected the deadline to stop the second request');
        } catch (RuntimeException $error) {
            self::assertSame('deadline_exceeded', $error->getMessage());
        }
        self::assertSame([], $this->sleeps);
        self::assertCount(1, $this->requests);
    }

    /** Catches: a deadline that outlives its work and reaches a later sweep in the same process. */
    public function testTheDeadlineEndsWithItsWork(): void
    {
        $fetcher = $this->fetcher();
        self::assertSame('done', $fetcher->within(5, static fn (): string => 'done'));
        try {
            $fetcher->within(5, static fn () => throw new RuntimeException('failed'));
        } catch (RuntimeException) {
        }

        $this->now += 60;
        $this->responses = [[200]];
        self::assertSame(200, $fetcher->fetch('https://rdap.example/')->status);
        self::assertSame(10, $this->requests[0][CURLOPT_TIMEOUT]);
        self::assertArrayNotHasKey(CURLOPT_TIMEOUT_MS, $this->requests[0]);
    }

    public function testFixtureUrlSendsEveryRequestThereWithTheHostInThePath(): void
    {
        $this->responses = [[200], [200]];
        $fetcher = $this->fetcher([], null, 'http://host.docker.internal:11998', false);

        $fetcher->fetch('https://data.iana.org/rdap/dns.json');
        $fetcher->fetch('https://rdap.example:8443/domain/example.com?x=1');

        self::assertSame('http://host.docker.internal:11998/data.iana.org/rdap/dns.json', $this->requests[0][CURLOPT_URL]);
        self::assertSame('http://host.docker.internal:11998/rdap.example:8443/domain/example.com?x=1', $this->requests[1][CURLOPT_URL]);
        self::assertSame(CURLPROTO_HTTP | CURLPROTO_HTTPS, $this->requests[0][CURLOPT_PROTOCOLS]);
        self::assertArrayNotHasKey(CURLOPT_RESOLVE, $this->requests[0]);
    }

    public function testFixtureUrlStillRefusesWhatTheRegistryUrlCouldNotBe(): void
    {
        $fetcher = $this->fetcher([], null, 'http://host.docker.internal:11998', false);

        foreach (['http://rdap.example/', 'https://rdap.example@elsewhere.example/', 'https://2130706433/'] as $url) {
            try {
                $fetcher->fetch($url);
                self::fail('Expected '.$url.' to be refused');
            } catch (RuntimeException $error) {
                self::assertSame('invalid_url', $error->getMessage());
            }
        }
        self::assertSame([], $this->requests);
    }

    public function testFixtureRedirectIsResolvedAgainstTheRegistryUrl(): void
    {
        $this->responses = [[302, ['Location: /next']], [200]];
        $fetcher = $this->fetcher([], null, 'http://127.0.0.1:11998/', false);

        $fetcher->fetch('https://rdap.example/first');

        self::assertSame('http://127.0.0.1:11998/rdap.example/next', $this->requests[1][CURLOPT_URL]);
    }

    public static function malformedFixtureUrls(): array
    {
        return array_map(static fn ($url) => [$url], [
            'host.docker.internal:11998', 'ftp://127.0.0.1/', 'http://user:pass@127.0.0.1/', 'http://127.0.0.1/rdap',
            'http://127.0.0.1/?q=1', 'http://127.0.0.1/#x', "http://127.0.0.1/\n", 'http:///nohost',
        ]);
    }

    /** @dataProvider malformedFixtureUrls */
    public function testMalformedFixtureUrlFailsClosed(string $fixture): void
    {
        $fetcher = $this->fetcher([], null, $fixture, false);

        try {
            $fetcher->fetch('https://rdap.example/');
            self::fail('Expected the fixture URL to be refused');
        } catch (RuntimeException $error) {
            self::assertSame('invalid_fixture_url', $error->getMessage());
        }
        self::assertSame([], $this->requests);
    }

    public function testEmptyFixtureUrlLeavesTheRegistryChecksOn(): void
    {
        $this->responses = [[200]];
        $fetcher = $this->fetcher([], null, '');

        $fetcher->fetch('https://rdap.example/');

        self::assertSame('https://rdap.example/', $this->requests[0][CURLOPT_URL]);
        self::assertSame(CURLPROTO_HTTPS, $this->requests[0][CURLOPT_PROTOCOLS]);
        self::assertSame(['rdap.example:443:8.8.8.8'], $this->requests[0][CURLOPT_RESOLVE]);
        $this->expectExceptionMessage('blocked_address');
        $this->fetcher(['private.example' => ['10.0.0.1']], null, '')->fetch('https://private.example/');
    }

    public function testFixtureUrlComesOnlyFromTheProcessEnvironment(): void
    {
        putenv('DEED_FIXTURE_URL');
        self::assertNull(HttpFetcher::fixtureUrlFromEnvironment());
        putenv('DEED_FIXTURE_URL=');
        self::assertNull(HttpFetcher::fixtureUrlFromEnvironment());
        putenv('DEED_FIXTURE_URL=http://host.docker.internal:11998');
        try {
            self::assertSame('http://host.docker.internal:11998', HttpFetcher::fixtureUrlFromEnvironment());
        } finally {
            putenv('DEED_FIXTURE_URL');
        }
    }

    private function fetcher(array $addresses = [], ?\Closure $clock = null, ?string $fixture = null, bool $resolves = true): HttpFetcher
    {
        $resolver = $this->createMock(Resolver::class);
        $addresses += ['rdap.example' => ['8.8.8.8']];
        if ($resolves) {
            $resolver->method('resolve')->willReturnCallback(static fn ($host) => $addresses[$host] ?? []);
        } else {
            // With a fixture nothing is looked up: no name lookup leaves the container either.
            $resolver->expects(self::never())->method('resolve');
        }

        return new HttpFetcher(
            '1.0.0',
            'https://board.example/',
            $resolver,
            function (array $options): int {
                $this->requests[] = $options;
                self::assertNotEmpty($this->responses, 'Unexpected transfer attempt');
                $limit = ($options[CURLOPT_TIMEOUT_MS] ?? 10000) / 1000;
                $this->now += min($this->seconds, $limit);
                if ($this->seconds > $limit) {
                    throw new RuntimeException('http_transfer_failed');
                }
                [$status, $headers, $chunks] = array_shift($this->responses) + [1 => [], 2 => []];
                $options[CURLOPT_HEADERFUNCTION](null, "HTTP/1.1 $status\r\n");
                foreach ($headers as $header) {
                    $options[CURLOPT_HEADERFUNCTION](null, "$header\r\n");
                }
                foreach ($chunks as $chunk) {
                    if ($options[CURLOPT_WRITEFUNCTION](null, $chunk) !== strlen($chunk)) {
                        throw new RuntimeException('http_transfer_failed');
                    }
                }
                return $status;
            },
            $clock ?? fn (): float => $this->now,
            function (float $seconds): void {
                $this->sleeps[] = $seconds;
                $this->now += $seconds;
            },
            $fixture
        );
    }
}
