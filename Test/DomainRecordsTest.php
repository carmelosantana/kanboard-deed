<?php

namespace Kanboard\Plugin\Deed\Test;

use Kanboard\Plugin\Deed\Client\HttpFetcher;
use Kanboard\Plugin\Deed\Model\DomainModel;
use Kanboard\Plugin\Deed\Model\DomainRecords;
use Kanboard\Plugin\Deed\Model\RefreshService;
use Kanboard\Plugin\Deed\Plugin;
use KanboardTests\units\Base;
use PDO;
use function Kanboard\Plugin\Deed\Schema\version_1;
use function Kanboard\Plugin\Deed\Schema\version_2;

require_once 'tests/units/Base.php';
require_once __DIR__.'/ReleasesConnection.php';

class DomainRecordsTest extends Base
{
    use ReleasesConnection;

    private const DAY = 86400;
    private const NOW = 1800003600;

    private PDO $pdo;
    private DomainModel $domains;
    private DomainRecords $records;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $this->pdo = $this->container['db']->getConnection();
        version_1($this->pdo);
        version_2($this->pdo);
        (new Plugin($this->container))->initialize();

        $fetcher = $this->createMock(HttpFetcher::class);
        $fetcher->expects($this->never())->method('fetch');
        $this->container['deedHttp'] = $fetcher;
        $clock = static fn (): int => self::NOW;
        $this->domains = new DomainModel($this->pdo, $clock);
        $refresh = new RefreshService(
            $this->pdo,
            $this->domains,
            $this->container['deedSnapshotModel'],
            $this->container['deedRdap'],
            clock: $clock
        );
        $this->records = new DomainRecords(
            $this->domains,
            $this->container['projectModel'],
            $refresh,
            $this->container['deedRenewalService'],
            $clock
        );
    }

    public function testRowsContainWatchlistFieldsInExpiryOrder(): void
    {
        $projects = $this->container['projectModel'];
        $project = $projects->create(['name' => 'Renewals']);
        $deleted = $projects->create(['name' => 'Deleted project']);
        $unassigned = $this->domains->create('aaa.example.com', 1);
        $assigned = $this->domains->create('example.com', 1, $project, 1);
        $orphaned = $this->domains->create('orphaned.example.com', 1, $deleted);
        $this->assertTrue($projects->remove($deleted));

        $expiry = self::NOW + 10 * self::DAY;
        $earlierExpiry = self::NOW + 5 * self::DAY;
        $statement = $this->pdo->prepare(
            'UPDATE deed_domains SET registrar = ?, registry_expires_at = ?, registrar_expires_at = ?,
             status = ?, last_checked_at = ?, last_success_at = ? WHERE id = ?'
        );
        $statement->execute(['Example Registrar', $expiry, null, 'ok', self::NOW, self::NOW, $assigned]);
        $statement->execute(['Other Registrar', $expiry, $earlierExpiry, 'ok', self::NOW, self::NOW - 4 * self::DAY, $orphaned]);

        $expected = [
            [
                'id' => $orphaned,
                'name' => 'orphaned.example.com',
                'registrar' => 'Other Registrar',
                'expires_at' => $earlierExpiry,
                'days_left' => 5,
                'status' => 'ok',
                'project_id' => $deleted,
                'project_name' => null,
                'assignee_id' => 0,
                'last_checked_at' => self::NOW,
                'stale' => true,
            ],
            [
                'id' => $assigned,
                'name' => 'example.com',
                'registrar' => 'Example Registrar',
                'expires_at' => $expiry,
                'days_left' => 10,
                'status' => 'ok',
                'project_id' => $project,
                'project_name' => 'Renewals',
                'assignee_id' => 1,
                'last_checked_at' => self::NOW,
                'stale' => false,
            ],
            [
                'id' => $unassigned,
                'name' => 'aaa.example.com',
                'registrar' => null,
                'expires_at' => null,
                'days_left' => null,
                'status' => 'pending',
                'project_id' => 0,
                'project_name' => null,
                'assignee_id' => 0,
                'last_checked_at' => null,
                'stale' => false,
            ],
        ];
        $this->assertSame($expected, $this->records->rows());
        $this->assertSame([$expected[1]], $this->records->rows($project));
    }

    public function testDetailDecodesListsAndIncludesAnOpenRenewal(): void
    {
        $project = $this->container['projectModel']->create(['name' => 'Renewals']);
        $id = $this->domains->create('example.com', 1, $project);
        $taskId = $this->container['taskCreationModel']->create(['title' => 'Renew example.com', 'project_id' => $project]);
        $expiry = self::NOW + 10 * self::DAY;
        $registrarExpiry = $expiry + self::DAY;
        $registered = self::NOW - 365 * self::DAY;
        $statement = $this->pdo->prepare(
            'INSERT INTO deed_renewals (domain_id, cycle_expires_at, task_id, thresholds_sent) VALUES (?, ?, ?, ?)'
        );
        $statement->execute([$id, $expiry, $taskId, '[]']);
        $statement = $this->pdo->prepare(
            'UPDATE deed_domains SET last_error = ?, registered_at = ?, registry_expires_at = ?,
             registrar_expires_at = ?, statuses = ?, nameservers = ?, last_success_at = ? WHERE id = ?'
        );
        $statuses = ['active', 'client transfer prohibited'];
        $nameservers = ['ns1.example.com', 'ns2.example.com'];
        $statement->execute([
            'http_503', $registered, $expiry, $registrarExpiry, json_encode($statuses),
            json_encode($nameservers), self::NOW, $id,
        ]);

        $domain = $this->domains->get($id);
        $expected = $this->records->rows()[0] + [
            'last_error' => 'http_503',
            'registered_at' => $registered,
            'registry_expires_at' => $expiry,
            'registrar_expires_at' => $registrarExpiry,
            'statuses' => $statuses,
            'nameservers' => $nameservers,
            'last_success_at' => self::NOW,
            'renewal_task_id' => (int) $taskId,
        ];
        $this->assertSame($expected, $this->records->detail($domain, static fn (): bool => true));

        $this->assertTrue($this->container['taskStatusModel']->close($taskId));
        $this->assertSame(
            array_replace($expected, ['statuses' => [], 'nameservers' => [], 'renewal_task_id' => null]),
            $this->records->detail(array_replace($domain, ['statuses' => null, 'nameservers' => null]), static fn (): bool => true)
        );
    }
}
