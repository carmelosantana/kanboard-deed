<?php

namespace Kanboard\Plugin\Deed\Test;

use Closure;
use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Deed\Client\HttpFetcher;
use Kanboard\Plugin\Deed\Client\Resolver;
use Kanboard\Plugin\Deed\Plugin;
use KanboardTests\units\Base;
use PDO;
use RuntimeException;
use function Kanboard\Plugin\Deed\Schema\version_1;

require_once 'tests/units/Base.php';
require_once __DIR__.'/ReleasesConnection.php';

/** The handlers behind mcp-tools.json. No request leaves the test: see stubbedFetcher(). */
final class McpDomainsTest extends Base
{
    use ReleasesConnection;

    private const DAY = 86400;
    private const ACCESS_DENIED = 'Access denied';

    private Plugin $plugin;
    private PDO $pdo;
    /** @var list<array> cURL options of every request. */
    private array $requests = [];
    /** Canned answers by URL: [status, body or redirect target], or an exception. */
    private array $answers = [];
    /** How long each request takes. */
    private float $seconds = 0;
    private float $now = 1700000000;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $this->pdo = $this->container['db']->getConnection();
        version_1($this->pdo);
        $this->plugin = new Plugin($this->container);
        $this->plugin->initialize();
        $this->container['deedHttp'] = $this->stubbedFetcher();
    }

    // Who may call what

    public static function callers(): iterable
    {
        yield 'administrator' => [Role::APP_ADMIN, true];
        yield 'app manager' => [Role::APP_MANAGER, true];
        yield 'user' => [Role::APP_USER, false];
        yield 'nobody' => [null, false];
    }

    /**
     * Catches: a handler that forgets its manager check, or a tool shown to people who cannot use it.
     * @dataProvider callers
     */
    public function testOnlyManagersReachTheManagerActions(?string $role, bool $allowed): void
    {
        $this->watch('example.com');
        $this->answers = $this->registry('example.org') + $this->registry('example.com');
        $this->signIn($role);

        foreach ([
            'getDomain' => ['name' => 'example.com'],
            'addDomains' => ['domains' => ['example.net']],
            'refreshDomain' => ['name' => 'example.com'],
            'assignDomain' => ['name' => 'example.com', 'assignee_id' => 0],
            'lookup' => ['query' => 'example.org'],
        ] as $handler => $args) {
            if ($allowed) {
                $this->assertIsArray($this->call($handler, $args), $handler);
            } else {
                $this->assertRefused(self::ACCESS_DENIED, $handler, $args);
            }
        }
        $this->assertSame($allowed, $this->requests !== []);
        $this->assertSame($allowed, $this->container['deedDomainModel']->getByName('example.net') !== null);
        $this->assertSame(
            ['deed_domains' => $role !== null, 'deed_watch' => $allowed, 'deed_lookup' => $allowed, 'deed_other' => false],
            array_combine(
                $names = ['deed_domains', 'deed_watch', 'deed_lookup', 'deed_other'],
                array_map($this->plugin->isMcpToolEnabled(...), $names)
            )
        );
    }

    public static function projectRoles(): iterable
    {
        yield 'manager' => [Role::PROJECT_MANAGER, true];
        yield 'member' => [Role::PROJECT_MEMBER, true];
        yield 'viewer' => [Role::PROJECT_VIEWER, true];
        yield 'custom role' => ['Limited', true];
        yield 'outsider' => [null, false];
    }

    /**
     * Catches: a user reading a project they cannot open, seeing other projects' domains, or getting more than
     * the project page shows.
     * @dataProvider projectRoles
     */
    public function testAUserListsOnlyAProjectTheyCanOpen(?string $role, bool $allowed): void
    {
        $mine = $this->project('Mine');
        $other = $this->project('Other');
        $this->watch('mine.example', $mine, 10);
        $this->watch('other.example', $other, 5);
        $this->watch('loose.example', 0, 1);
        $this->signIn(Role::APP_USER, [$mine => $role]);

        $this->assertRefused('project_id is required', 'listDomains', []);
        $this->assertRefused(self::ACCESS_DENIED, 'listDomains', ['project_id' => $other]);
        $this->assertRefused(self::ACCESS_DENIED, 'listDomains', ['project_id' => 99999]);
        if (!$allowed) {
            $this->assertRefused(self::ACCESS_DENIED, 'listDomains', ['project_id' => $mine]);
            return;
        }

        $this->assertSame([
            'domains' => [[
                'name' => 'mine.example',
                'registrar' => 'Registrar of mine.example',
                'expires_at' => $this->iso($this->expiry(10)),
                'status' => 'ok',
            ]],
            'total' => 1,
            'unknown_expiry' => 0,
            'next_offset' => null,
        ], $this->call('listDomains', ['project_id' => $mine]));
    }

    public function testNobodyCannotList(): void
    {
        $project = $this->project('Any');
        $this->signIn(null);

        $this->assertRefused(self::ACCESS_DENIED, 'listDomains', ['project_id' => $project]);
        $this->assertRefused(self::ACCESS_DENIED, 'listDomains', []);
    }

    // Reading

    public function testAManagerListsEveryDomainWithTheWatchlistColumns(): void
    {
        $project = $this->project('Renewals');
        $this->watch('late.example', $project, 40);
        $this->watch('soon.example', 0, 3);
        $this->signIn(Role::APP_MANAGER);

        $result = $this->call('listDomains', []);
        $this->assertSame(['soon.example', 'late.example'], array_column($result['domains'], 'name'));
        $this->assertSame([
            'name' => 'late.example',
            'registrar' => 'Registrar of late.example',
            'expires_at' => $this->iso($this->expiry(40)),
            'days_left' => 40,
            'status' => 'ok',
            'project_id' => $project,
            'project_name' => 'Renewals',
            'assignee_id' => 0,
            'last_checked_at' => '2023-11-14T22:13:20Z',
            'stale' => true,
            'last_error' => null,
        ], $result['domains'][1]);
        $this->assertSame(['late.example'], array_column($this->call('listDomains', ['project_id' => $project])['domains'], 'name'));
        $this->assertSame([], $this->call('listDomains', ['project_id' => 99999])['domains']);
    }

    /** Catches: an off-by-one day, expired domains dropped, or an unknown expiry treated as urgent or left unsaid. */
    public function testExpiryFilterKeepsExpiredDomainsAndCountsUnknownOnes(): void
    {
        $project = $this->project('Some');
        $this->watch('expired.example', 0, -5);
        $this->watch('today.example', $project, 0);
        $this->watch('edge.example', 0, 30);
        $this->watch('after.example', 0, 31);
        $this->watch('unknown.example');
        $this->watch('unknown-too.example', $project);
        $this->signIn(Role::APP_MANAGER);

        foreach ([0 => ['expired.example', 'today.example'], 30 => ['expired.example', 'today.example', 'edge.example']] as $days => $names) {
            $result = $this->call('listDomains', ['expiring_within_days' => $days]);
            $this->assertSame($names, array_column($result['domains'], 'name'));
            $this->assertSame([count($names), 2], [$result['total'], $result['unknown_expiry']]);
        }
        $all = $this->call('listDomains', []);
        $this->assertSame([6, 2], [$all['total'], $all['unknown_expiry']]);
        $some = $this->call('listDomains', ['expiring_within_days' => 30, 'project_id' => $project]);
        $this->assertSame([1, 1], [$some['total'], $some['unknown_expiry']]);
    }

    /** Catches: an unbounded list, and a next_offset that skips rows or never ends. */
    public function testPagesCoverTheListOnceAndLimitsAreEnforced(): void
    {
        foreach (range(1, 30) as $day) {
            $this->watch("d$day.example", 0, $day);
        }
        $this->signIn(Role::APP_MANAGER);

        $first = $this->call('listDomains', []);
        $this->assertSame([25, 30, 25], [count($first['domains']), $first['total'], $first['next_offset']]);
        $rest = $this->call('listDomains', ['offset' => 25]);
        $this->assertSame([5, 30, null], [count($rest['domains']), $rest['total'], $rest['next_offset']]);
        $this->assertCount(30, array_unique(array_column([...$first['domains'], ...$rest['domains']], 'name')));
        $this->assertSame(1, $this->call('listDomains', ['limit' => 1])['next_offset']);
        $this->assertNull($this->call('listDomains', ['limit' => 30])['next_offset']);
        $this->assertCount(30, $this->call('listDomains', ['limit' => 100])['domains']);
        $this->assertSame([], $this->call('listDomains', ['offset' => 500])['domains']);
        $this->assertRefused('limit must be from 1 to 100', 'listDomains', ['limit' => 101]);
        $this->assertRefused('limit must be from 1 to 100', 'listDomains', ['limit' => 0]);
        $this->assertRefused('offset must be 0 or more', 'listDomains', ['offset' => -1]);
        $this->assertRefused('expiring_within_days must be 0 or more', 'listDomains', ['expiring_within_days' => -1]);
    }

    public function testGetReturnsTheRecordWithItsNewestChanges(): void
    {
        $id = $this->watch('example.com', 0, 12);
        $this->pdo->prepare('UPDATE deed_domains SET nameservers = ?, statuses = ?, registered_at = ? WHERE id = ?')
            ->execute(['["ns1.example.com"]', '["active"]', 1600000000, $id]);
        for ($i = 0; $i < 13; ++$i) {
            $this->container['deedSnapshotModel']->add($id, 1700000000 + $i, json_encode([
                'registrar' => "Registrar $i", 'registry_expires_at' => 1800000000 + $i, 'nameservers' => ["ns$i.example.com"], 'statuses' => [],
            ]));
        }
        $this->signIn(Role::APP_MANAGER);

        $record = $this->call('getDomain', ['name' => ' EXAMPLE.com. ']);
        $this->assertSame('example.com', $record['name']);
        $this->assertSame($this->iso($this->expiry(12)), $record['expires_at']);
        $this->assertSame('2020-09-13T12:26:40Z', $record['registered_at']);
        $this->assertSame([['ns1.example.com'], ['active'], null], [$record['nameservers'], $record['statuses'], $record['renewal_task_id']]);
        $this->assertCount(10, $record['changes']);
        $this->assertTrue($record['changes_truncated']);
        $this->assertSame([
            'observed_at' => '2023-11-14T22:13:32Z',
            'changes' => [
                ['field' => 'registrar', 'before' => 'Registrar 11', 'after' => 'Registrar 12'],
                ['field' => 'registry_expires_at', 'before' => '2027-01-15T08:00:11Z', 'after' => '2027-01-15T08:00:12Z'],
                ['field' => 'nameservers', 'before' => ['ns11.example.com'], 'after' => ['ns12.example.com']],
            ],
        ], $record['changes'][0]);
        // The oldest one returned still compares with the row before it.
        $this->assertSame('Registrar 2', $record['changes'][9]['changes'][0]['before']);
        $history = $this->container['deedSnapshotModel']->history($id, 2);
        $this->assertSame([2, 'Registrar 10'], [count($history), $history[1]['changes']['registrar']['before']]);

        $this->assertRefused('missing.example is not on the watchlist', 'getDomain', ['name' => 'missing.example']);
        $this->assertRefused('Punycode', 'getDomain', ['name' => 'bücher.example']);
        $this->assertRefused('not a valid domain name', 'getDomain', ['name' => 'nope']);
    }

    /** Catches: naming a task in a project the caller cannot open. */
    public function testGetNamesTheRenewalTaskOnlyToThoseWhoCanOpenIt(): void
    {
        $project = $this->project('Private renewals');
        $id = $this->watch('example.com', $project, 5);
        $task = $this->renewalTask($id, $project);

        $this->signIn(Role::APP_MANAGER);
        $this->assertNull($this->call('getDomain', ['name' => 'example.com'])['renewal_task_id']);
        $this->signIn(Role::APP_MANAGER, [$project => Role::PROJECT_VIEWER]);
        $this->assertSame($task, $this->call('getDomain', ['name' => 'example.com'])['renewal_task_id']);
        $this->signIn(Role::APP_ADMIN);
        $this->assertSame($task, $this->call('getDomain', ['name' => 'example.com'])['renewal_task_id']);
    }

    /** Catches: a database message, or kilobytes of registrar text, reaching an agent. */
    public function testStoredTextIsBoundedAndErrorsAreCodes(): void
    {
        $id = $this->watch('example.com', 0, 5);
        $update = $this->pdo->prepare('UPDATE deed_domains SET last_error = ?, statuses = ?, nameservers = ? WHERE id = ?');
        $many = json_encode(array_fill(0, 80, str_repeat('é', 300)), JSON_UNESCAPED_UNICODE);
        $update->execute(['SQLSTATE[HY000]: General error: no such table: secrets', $many, '["ns1.example.com", {"a": 1}, 7]', $id]);
        $this->signIn(Role::APP_MANAGER);

        $record = $this->call('getDomain', ['name' => 'example.com']);
        $this->assertSame('internal_error', $record['last_error']);
        $this->assertSame('internal_error', $this->call('listDomains', [])['domains'][0]['last_error']);
        $this->assertCount(50, $record['statuses']);
        $this->assertSame(255, mb_strlen($record['statuses'][0]));
        $this->assertSame(['ns1.example.com'], $record['nameservers']);

        $update->execute(['http_503', '[]', '[]', $id]);
        $this->assertSame('http_503', $this->call('getDomain', ['name' => 'example.com'])['last_error']);
    }

    /** Catches: a cache, audit or "last seen" write behind the tool that read-only tokens may call. */
    public function testReadingWritesNothing(): void
    {
        $project = $this->project('Read');
        $this->renewalTask($this->watch('example.com', $project, 5), $project);
        $this->signIn(Role::APP_ADMIN);
        $before = $this->tables();

        $this->call('listDomains', ['project_id' => $project, 'expiring_within_days' => 30]);
        $this->call('getDomain', ['name' => 'example.com']);
        $this->signIn(Role::APP_USER, [$project => Role::PROJECT_VIEWER], 'viewer');
        $this->call('listDomains', ['project_id' => $project]);

        $this->assertSame($before, $this->tables());
        $this->assertSame([], $this->requests);
    }

    // Adding and assigning

    public function testAddReportsEachNameAndAppliesTheLink(): void
    {
        $project = $this->project('Renewals');
        $this->watch('old.example');
        $user = $this->signIn(Role::APP_MANAGER, [$project => Role::PROJECT_MEMBER]);

        $result = $this->call('addDomains', [
            'domains' => ['New.example', 'new.example.', 'old.example', 'bücher.example', 'not a name', str_repeat('x', 300)],
            'project_id' => $project,
            'assignee_id' => $user,
        ]);
        $this->assertSame([['new.example'], ['old.example']], [$result['added'], $result['existing']]);
        $this->assertSame([
            ['name' => 'bücher.example', 'reason' => 'use_punycode'],
            ['name' => 'not', 'reason' => 'invalid_domain'],
            ['name' => 'a', 'reason' => 'invalid_domain'],
            ['name' => 'name', 'reason' => 'invalid_domain'],
            ['name' => str_repeat('x', 255), 'reason' => 'invalid_domain'],
        ], $result['invalid']);
        $added = $this->container['deedDomainModel']->getByName('new.example');
        $this->assertSame(
            [$project, $user, $user, 'pending'],
            [(int) $added['project_id'], (int) $added['assignee_id'], (int) $added['created_by'], $added['status']]
        );
        // A name already watched keeps its own link.
        $this->assertSame(0, (int) $this->container['deedDomainModel']->getByName('old.example')['project_id']);
        $this->assertSame([], $this->requests);
    }

    public function testAddTakesAHundredNamesAndNoMore(): void
    {
        $this->signIn(Role::APP_MANAGER);
        $names = array_map(static fn (int $i): string => "d$i.example", range(1, 101));

        $this->assertRefused('at most 100 domains', 'addDomains', ['domains' => $names]);
        // One list entry cannot smuggle in several names past the limit.
        $this->assertRefused('at most 100 domains', 'addDomains', ['domains' => [implode(',', $names)]]);
        $this->assertRefused('at least one domain', 'addDomains', ['domains' => []]);
        $this->assertRefused('at least one domain', 'addDomains', ['domains' => [' ', ',']]);
        $this->assertSame([], $this->container['deedDomainModel']->listAll());
        $this->assertCount(100, $this->call('addDomains', ['domains' => array_slice($names, 0, 100)])['added']);
    }

    public static function unwritableRoles(): iterable
    {
        yield 'viewer' => [Role::PROJECT_VIEWER];
        yield 'custom role' => ['Limited'];
        yield 'not a member' => [null];
    }

    /**
     * Catches: linking to, keeping or refreshing into a project the caller cannot write to. A custom role may be
     * limited to its assigned tasks, so it never counts as write access.
     * @dataProvider unwritableRoles
     */
    public function testEveryWriteNeedsWriteAccessToTheProject(?string $role): void
    {
        $project = $this->project('Read only');
        $own = $this->project('Own');
        $this->watch('linked.example', $project, 5);
        $this->watch('loose.example', 0, 5);
        $this->watch('moved.example', $own, 5);
        $this->renewalTask((int) $this->container['deedDomainModel']->getByName('moved.example')['id'], $project);
        $this->signIn(Role::APP_MANAGER, [$project => $role, $own => Role::PROJECT_MEMBER]);
        $before = $this->tables();

        $refusal = 'not a project manager or member';
        $this->assertRefused($refusal, 'addDomains', ['domains' => ['new.example'], 'project_id' => $project]);
        $this->assertRefused($refusal, 'addDomains', ['domains' => ['new.example'], 'project_id' => 99999]);
        $this->assertRefused($refusal, 'assignDomain', ['name' => 'loose.example', 'project_id' => $project]);
        $this->assertRefused($refusal, 'assignDomain', ['name' => 'linked.example', 'project_id' => $project]);
        // Leaving project_id out keeps the project, which needs the same access.
        $this->assertRefused($refusal, 'assignDomain', ['name' => 'linked.example', 'assignee_id' => 0]);
        $this->assertRefused('cannot write to', 'refreshDomain', ['name' => 'linked.example']);
        // The linked project is writable, but an open renewal task still sits in the other one.
        $this->assertRefused('cannot write to', 'refreshDomain', ['name' => 'moved.example']);
        $this->assertSame($before, $this->tables());

        $this->container['configModel']->save(['deed_default_project_id' => $project]);
        $before = $this->tables();
        $this->assertRefused('cannot write to', 'refreshDomain', ['name' => 'loose.example']);
        // Without a project the renewal tasks go to the default one.
        $this->assertRefused('Give project_id', 'addDomains', ['domains' => ['new.example']]);
        $this->assertRefused('Give project_id', 'addDomains', ['domains' => ['new.example'], 'project_id' => 0]);
        $this->assertRefused('Give project_id', 'assignDomain', ['name' => 'moved.example', 'project_id' => 0]);
        $this->assertRefused('Give project_id', 'assignDomain', ['name' => 'loose.example', 'assignee_id' => 0]);
        $this->assertSame($before, $this->tables());
        $this->assertSame([], $this->requests);
    }

    public function testAssigneeMustBeActiveAndAbleToHoldATaskThere(): void
    {
        $project = $this->project('Renewals');
        $this->watch('example.com', $project);
        $users = $this->container['userModel'];
        $disabled = (int) $users->create(['username' => 'disabled']);
        $users->disable($disabled);
        $outsider = (int) $users->create(['username' => 'outsider']);
        $this->signIn(Role::APP_MANAGER, [$project => Role::PROJECT_MEMBER]);

        foreach (['assignDomain' => ['name' => 'example.com'], 'addDomains' => ['domains' => ['new.example'], 'project_id' => $project]] as $handler => $args) {
            $this->assertRefused('active user', $handler, $args + ['assignee_id' => $disabled]);
            $this->assertRefused('active user', $handler, $args + ['assignee_id' => 99999]);
            $this->assertRefused('hold tasks in that project', $handler, $args + ['assignee_id' => $outsider]);
        }
        $this->assertNull($this->container['deedDomainModel']->getByName('new.example'));
        $this->assertSame(0, (int) $this->container['deedDomainModel']->getByName('example.com')['assignee_id']);
    }

    /** Catches: an argument left out being read as 0, which would silently unlink the domain. */
    public function testAssignKeepsWhatIsLeftOut(): void
    {
        $project = $this->project('Renewals');
        $this->watch('example.com');
        $user = $this->signIn(Role::APP_MANAGER, [$project => Role::PROJECT_MEMBER]);
        $link = fn (array $args): array => array_values(array_intersect_key(
            $this->call('assignDomain', ['name' => 'example.com'] + $args),
            ['project_id' => 1, 'assignee_id' => 1]
        ));

        $this->assertSame([$project, 0], $link(['project_id' => $project]));
        $this->assertSame([$project, $user], $link(['assignee_id' => $user]));
        $this->assertSame([0, $user], $link(['project_id' => 0]));
        $this->assertSame([0, 0], $link(['assignee_id' => 0]));
        $this->assertRefused('project_id, assignee_id or both', 'assignDomain', ['name' => 'example.com']);
        $this->assertRefused('not on the watchlist', 'assignDomain', ['name' => 'missing.example', 'project_id' => 0]);
    }

    // The registry

    public function testRefreshStoresTheRecordAndOpensTheRenewalTask(): void
    {
        $project = $this->project('Renewals');
        $this->watch('example.com', $project);
        $this->answers = $this->registry('example.com', 10);
        $this->signIn(Role::APP_MANAGER, [$project => Role::PROJECT_MEMBER]);

        $record = $this->call('refreshDomain', ['name' => 'example.com']);
        $this->assertSame(['ok', 'Stub Registrar', null], [$record['status'], $record['registrar'], $record['last_error']]);
        $this->assertSame($this->iso($this->expiry(10)), $record['expires_at']);
        $task = $this->container['taskFinderModel']->getById($record['renewal_task_id']);
        $this->assertSame($project, (int) $task['project_id']);
        $this->assertStringStartsWith('Renew example.com', $task['title']);
        $this->assertSame($record, $this->call('getDomain', ['name' => 'example.com']));
        $this->assertRefused('not on the watchlist', 'refreshDomain', ['name' => 'missing.example']);
    }

    public function testAFailedRefreshKeepsTheDataAndSaysWhy(): void
    {
        $this->watch('example.com', 0, 100);
        $this->answers = ['https://rdap.stub.example/domain/example.com' => [503, '']] + $this->registry('example.com');
        $this->signIn(Role::APP_MANAGER);

        $record = $this->call('refreshDomain', ['name' => 'example.com']);
        $this->assertSame(['error', 'http_503'], [$record['status'], $record['last_error']]);
        $this->assertSame($this->iso($this->expiry(100)), $record['expires_at']);
    }

    public static function registryHandlers(): iterable
    {
        yield 'refresh' => ['refreshDomain', ['name' => 'example.com'], 'last_error'];
        yield 'lookup' => ['lookup', ['query' => 'example.com'], 'referral_error'];
    }

    /**
     * Catches: a handler that runs without the time limit, so slow registries hold the request past 60 seconds.
     * @dataProvider registryHandlers
     */
    public function testSlowRegistriesStopWithinFortySeconds(string $handler, array $args, string $errorField): void
    {
        $this->watch('example.com');
        $this->answers = $this->registry('example.com', 100, 'https://r0.stub.example/');
        $record = $this->answers['https://rdap.stub.example/domain/example.com'];
        $this->answers = [
            'https://rdap.stub.example/domain/example.com' => [302, 'https://h1.stub.example/'],
            'https://h1.stub.example/' => [302, 'https://h2.stub.example/'],
            'https://h2.stub.example/' => $record,
            'https://r0.stub.example/' => [302, 'https://r1.stub.example/'],
            'https://r1.stub.example/' => $record,
        ] + $this->answers;
        $this->seconds = 9;
        $this->signIn(Role::APP_MANAGER);

        $start = $this->now;
        $result = $this->call($handler, $args);
        $this->assertSame(['ok', 'deadline_exceeded'], [$result['status'], $result[$errorField]]);
        $this->assertLessThanOrEqual(40.0, $this->now - $start);
        $this->assertSame(4000, end($this->requests)[CURLOPT_TIMEOUT_MS]);
    }

    public function testLookupClassifiesAndBoundsTheAnswer(): void
    {
        $this->watch('example.com');
        $network = ['objectClassName' => 'ip network', 'name' => str_repeat('N', 400), 'handle' => ['odd'], 'startAddress' => '8.8.8.0', 'endAddress' => '8.8.8.255'];
        $autnum = ['objectClassName' => 'autnum', 'name' => 'STUB', 'startAutnum' => 64500, 'endAutnum' => 64500];
        $this->answers = [
            'https://rdap.stub.example/ip/8.8.8.8' => [200, json_encode($network)],
            'https://rdap.stub.example/autnum/64500' => [200, json_encode($autnum)],
            'https://rdap.stub.example/domain/free.example' => [404, ''],
        ] + $this->registry('example.com', 10);
        $this->signIn(Role::APP_MANAGER);

        $domain = $this->call('lookup', ['query' => ' Example.COM ']);
        $this->assertSame(['domain', 'example.com', 'ok', true], [$domain['type'], $domain['value'], $domain['status'], $domain['watched']]);
        $this->assertSame($this->iso($this->expiry(10)), $domain['registry_expires_at']);
        $this->assertSame(['ns1.stub.example'], $domain['nameservers']);
        $ip = $this->call('lookup', ['query' => '8.8.8.8']);
        $this->assertSame(['network', 'ok', str_repeat('N', 255), ['odd']], [$ip['type'], $ip['status'], $ip['name'], $ip['handle']]);
        $this->assertArrayNotHasKey('watched', $ip);
        $this->assertSame(['autnum', 'AS64500', '64500'], array_values(array_intersect_key($this->call('lookup', ['query' => 'as64500']), ['type' => 1, 'value' => 1, 'range' => 1])));
        $free = $this->call('lookup', ['query' => 'free.example']);
        $this->assertSame(['not_found', false], [$free['status'], $free['watched']]);

        $this->assertRefused('domain name, IP address or ASN', 'lookup', ['query' => 'nope']);
        $this->assertRefused('Punycode', 'lookup', ['query' => 'bücher.example']);
    }

    /** Catches: an exception's own text in a lookup answer. */
    public function testALookupErrorIsACode(): void
    {
        $this->answers = ['https://rdap.stub.example/domain/example.com' => new RuntimeException('SQLSTATE[42S02] at /var/www/app')] + $this->registry('example.com');
        $this->signIn(Role::APP_MANAGER);

        $result = $this->call('lookup', ['query' => 'example.com']);
        $this->assertSame(['error', 'internal_error'], [$result['status'], $result['error']]);
    }

    // Helpers

    private function call(string $handler, array $args): array
    {
        return $this->plugin->getMcpHandlers()[$handler]($args);
    }

    private function assertRefused(string $message, string $handler, array $args): void
    {
        try {
            $this->call($handler, $args);
        } catch (AccessDeniedException) {
            $this->assertSame(self::ACCESS_DENIED, $message, $handler);
            return;
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString($message, $error->getMessage(), $handler);
            return;
        }
        $this->fail("$handler was not refused: $message");
    }

    /** @param array<int, ?string> $projects Project id => project role, or null for no membership. */
    private function signIn(?string $role, array $projects = [], ?string $name = null): int
    {
        $this->container['memoryCache']->flush();
        $_SESSION['user'] = [];
        if ($role === null) {
            unset($_SESSION['user']);
            return 0;
        }
        $id = (int) $this->container['userModel']->create(['username' => $name ?? uniqid('user'), 'role' => $role]);
        foreach ($projects as $project => $projectRole) {
            if ($projectRole === 'Limited') {
                $this->assertNotFalse($this->container['projectRoleModel']->create($project, $projectRole));
            }
            if ($projectRole !== null) {
                $this->container['projectUserRoleModel']->addUser($project, $id, $projectRole);
            }
        }
        $_SESSION['user'] = ['id' => $id, 'username' => $name ?? 'user', 'role' => $role];

        return $id;
    }

    private function project(string $name): int
    {
        return (int) $this->container['projectModel']->create(['name' => $name]);
    }

    private function watch(string $name, int $project = 0, ?int $days = null): int
    {
        $id = $this->container['deedDomainModel']->create($name, 1, $project);
        if ($days !== null) {
            $this->pdo->prepare('UPDATE deed_domains SET registrar = ?, registry_expires_at = ?, status = ?, last_checked_at = ?, last_success_at = ? WHERE id = ?')
                ->execute(['Registrar of '.$name, $this->expiry($days), 'ok', 1700000000, 1700000000, $id]);
        }

        return $id;
    }

    private function renewalTask(int $domain, int $project): int
    {
        $task = (int) $this->container['taskCreationModel']->create(['title' => 'Renew', 'project_id' => $project]);
        $this->pdo->prepare('INSERT INTO deed_renewals (domain_id, cycle_expires_at, task_id, thresholds_sent) VALUES (?, ?, ?, ?)')
            ->execute([$domain, $this->expiry(5), $task, '[]']);

        return $task;
    }

    private function expiry(int $days): int
    {
        return (intdiv(time(), self::DAY) + $days) * self::DAY + 3600;
    }

    private function iso(int $time): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $time);
    }

    /** Everything a Deed tool could write to. */
    private function tables(): array
    {
        $rows = [];
        foreach (['deed_domains', 'deed_snapshots', 'deed_renewals', 'deed_cache', 'settings', 'tasks', 'comments'] as $table) {
            $rows[$table] = $this->pdo->query('SELECT * FROM '.$table.' ORDER BY 1')->fetchAll(PDO::FETCH_ASSOC);
        }

        return $rows;
    }

    /** The directory and one domain's answer. */
    private function registry(string $domain, int $days = 100, ?string $registrar = null): array
    {
        $directory = json_encode(['services' => [[['com', 'org', 'example'], ['https://rdap.stub.example/']]]]);
        $networks = json_encode(['services' => [[['8.0.0.0/8'], ['https://rdap.stub.example/']]]]);
        $numbers = json_encode(['services' => [[['64496-64511'], ['https://rdap.stub.example/']]]]);

        return [
            'https://data.iana.org/rdap/dns.json' => [200, $directory],
            'https://data.iana.org/rdap/ipv4.json' => [200, $networks],
            'https://data.iana.org/rdap/asn.json' => [200, $numbers],
            'https://rdap.stub.example/domain/'.$domain => [200, json_encode([
                'objectClassName' => 'domain',
                'events' => [['eventAction' => 'expiration', 'eventDate' => $this->iso($this->expiry($days))]],
                'entities' => [['roles' => ['registrar'], 'vcardArray' => ['vcard', [['fn', [], 'text', 'Stub Registrar']]]]],
                'nameservers' => [['ldhName' => 'NS1.stub.example']],
                'links' => $registrar === null ? [] : [['rel' => 'related', 'href' => $registrar]],
            ])],
        ];
    }

    /** Deed's real fetcher over $this->answers. A URL without an answer fails the test. */
    private function stubbedFetcher(): HttpFetcher
    {
        return new HttpFetcher(
            '1.0.0',
            'https://board.example/',
            new class extends Resolver {
                public function resolve(string $host): array
                {
                    return ['8.8.8.8'];
                }
            },
            function (array $options): int {
                $this->requests[] = $options;
                $answer = $this->answers[$options[CURLOPT_URL]] ?? null;
                $this->assertNotNull($answer, 'Unexpected request to '.$options[CURLOPT_URL]);
                $limit = ($options[CURLOPT_TIMEOUT_MS] ?? 10000) / 1000;
                $this->now += min($this->seconds, $limit);
                if ($this->seconds > $limit) {
                    throw new RuntimeException('http_transfer_failed');
                }
                if ($answer instanceof RuntimeException) {
                    throw $answer;
                }
                [$status, $body] = $answer;
                if ($status === 302) {
                    $options[CURLOPT_HEADERFUNCTION](null, "Location: $body\r\n");
                } else {
                    $options[CURLOPT_WRITEFUNCTION](null, $body);
                }

                return $status;
            },
            fn (): float => $this->now,
            function (float $seconds): void {
                $this->now += $seconds;
            }
        );
    }
}
