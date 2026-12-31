<?php

namespace Kanboard\Plugin\Deed\Test;

use Kanboard\Plugin\Deed\Client\RdapClient;
use Kanboard\Plugin\Deed\Model\DomainModel;
use Kanboard\Plugin\Deed\Model\Locks;
use Kanboard\Plugin\Deed\Model\RefreshService;
use Kanboard\Plugin\Deed\Model\SnapshotModel;
use Kanboard\Plugin\Deed\Model\SweepRunning;
use KanboardTests\units\Base;
use PDO;
use function Kanboard\Plugin\Deed\Schema\version_1;

require_once 'tests/units/Base.php';
require_once __DIR__.'/ReleasesConnection.php';

/** A name lookup cannot be cut short, so a sweep can outlive Foreman's hold on the job. This lock lasts as long as it. */
class SweepLockTest extends Base
{
    use ReleasesConnection {
        tearDown as private releaseConnection;
    }

    private string $file = '';

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        if (DB_DRIVER === 'sqlite') {
            // Kanboard's own test database is in memory, which no second process can open.
            $this->file = tempnam(sys_get_temp_dir(), 'deed');
        }
        version_1($this->connect());
    }

    protected function tearDown(): void
    {
        if ($this->file !== '') {
            array_map(unlink(...), glob($this->file.'*'));
        }
        $this->releaseConnection();
    }

    /** What another PHP process would have. */
    private function connect(): PDO
    {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];

        return match (DB_DRIVER) {
            'sqlite' => new PDO('sqlite:'.$this->file, null, null, $options),
            'mysql' => new PDO('mysql:host='.DB_HOSTNAME.';port='.(DB_PORT ?: 3306).';dbname='.DB_NAME, DB_USERNAME, DB_PASSWORD, $options),
            default => new PDO('pgsql:host='.DB_HOSTNAME.';port='.(DB_PORT ?: 5432).';dbname='.DB_NAME, DB_USERNAME, DB_PASSWORD, $options),
        };
    }

    private function service(PDO $pdo, RdapClient $rdap): RefreshService
    {
        return new RefreshService($pdo, new DomainModel($pdo), new SnapshotModel($pdo), $rdap);
    }

    public function testOneSweepRunsAtATimeAndTheNextOneCanStartAfterIt(): void
    {
        $first = new Locks($this->connect());
        $second = new Locks($this->connect());

        $release = $first->sweep();
        $this->assertNotNull($release);
        $started = hrtime(true);
        $this->assertNull($second->sweep());
        $this->assertLessThan(1.0, (hrtime(true) - $started) / 1e9, 'Nothing waits for a running sweep.');

        $release();
        $release = $second->sweep();
        $this->assertNotNull($release);
        $release();
    }

    public function testASweepThatDiesLeavesNoLockBehind(): void
    {
        $dying = new Locks($this->connect());
        $release = $dying->sweep();
        $this->assertNotNull($release);
        unset($release, $dying);

        // The server notices a closed connection a moment later.
        $next = new Locks($this->connect());
        for ($try = 0; ($release = $next->sweep()) === null && $try < 100; ++$try) {
            usleep(20_000);
        }
        $this->assertNotNull($release);
        $release();
    }

    public function testASweepStillLocksTheRenewalsOfItsDomains(): void
    {
        $sweeping = new Locks($this->connect());
        $release = $sweeping->sweep();
        $this->assertNotNull($release);

        $sweeping->renewals(1)();
        // A person pressing Refresh does not wait for the sweep.
        (new Locks($this->connect()))->renewals(2)();
        $this->assertNull((new Locks($this->connect()))->sweep(), 'Releasing a domain keeps the sweep.');
        $release();
    }

    public function testASecondSweepChecksNothingWhileOneIsRunning(): void
    {
        $pdo = $this->connect();
        (new DomainModel($pdo))->create('example.com', 1);
        $lookups = 0;
        $second = $this->createMock(RdapClient::class);
        $second->expects($this->never())->method('lookupDomain');
        $rdap = $this->createMock(RdapClient::class);
        $rdap->method('lookupDomain')->willReturnCallback(function () use (&$lookups, $second): array {
            ++$lookups;
            try {
                $this->service($this->connect(), $second)->sweep();
                $this->fail('A second sweep ran.');
            } catch (SweepRunning) {
                return ['status' => 'not_found'];
            }
        });

        $service = $this->service($pdo, $rdap);
        $this->assertSame(['refreshed' => 1, 'failed' => 0, 'skipped' => 0], $service->sweep());
        $this->assertSame(1, $lookups);

        // The lock is gone afterwards.
        $this->assertSame(['refreshed' => 0, 'failed' => 0, 'skipped' => 0], $this->service($this->connect(), $second)->sweep());
    }

    public function testALockFileOfAnotherUserStillLocks(): void
    {
        if (DB_DRIVER !== 'sqlite') {
            $this->markTestSkipped('Only SQLite locks a file.');
        }
        // As if root had run ./cli first.
        touch($this->file.'.deed-sweep.lock');
        chmod($this->file.'.deed-sweep.lock', 0444);

        $release = (new Locks($this->connect()))->sweep();
        $this->assertNotNull($release);
        $this->assertNull((new Locks($this->connect()))->sweep());
        $release();
    }
}
