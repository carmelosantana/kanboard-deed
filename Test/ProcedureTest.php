<?php

namespace Kanboard\Plugin\Deed\Test;

use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Exception\ResponseException;
use JsonRPC\Server;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Deed\Client\HttpFetcher;
use Kanboard\Plugin\Deed\Plugin;
use KanboardTests\units\Base;
use function Kanboard\Plugin\Deed\Schema\version_1;

require_once 'tests/units/Base.php';
require_once __DIR__.'/ReleasesConnection.php';

final class ProcedureTest extends Base
{
    use ReleasesConnection;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        version_1($this->container['db']->getConnection());
        $this->container['api'] = new Server();
        (new Plugin($this->container))->initialize();

        $fetcher = $this->createMock(HttpFetcher::class);
        $fetcher->expects($this->never())->method('fetch');
        $this->container['deedHttp'] = $fetcher;
    }

    public function testManagerAndAdminCanList(): void
    {
        $project = (int) $this->container['projectModel']->create(['name' => 'Renewals']);
        $domains = $this->container['deedDomainModel'];
        $assigned = $domains->create('example.com', 1, $project);
        $unassigned = $domains->create('example.org', 1);
        $assignedRow = $this->pendingRow($assigned, 'example.com', $project, 'Renewals');
        $expected = [$assignedRow, $this->pendingRow($unassigned, 'example.org')];

        foreach ([Role::APP_MANAGER, Role::APP_ADMIN] as $role) {
            $_SESSION['user'] = ['id' => 1, 'role' => $role];
            $this->assertSame($expected, $this->call('deedDomainList'));
            $this->assertSame($expected, $this->call('deedDomainList', ['project_id' => 0]));
            $this->assertSame([$assignedRow], $this->call('deedDomainList', ['project_id' => $project]));
            $this->assertSame([], $this->call('deedDomainList', ['project_id' => $project + 1]));
        }

        foreach ([(string) $project, null, true, 1.5] as $invalidProject) {
            $this->assertInvalidParams('deedDomainList', ['project_id' => $invalidProject]);
        }
    }

    public function testGetByIdOrName(): void
    {
        $_SESSION['user'] = ['id' => 1, 'role' => Role::APP_MANAGER];
        $id = $this->container['deedDomainModel']->create('example.com', 1);
        $expected = $this->pendingRow($id, 'example.com') + [
            'last_error' => null,
            'registered_at' => null,
            'registry_expires_at' => null,
            'registrar_expires_at' => null,
            'statuses' => [],
            'nameservers' => [],
            'last_success_at' => null,
            'renewal_task_id' => null,
        ];

        $this->assertSame($expected, $this->call('deedDomainGet', ['domain_id' => $id]));
        $this->assertSame($expected, $this->call('deedDomainGet', ['name' => 'EXAMPLE.com.']));
        $this->assertNull($this->call('deedDomainGet', ['domain_id' => $id + 1]));
        $this->assertNull($this->call('deedDomainGet', ['name' => 'missing.example.com']));
        foreach ([
            [],
            ['domain_id' => $id, 'name' => 'example.com'],
            ['domain_id' => null, 'name' => 'example.com'],
            ['domain_id' => $id, 'name' => null],
            ['domain_id' => (string) $id],
            ['name' => ['example.com']],
            ['name' => 'invalid domain'],
        ] as $invalidParams) {
            $this->assertInvalidParams('deedDomainGet', $invalidParams);
        }
    }

    public function testAddMatchesBulkAdd(): void
    {
        $users = $this->container['userModel'];
        $manager = (int) $users->create(['username' => 'manager', 'role' => Role::APP_MANAGER]);
        $assignee = (int) $users->create(['username' => 'owner']);
        $disabled = (int) $users->create(['username' => 'disabled-owner']);
        $users->disable($disabled);
        $_SESSION['user'] = ['id' => $manager, 'role' => Role::APP_MANAGER];
        $projects = $this->container['projectModel'];
        $allowed = (int) $projects->create(['name' => 'Renewals'], 1, true);
        $hidden = (int) $projects->create(['name' => 'Private', 'is_private' => 1]);
        $this->container['projectUserRoleModel']->addUser($allowed, $manager, Role::PROJECT_MEMBER);
        $domains = $this->container['deedDomainModel'];

        foreach ([
            [],
            ['domains' => ''],
            ['domains' => " ,\n"],
            ['domains' => []],
            ['domains' => ['example.com' => 'example.org']],
            ['domains' => ['example.com', 23]],
            ['domains' => 23],
            ['domains' => 'example.com', 'project_id' => (string) $allowed],
            ['domains' => 'example.com', 'assignee_id' => null],
            ['domains' => 'example.com', 'project_id' => $hidden, 'assignee_id' => $assignee],
            ['domains' => 'example.com', 'project_id' => $allowed, 'assignee_id' => $disabled],
        ] as $invalidParams) {
            $this->assertInvalidParams('deedDomainAdd', $invalidParams);
        }
        $this->assertSame([], $domains->listAll());

        $params = ['domains' => "example.com, example.org\nbad_name example.com"];
        $names = ['example.com', 'example.org'];
        $this->assertSame(
            ['added' => $names, 'existing' => [], 'invalid' => ['bad_name']],
            $this->call('deedDomainAdd', $params)
        );
        $this->assertSame(
            ['added' => [], 'existing' => $names, 'invalid' => ['bad_name']],
            $this->call('deedDomainAdd', $params)
        );
        $assignedNames = ['example.net', 'xn--bcher-kva.example'];
        $this->assertSame(
            ['added' => $assignedNames, 'existing' => [], 'invalid' => []],
            $this->call('deedDomainAdd', ['domains' => $assignedNames, 'project_id' => $allowed, 'assignee_id' => $assignee])
        );
        $this->assertSame(
            ['added' => [], 'existing' => [], 'invalid' => ['bücher.example']],
            $this->call('deedDomainAdd', ['domains' => 'bücher.example'])
        );

        $rows = array_column($domains->listAll(), null, 'name');
        $this->assertCount(4, $rows);
        foreach ($names as $name) {
            $this->assertSame($manager, (int) $rows[$name]['created_by']);
            $this->assertSame(0, (int) $rows[$name]['project_id']);
            $this->assertSame(0, (int) $rows[$name]['assignee_id']);
        }
        foreach ($assignedNames as $name) {
            $this->assertSame($manager, (int) $rows[$name]['created_by']);
            $this->assertSame($allowed, (int) $rows[$name]['project_id']);
            $this->assertSame($assignee, (int) $rows[$name]['assignee_id']);
        }
    }

    public function testUpdateValidatesLikeTheEditPage(): void
    {
        $users = $this->container['userModel'];
        $manager = (int) $users->create(['username' => 'manager', 'role' => Role::APP_MANAGER]);
        $assignee = (int) $users->create(['username' => 'owner']);
        $disabled = (int) $users->create(['username' => 'disabled-owner']);
        $users->disable($disabled);
        $_SESSION['user'] = ['id' => $manager, 'role' => Role::APP_MANAGER];
        $projects = $this->container['projectModel'];
        $allowed = (int) $projects->create(['name' => 'Renewals'], 1, true);
        $hidden = (int) $projects->create(['name' => 'Private', 'is_private' => 1]);
        $this->container['projectUserRoleModel']->addUser($allowed, $manager, Role::PROJECT_MEMBER);
        $domains = $this->container['deedDomainModel'];
        $id = $domains->create('example.com', $manager);
        $alreadyHidden = $domains->create('example.org', 1, $hidden);

        $this->assertTrue($this->call('deedDomainUpdate', [
            'domain_id' => $id, 'project_id' => $allowed, 'assignee_id' => $assignee,
        ]));
        $updated = $domains->get($id);
        $this->assertSame($allowed, (int) $updated['project_id']);
        $this->assertSame($assignee, (int) $updated['assignee_id']);

        foreach ([
            ['domain_id' => $id, 'project_id' => $hidden, 'assignee_id' => 0],
            ['domain_id' => $id, 'project_id' => 0, 'assignee_id' => $disabled],
            ['domain_id' => (string) $id, 'project_id' => 0, 'assignee_id' => 0],
            ['domain_id' => $id, 'project_id' => '0', 'assignee_id' => 0],
            ['domain_id' => $id, 'project_id' => 0, 'assignee_id' => '0'],
            ['project_id' => 0, 'assignee_id' => 0],
            ['domain_id' => $id, 'assignee_id' => 0],
            ['domain_id' => $id, 'project_id' => 0],
            ['domain_id' => $alreadyHidden + 1, 'project_id' => 0, 'assignee_id' => 0],
        ] as $invalidParams) {
            $this->assertInvalidParams('deedDomainUpdate', $invalidParams);
            $this->assertSame($updated, $domains->get($id));
        }

        $this->assertTrue($this->call('deedDomainUpdate', [
            'domain_id' => $alreadyHidden, 'project_id' => $hidden, 'assignee_id' => $assignee,
        ]));
        $kept = $domains->get($alreadyHidden);
        $this->assertSame($hidden, (int) $kept['project_id']);
        $this->assertSame($assignee, (int) $kept['assignee_id']);
    }

    public function testRemoveReturnsWhetherARowWent(): void
    {
        $_SESSION['user'] = ['id' => 1, 'role' => Role::APP_MANAGER];
        $domains = $this->container['deedDomainModel'];
        $id = $domains->create('example.com', 1);
        $db = $this->container['db'];
        $snapshots = $db->table('deed_snapshots');
        $renewals = $db->table('deed_renewals');
        $this->assertTrue($snapshots->insert(['domain_id' => $id, 'observed_at' => 1700000000, 'data' => '{}']));
        $this->assertTrue($renewals->insert(['domain_id' => $id, 'cycle_expires_at' => 1800000000, 'task_id' => 1]));

        $this->assertInvalidParams('deedDomainRemove', []);
        $this->assertInvalidParams('deedDomainRemove', ['domain_id' => (string) $id]);
        $this->assertTrue($this->call('deedDomainRemove', ['domain_id' => $id]));
        $this->assertNull($domains->get($id));
        $this->assertSame(0, $snapshots->count());
        $this->assertSame(0, $renewals->count());
        $this->assertFalse($this->call('deedDomainRemove', ['domain_id' => $id]));
    }

    public function testEveryProcedureRefusesTheApplicationToken(): void
    {
        $handler = $this->container['api']->getProcedureHandler();
        unset($this->container['api']);
        $this->container['api'] = new Server('', ['PHP_AUTH_USER' => 'jsonrpc'], procedureHandler: $handler);

        unset($_SESSION['user']);
        $this->assertEveryProcedureDenied();

        // An otherwise valid session isolates the application-token check.
        $_SESSION['user'] = ['id' => 1, 'role' => Role::APP_ADMIN];
        $this->assertEveryProcedureDenied();
    }

    public function testEveryProcedureRefusesAPlainUser(): void
    {
        $_SESSION['user'] = ['id' => 1, 'role' => Role::APP_USER];
        $this->assertEveryProcedureDenied();
        $this->assertSame([], $this->container['deedDomainModel']->listAll());
    }

    public function testEveryProcedureRefusesNoSession(): void
    {
        unset($_SESSION['user']);
        $this->assertEveryProcedureDenied();
    }

    private function assertEveryProcedureDenied(): void
    {
        foreach ([
            'deedDomainList' => [],
            'deedDomainGet' => ['domain_id' => 1],
            'deedDomainAdd' => ['domains' => 'example.com'],
            'deedDomainRefresh' => ['domain_id' => 1],
            'deedDomainUpdate' => ['domain_id' => 1, 'project_id' => 0, 'assignee_id' => 0],
            'deedDomainRemove' => ['domain_id' => 1],
            'deedLookup' => ['query' => 'example.com'],
        ] as $procedure => $params) {
            try {
                $this->call($procedure, $params);
                $this->fail($procedure.' accepted an unauthorized request');
            } catch (AccessDeniedException $exception) {
                $this->assertInstanceOf(AccessDeniedException::class, $exception, $procedure);
            }
        }
    }

    private function assertInvalidParams(string $procedure, array $params): void
    {
        try {
            $this->call($procedure, $params);
            $this->fail($procedure.' accepted invalid parameters');
        } catch (ResponseException $exception) {
            $this->assertSame(-32602, $exception->getCode());
        }
    }

    private function call(string $procedure, array $params = []): mixed
    {
        return $this->container['api']->getProcedureHandler()->executeProcedure($procedure, $params);
    }

    private function pendingRow(int $id, string $name, int $projectId = 0, ?string $projectName = null): array
    {
        return [
            'id' => $id,
            'name' => $name,
            'registrar' => null,
            'expires_at' => null,
            'days_left' => null,
            'status' => 'pending',
            'project_id' => $projectId,
            'project_name' => $projectName,
            'assignee_id' => 0,
            'last_checked_at' => null,
            'stale' => false,
        ];
    }
}
