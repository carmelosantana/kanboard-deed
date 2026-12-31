<?php

namespace Kanboard\Plugin\Deed\Test;

use DateTimeImmutable;
use Kanboard\Plugin\Deed\Client\RdapClient;
use Kanboard\Plugin\Deed\Model\DomainModel;
use Kanboard\Plugin\Deed\Model\RefreshService;
use Kanboard\Plugin\Deed\Model\SnapshotModel;
use Kanboard\Plugin\Deed\Model\SweepRunning;
use Kanboard\Plugin\Deed\Plugin;
use Kanboard\Plugin\Deed\Trigger\ForemanJob;
use KanboardTests\units\Base;
use function Kanboard\Plugin\Deed\Schema\version_1;

require_once 'tests/units/Base.php';
require_once __DIR__.'/ReleasesConnection.php';

class ForemanJobTest extends Base
{
    use ReleasesConnection;

    private int $now;
    private DomainModel $domains;
    /** @var list<string> */
    private array $lookups = [];
    /** @var array<string, mixed> */
    private array $answer = ['status' => 'not_found'];
    private int $secondsPerLookup = 0;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $pdo = $this->container['db']->getConnection();
        version_1($pdo);
        $this->now = (new DateTimeImmutable('2026-11-23 12:00:00Z'))->getTimestamp();
        $clock = fn (): int => $this->now;
        $this->domains = new DomainModel($pdo, $clock);
        $rdap = $this->createMock(RdapClient::class);
        $rdap->method('lookupDomain')->willReturnCallback(function (string $name): array {
            $this->lookups[] = $name;
            $this->now += $this->secondsPerLookup;

            return $this->answer;
        });
        $this->container['deedRefreshService'] = new RefreshService(
            $pdo, $this->domains, new SnapshotModel($pdo), $rdap, clock: $clock
        );
    }

    /** @return array{status: string, summary: string} */
    private function tick(int $seconds = 50, string $trigger = 'cli'): array
    {
        return (new ForemanJob($this->container, fn (): int => $this->now))->run($this->now + $seconds, $trigger);
    }

    private function watch(string ...$names): void
    {
        foreach ($names as $name) {
            $this->domains->create($name, 1);
        }
    }

    public function testThePluginRegistersOneJobThatForemanAccepts(): void
    {
        (new Plugin($this->container))->initialize();
        $jobs = array_merge(...array_map(
            static fn (callable $listener): array => $listener(),
            $this->container['hook']->getListeners('foreman:jobs')
        ));

        $this->assertCount(1, $jobs);
        $this->assertSame('deed.refresh', $jobs[0]['id']);
        $this->assertSame('Deed', $jobs[0]['plugin']);
        $this->assertSame(900, $jobs[0]['interval']);
        $this->assertArrayNotHasKey('hour', $jobs[0], 'A daily job would skip a domain checked seconds after it started.');
        $this->assertSame(10, $jobs[0]['budget']);
        $this->assertIsCallable($jobs[0]['run']);
        $this->assertSame('DomainController', $jobs[0]['link']['controller']);
    }

    public function testDueDomainsAreRefreshedAndTheRunSaysSo(): void
    {
        $this->watch('first.com', 'second.com');

        $this->assertSame(['status' => 'done', 'summary' => 'Refreshed 2, failed 0, skipped 0'], $this->tick());
        $this->assertSame(['first.com', 'second.com'], $this->lookups);
        $this->assertSame(['status' => 'done', 'summary' => 'Nothing was due'], $this->tick());
        $this->assertCount(2, $this->lookups);
    }

    public function testARunStopsAfterItsShareAndAsksForAnother(): void
    {
        $this->secondsPerLookup = 6;
        $this->watch('first.com', 'second.com', 'third.com');

        // Foreman's own deadline is 50 seconds away, but the other jobs need that time too.
        $this->assertSame(['status' => 'more', 'summary' => 'Refreshed 2, failed 0, skipped 0, 1 left'], $this->tick());
        $this->assertSame(['status' => 'done', 'summary' => 'Refreshed 1, failed 0, skipped 0'], $this->tick());
        $this->assertSame(['first.com', 'second.com', 'third.com'], $this->lookups);
    }

    public function testARunStopsAtForemansDeadlineWhenThatIsSooner(): void
    {
        $this->secondsPerLookup = 3;
        $this->watch('first.com', 'second.com', 'third.com');

        $this->assertSame('more', $this->tick(2)['status']);
        $this->assertSame(['first.com'], $this->lookups);
    }

    public function testNothingRunsBeforeTheRefreshHourUnlessSomeoneAsks(): void
    {
        $this->container['configModel']->save(['deed_refresh_hour' => '9', 'application_timezone' => 'America/New_York']);
        $this->watch('example.com');
        $noon = $this->now;

        $this->assertSame(['status' => 'done', 'summary' => 'Waits until 9:00'], $this->tick());
        $this->assertSame([], $this->lookups);

        $this->assertSame('Refreshed 1, failed 0, skipped 0', $this->tick(trigger: 'manual')['summary']);

        $this->watch('second.com');
        $this->now = $noon + 2 * 3600;
        $this->assertSame('Refreshed 1, failed 0, skipped 0', $this->tick()['summary']);
        $this->assertSame(['example.com', 'second.com'], $this->lookups);
    }

    public function testARunThatCannotLoadTheRegistryListFailsInsteadOfTryingEveryMinute(): void
    {
        $this->watch('first.com', 'second.com');
        $this->answer = ['status' => 'error', 'error' => 'bootstrap_unavailable'];

        $this->assertSame(
            ['status' => 'failed', 'summary' => 'The list of registries could not be loaded, 2 left'],
            $this->tick()
        );
        $this->assertSame(['first.com'], $this->lookups);
    }

    public function testAFailedLookupIsCountedAndDoesNotFailTheRun(): void
    {
        $this->watch('first.com');
        $this->answer = ['status' => 'error', 'error' => 'timeout'];

        $this->assertSame(['status' => 'done', 'summary' => 'Refreshed 0, failed 1, skipped 0'], $this->tick());
    }

    public function testASweepThatIsStillRunningIsNotAFailure(): void
    {
        $this->watch('example.com');
        $this->container['deedRefreshService'] = new class {
            public function sweep(): array
            {
                throw new SweepRunning();
            }
        };

        $this->assertSame(['status' => 'done', 'summary' => 'Another refresh is still running'], $this->tick());
    }
}
