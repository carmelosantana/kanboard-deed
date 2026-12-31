<?php

namespace Kanboard\Plugin\Deed\Test;

use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Exception\ResponseException;
use JsonRPC\Server;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Deed\Client\HttpFetcher;
use Kanboard\Plugin\Deed\Client\HttpResponse;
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
        $outsider = (int) $users->create(['username' => 'outsider']);
        $this->container['projectUserRoleModel']->addUser($allowed, $assignee, Role::PROJECT_MEMBER);
        $domains = $this->container['deedDomainModel'];

        foreach ([
            [],
            ['domains' => 'example.com', 'project_id' => $allowed, 'assignee_id' => $outsider],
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
        $this->container['projectUserRoleModel']->addUser($allowed, $assignee, Role::PROJECT_MEMBER);
        $outsider = (int) $users->create(['username' => 'outsider']);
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
            ['domain_id' => $id, 'project_id' => $allowed, 'assignee_id' => $outsider],
            ['domain_id' => $alreadyHidden, 'project_id' => $hidden, 'assignee_id' => 0],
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

        // Keeping a project the manager cannot write to is refused, as on the edit page (1.0.2).
        $this->assertSame($hidden, (int) $domains->get($alreadyHidden)['project_id']);
        $this->assertSame(0, (int) $domains->get($alreadyHidden)['assignee_id']);
    }

    public static function readOnlyRoles(): iterable
    {
        yield 'viewer' => [Role::PROJECT_VIEWER];
        yield 'custom role' => ['Read Mostly'];
        yield 'not a member' => [null];
    }

    /** @dataProvider readOnlyRoles */
    public function testAddAndUpdateRefuseProjectsTheManagerCannotWriteTo(?string $role): void
    {
        $manager = (int) $this->container['userModel']->create(['username' => 'manager', 'role' => Role::APP_MANAGER]);
        $_SESSION['user'] = ['id' => $manager, 'role' => Role::APP_MANAGER];
        $project = (int) $this->container['projectModel']->create(['name' => 'Read Only']);
        $writable = (int) $this->container['projectModel']->create(['name' => 'Writable']);
        $this->grant($project, $manager, $role);
        $this->container['projectUserRoleModel']->addUser($writable, $manager, Role::PROJECT_MEMBER);
        $domains = $this->container['deedDomainModel'];
        $linked = $domains->create('linked.example', 1, $project);

        $this->assertInvalidParams('deedDomainAdd', ['domains' => 'example.com', 'project_id' => $project]);
        $this->assertInvalidParams('deedDomainUpdate', ['domain_id' => $linked, 'project_id' => $project, 'assignee_id' => 0]);
        $this->assertSame(['linked.example'], array_column($domains->listAll(), 'name'));
        $this->assertSame($project, (int) $domains->get($linked)['project_id']);

        $this->assertTrue($this->call('deedDomainUpdate', ['domain_id' => $linked, 'project_id' => $writable, 'assignee_id' => 0]));
        $this->assertSame($writable, (int) $domains->get($linked)['project_id']);
    }

    /** @dataProvider readOnlyRoles */
    public function testRefreshIsRefusedWithoutWriteAccessToTheLinkedProject(?string $role): void
    {
        $manager = (int) $this->container['userModel']->create(['username' => 'manager', 'role' => Role::APP_MANAGER]);
        $_SESSION['user'] = ['id' => $manager, 'role' => Role::APP_MANAGER];
        $project = (int) $this->container['projectModel']->create(['name' => 'Read Only']);
        $this->grant($project, $manager, $role);
        $id = $this->container['deedDomainModel']->create('example.com', 1, $project);

        // setUp's fetcher fails the test if a refused refresh runs a lookup.
        $this->expectException(AccessDeniedException::class);
        $this->call('deedDomainRefresh', ['domain_id' => $id]);
    }

    public function testRefreshNeedsWriteAccessToProjectsHoldingOpenRenewalTasks(): void
    {
        $manager = (int) $this->container['userModel']->create(['username' => 'manager', 'role' => Role::APP_MANAGER]);
        $_SESSION['user'] = ['id' => $manager, 'role' => Role::APP_MANAGER];
        $projects = $this->container['projectModel'];
        $earlier = (int) $projects->create(['name' => 'Earlier']);
        $current = (int) $projects->create(['name' => 'Current']);
        $this->container['projectUserRoleModel']->addUser($current, $manager, Role::PROJECT_MEMBER);
        $this->container['projectUserRoleModel']->addUser($earlier, $manager, Role::PROJECT_VIEWER);
        $id = $this->container['deedDomainModel']->create('example.com', 1, $current);
        $taskId = $this->container['taskCreationModel']->create(['title' => 'Renew example.com', 'project_id' => $earlier]);
        $this->container['db']->getConnection()
            ->prepare('INSERT INTO deed_renewals (domain_id, cycle_expires_at, task_id, thresholds_sent) VALUES (?, ?, ?, ?)')
            ->execute([$id, strtotime('2030-01-01 UTC'), $taskId, '[]']);

        try {
            $this->call('deedDomainRefresh', ['domain_id' => $id]);
            $this->fail('deedDomainRefresh ran with an open renewal task in a read-only project');
        } catch (AccessDeniedException) {
        }
        $this->assertSame(1, (int) $this->container['db']->table('tasks')->eq('id', $taskId)->eq('is_active', 1)->count());
        $this->assertSame(0, (int) $this->container['db']->table('comments')->count());
    }

    /** @dataProvider readOnlyRoles */
    public function testAddAndUpdateWithoutAProjectNeedWriteAccessToTheDefaultProject(?string $role): void
    {
        $manager = (int) $this->container['userModel']->create(['username' => 'manager', 'role' => Role::APP_MANAGER]);
        $_SESSION['user'] = ['id' => $manager, 'role' => Role::APP_MANAGER];
        $default = (int) $this->container['projectModel']->create(['name' => 'Default']);
        $own = (int) $this->container['projectModel']->create(['name' => 'Own']);
        $this->grant($default, $manager, $role);
        $this->container['projectUserRoleModel']->addUser($own, $manager, Role::PROJECT_MEMBER);
        $this->container['configModel']->save(['deed_default_project_id' => $default]);
        $domains = $this->container['deedDomainModel'];
        $linked = $domains->create('linked.example', 1, $own);

        $this->assertInvalidParams('deedDomainAdd', ['domains' => 'example.com']);
        $this->assertInvalidParams('deedDomainAdd', ['domains' => 'example.com', 'project_id' => 0]);
        $this->assertInvalidParams('deedDomainUpdate', ['domain_id' => $linked, 'project_id' => 0, 'assignee_id' => 0]);
        $this->assertSame(['linked.example'], array_column($domains->listAll(), 'name'));
        $this->assertSame($own, (int) $domains->get($linked)['project_id']);

        $this->assertSame(['example.com'], $this->call('deedDomainAdd', ['domains' => 'example.com', 'project_id' => $own])['added']);
        $_SESSION['user'] = ['id' => 1, 'role' => Role::APP_ADMIN];
        $this->assertSame(['example.org'], $this->call('deedDomainAdd', ['domains' => 'example.org'])['added']);
    }

    public function testRefreshOfAnUnlinkedDomainNeedsWriteAccessToTheDefaultProject(): void
    {
        $manager = (int) $this->container['userModel']->create(['username' => 'manager', 'role' => Role::APP_MANAGER]);
        $_SESSION['user'] = ['id' => $manager, 'role' => Role::APP_MANAGER];
        $default = (int) $this->container['projectModel']->create(['name' => 'Default']);
        $this->container['projectUserRoleModel']->addUser($default, $manager, Role::PROJECT_VIEWER);
        $this->container['configModel']->save(['deed_default_project_id' => $default]);
        $id = $this->container['deedDomainModel']->create('example.com', 1);

        $this->expectException(AccessDeniedException::class);
        $this->call('deedDomainRefresh', ['domain_id' => $id]);
    }

    public function testAnAdminMayKeepAndRefreshAProjectTheyAreNotAMemberOf(): void
    {
        $admin = (int) $this->container['userModel']->create(['username' => 'boss', 'role' => Role::APP_ADMIN]);
        $_SESSION['user'] = ['id' => $admin, 'role' => Role::APP_ADMIN];
        $project = (int) $this->container['projectModel']->create(['name' => 'Elsewhere']);
        $domains = $this->container['deedDomainModel'];
        $deleted = (int) $this->container['projectModel']->create(['name' => 'Gone']);
        $kept = $domains->create('example.org', 1, $deleted);
        $this->container['projectModel']->remove($deleted);
        $this->assertTrue($this->call('deedDomainUpdate', ['domain_id' => $kept, 'project_id' => $deleted, 'assignee_id' => 0]));
        $id = $domains->create('example.com', 1, $project);
        $fetcher = $this->createMock(HttpFetcher::class);
        $fetcher->method('fetch')->willReturn(new HttpResponse(500, ''));
        $this->container['deedHttp'] = $fetcher;
        $this->assertSame($id, $this->call('deedDomainRefresh', ['domain_id' => $id])['id']);
    }

    public static function renewalProjectAccess(): iterable
    {
        yield 'manager outside the private project' => [Role::APP_MANAGER, null, false];
        yield 'manager who is a viewer there' => [Role::APP_MANAGER, Role::PROJECT_VIEWER, true];
        yield 'admin' => [Role::APP_ADMIN, null, true];
    }

    /** @dataProvider renewalProjectAccess */
    public function testGetShowsTheRenewalTaskOnlyToCallersWhoCanViewItsProject(string $appRole, ?string $projectRole, bool $sees): void
    {
        $caller = (int) $this->container['userModel']->create(['username' => 'caller', 'role' => $appRole]);
        $_SESSION['user'] = ['id' => $caller, 'role' => $appRole];
        $private = (int) $this->container['projectModel']->create(['name' => 'Private renewals', 'is_private' => 1]);
        $this->grant($private, $caller, $projectRole);
        $id = $this->container['deedDomainModel']->create('example.com', 1, $private);
        $taskId = $this->container['taskCreationModel']->create(['title' => 'Renew example.com', 'project_id' => $private]);
        $this->container['db']->getConnection()
            ->prepare('INSERT INTO deed_renewals (domain_id, cycle_expires_at, task_id, thresholds_sent) VALUES (?, ?, ?, ?)')
            ->execute([$id, strtotime('2030-01-01 UTC'), $taskId, '[]']);

        $this->assertSame($sees ? $taskId : null, $this->call('deedDomainGet', ['domain_id' => $id])['renewal_task_id']);
        $this->assertSame($sees ? $taskId : null, $this->call('deedDomainGet', ['name' => 'example.com'])['renewal_task_id']);
    }

    private function grant(int $projectId, int $userId, ?string $role): void
    {
        if ($role === 'Read Mostly') {
            $this->assertNotFalse($this->container['projectRoleModel']->create($projectId, $role));
        }
        if ($role !== null) {
            $this->container['projectUserRoleModel']->addUser($projectId, $userId, $role);
        }
    }

    public function testRefreshReturnsTheRowWithStatus(): void
    {
        $_SESSION['user'] = ['id' => 1, 'role' => Role::APP_MANAGER];
        $this->allowFixtures([
            'https://data.iana.org/rdap/dns.json' => 'iana-dns.json',
            'https://rdap.verisign.com/com/v1/domain/example.com' => 'verisign-com.json',
            'https://cart-before.porkbun.horse/rdap/domain/MADEINNEWBURGH.COM' => 'porkbun-referral.json',
            'https://rdap.verisign.com/com/v1/domain/missing.com' => 'not-found.txt',
        ]);
        $project = (int) $this->container['projectModel']->create(['name' => 'Renewals']);
        $this->container['projectUserRoleModel']->addUser($project, 1, Role::PROJECT_MEMBER);
        $domains = $this->container['deedDomainModel'];
        $id = $domains->create('example.com', 1, $project);
        $missing = $domains->create('missing.com', 1);

        $row = $this->call('deedDomainRefresh', ['domain_id' => $id]);
        $this->assertIsInt($row['last_checked_at']);
        $expiry = strtotime('2027-07-31T15:43:47Z');
        $this->assertSame(array_replace($this->pendingRow($id, 'example.com', $project, 'Renewals'), [
            'registrar' => 'Porkbun LLC',
            'expires_at' => $expiry,
            'days_left' => intdiv($expiry, 86400) - intdiv($row['last_checked_at'], 86400),
            'status' => 'ok',
            'last_checked_at' => $domains->get($id)['last_checked_at'],
        ]), $row);

        $notFound = $this->call('deedDomainRefresh', ['domain_id' => $missing]);
        $this->assertSame(array_replace($this->pendingRow($missing, 'missing.com'), [
            'status' => 'not_found',
            'last_checked_at' => $domains->get($missing)['last_checked_at'],
        ]), $notFound);
        $this->assertNull($this->call('deedDomainRefresh', ['domain_id' => $missing + 1]));
        $this->assertInvalidParams('deedDomainRefresh', []);
        $this->assertInvalidParams('deedDomainRefresh', ['domain_id' => (string) $id]);
    }

    public function testRefreshGoesThroughRefreshService(): void
    {
        $_SESSION['user'] = ['id' => 1, 'role' => Role::APP_MANAGER];
        $id = $this->container['deedDomainModel']->create('example.com', 1);
        $service = $this->getMockBuilder(\stdClass::class)->addMethods(['refresh'])->getMock();
        $service->expects($this->once())->method('refresh')->with($id)->willReturn(null);
        $this->container['deedRefreshService'] = $service;

        $this->assertNull($this->call('deedDomainRefresh', ['domain_id' => $id]));
    }

    public function testLookupClassifiesLikeThePage(): void
    {
        $_SESSION['user'] = ['id' => 1, 'role' => Role::APP_MANAGER];
        $this->allowFixtures([
            'https://data.iana.org/rdap/dns.json' => 'iana-dns.json',
            'https://rdap.verisign.com/com/v1/domain/example.com' => 'verisign-com.json',
            'https://cart-before.porkbun.horse/rdap/domain/MADEINNEWBURGH.COM' => 'porkbun-referral.json',
            'https://data.iana.org/rdap/ipv4.json' => 'iana-ipv4.json',
            'https://rdap.arin.net/registry/ip/192.0.2.1' => 'ip-arin.json',
            'https://data.iana.org/rdap/ipv6.json' => 'iana-ipv6.json',
            'https://rdap.apnic.net/ip/2001:db8::1' => 'not-found.txt',
            'https://data.iana.org/rdap/asn.json' => 'iana-asn.json',
            'https://rdap.arin.net/registry/autnum/15169' => 'autnum-arin.json',
        ]);

        $domain = $this->call('deedLookup', ['query' => 'example.com']);
        $this->assertSame(['type', 'value', 'record'], array_keys($domain));
        $this->assertSame('domain', $domain['type']);
        $this->assertSame('example.com', $domain['value']);
        $this->assertSame('Porkbun LLC', $domain['record']['registrar']);
        $this->assertSame($domain, $this->call('deedLookup', ['query' => ' Example.COM. ']));

        $ipv4 = $this->call('deedLookup', ['query' => '192.0.2.1']);
        $this->assertSame('network', $ipv4['type']);
        $this->assertSame('192.0.2.1', $ipv4['value']);
        $this->assertSame('NET-8-8-8-0-2', $ipv4['record']['handle']);
        $this->assertSame([
            'type' => 'network',
            'value' => '2001:db8::1',
            'record' => ['status' => 'not_found', 'rdap_url' => 'https://rdap.apnic.net/ip/2001:db8::1'],
        ], $this->call('deedLookup', ['query' => '2001:db8::1']));

        $asn = $this->call('deedLookup', ['query' => 'AS15169']);
        $this->assertSame('autnum', $asn['type']);
        $this->assertSame('AS15169', $asn['value']);
        $this->assertSame('AS15169', $asn['record']['handle']);
        $this->assertSame($asn, $this->call('deedLookup', ['query' => '15169']));

        foreach (['bad_name', 'bücher.example', 15169] as $invalidQuery) {
            $this->assertInvalidParams('deedLookup', ['query' => $invalidQuery]);
        }
        $this->assertInvalidParams('deedLookup', []);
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

    public function testAddRefusesOversizedInputWithAClearReason(): void
    {
        $manager = (int) $this->container['userModel']->create(['username' => 'manager', 'role' => Role::APP_MANAGER]);
        $_SESSION['user'] = ['id' => $manager, 'role' => Role::APP_MANAGER];
        $names = array_map(static fn (int $i): string => 'd'.$i.'.example', range(1, 101));

        foreach ([
            [['domains' => $names], 'Add at most 100 domains at a time.'],
            [['domains' => implode(' ', $names)], 'Add at most 100 domains at a time.'],
            [['domains' => 'a.com'.str_repeat(' ', 16380)], 'Domain input is limited to 16 KB.'],
        ] as [$params, $reason]) {
            try {
                $this->call('deedDomainAdd', $params);
                $this->fail('deedDomainAdd accepted oversized input');
            } catch (ResponseException $exception) {
                $this->assertSame(-32602, $exception->getCode());
                $this->assertSame('Invalid params', $exception->getMessage());
                $this->assertSame($reason, $exception->getData());
            }
        }
        $this->assertSame([], $this->container['deedDomainModel']->listAll());

        $added = $this->call('deedDomainAdd', ['domains' => array_slice($names, 0, 100)]);
        $this->assertCount(100, $added['added']);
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

    private function allowFixtures(array $fixtures): void
    {
        $fetcher = $this->createMock(HttpFetcher::class);
        $fetcher->expects($this->exactly(count($fixtures)))->method('fetch')
            ->willReturnCallback(function (string $url) use (&$fixtures): HttpResponse {
                $this->assertArrayHasKey($url, $fixtures);
                $fixture = $fixtures[$url];
                unset($fixtures[$url]);

                return new HttpResponse(
                    $fixture === 'not-found.txt' ? 404 : 200,
                    file_get_contents(__DIR__.'/fixtures/'.$fixture)
                );
            });
        $this->container['deedHttp'] = $fetcher;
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
