<?php

namespace Kanboard\Plugin\Deed\Test;

use Kanboard\Plugin\Deed\Client\HttpFetcher;
use Kanboard\Plugin\Deed\Plugin;
use KanboardTests\units\Base;
use ReflectionProperty;

require_once 'tests/units/Base.php';

/** The shared fetcher takes DEED_FIXTURE_URL from the environment the server was started with, and nothing else. */
class FixtureWiringTest extends Base
{
    protected function tearDown(): void
    {
        putenv(HttpFetcher::FIXTURE_ENV);
        parent::tearDown();
    }

    public function testSharedFetcherUsesTheFixtureFromTheEnvironment(): void
    {
        putenv(HttpFetcher::FIXTURE_ENV.'=http://host.docker.internal:11998');
        (new Plugin($this->container))->initialize();

        self::assertSame('http://host.docker.internal:11998', $this->fixtureOf($this->container['deedHttp']));
    }

    public function testSharedFetcherHasNoFixtureByDefault(): void
    {
        putenv(HttpFetcher::FIXTURE_ENV);
        $_SERVER[HttpFetcher::FIXTURE_ENV] = 'http://127.0.0.1:1/';
        $_ENV[HttpFetcher::FIXTURE_ENV] = 'http://127.0.0.1:1/';
        try {
            (new Plugin($this->container))->initialize();
            self::assertNull($this->fixtureOf($this->container['deedHttp']));
        } finally {
            unset($_SERVER[HttpFetcher::FIXTURE_ENV], $_ENV[HttpFetcher::FIXTURE_ENV]);
        }
    }

    private function fixtureOf(HttpFetcher $fetcher): ?string
    {
        return (new ReflectionProperty(HttpFetcher::class, 'fixtureUrl'))->getValue($fetcher);
    }
}
