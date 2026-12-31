<?php

namespace Kanboard\Plugin\Deed\Test;

use DateTimeImmutable;
use Kanboard\Action\Base as Action;
use Kanboard\Core\Security\Role;
use Kanboard\Model\ActionModel;
use Kanboard\Model\TaskModel;
use Kanboard\Plugin\Deed\Trigger\ForemanJob;
use Kanboard\Plugin\Deed\Trigger\SystemContext;
use Kanboard\Plugin\Deed\Trigger\WebCron;
use KanboardTests\units\Base;
use RuntimeException;
use function Kanboard\Plugin\Deed\Schema\version_1;

require_once 'tests/units/Base.php';
require_once __DIR__.'/ReleasesConnection.php';

/** Background work belongs to Kanboard, not to whoever's page visit happened to start it. */
class SystemContextTest extends Base
{
    use ReleasesConnection;

    private int $visitor;
    private int $colleague;
    private int $visible;
    private int $private;

    protected function setUp(): void
    {
        parent::setUp();
        $users = $this->container['userModel'];
        $this->visitor = $users->create(['username' => 'visitor', 'role' => Role::APP_USER]);
        $this->colleague = $users->create(['username' => 'colleague', 'role' => Role::APP_USER]);
        $this->visible = $this->container['projectModel']->create(['name' => 'Visible']);
        $this->private = $this->container['projectModel']->create(['name' => 'Private']);
        $this->container['projectUserRoleModel']->addUser($this->visible, $this->visitor, Role::PROJECT_MEMBER);
        foreach ([$this->visible, $this->private] as $project) {
            $this->container['projectUserRoleModel']->addUser($project, $this->colleague, Role::PROJECT_MEMBER);
            // An automatic action both projects have: new tasks go to the colleague.
            $this->container['actionModel']->create([
                'project_id' => $project,
                'event_name' => TaskModel::EVENT_CREATE_UPDATE,
                'action_name' => '\Kanboard\Action\TaskAssignSpecificUser',
                'params' => [
                    'column_id' => $this->container['columnModel']->getFirstColumnId($project),
                    'user_id' => $this->colleague,
                ],
            ]);
        }
        $this->container['userSession']->initialize($users->getById($this->visitor));
        $this->container['actionManager']->attachEvents();
    }

    private function newTask(int $project): array
    {
        $id = $this->container['taskCreationModel']->create(['title' => 'T', 'project_id' => $project]);

        return $this->container['taskFinderModel']->getById($id);
    }

    public function testWorkBelongsToNobodyAndEveryProjectsAutomaticActionsRun(): void
    {
        $tasks = (new SystemContext($this->container))->run(
            fn (): array => [$this->newTask($this->private), $this->newTask($this->visible)]
        );

        foreach ($tasks as $task) {
            $this->assertSame(0, (int) $task['creator_id']);
            $this->assertSame($this->colleague, (int) $task['owner_id'], 'The automatic action ran.');
        }
    }

    public function testTheVisitorIsBackAfterwardsWithTheirOwnAutomaticActions(): void
    {
        $session = $this->container['userSession'];

        $this->assertSame('result', (new SystemContext($this->container))->run(function (): string {
            $this->assertFalse($this->container['userSession']->isLogged());
            $this->assertSame(0, $this->container['userSession']->getId());
            $this->assertSame('', $this->container['userSession']->getRole());
            $this->assertSame([], $this->container['userSession']->getAll());
            $this->assertSame($this->visitor, (int) $_SESSION['user']['id'], 'The stored session is never touched.');

            return 'result';
        }));

        $this->assertSame($session, $this->container['userSession']);
        $this->assertSame($this->visitor, (int) $this->container['userSession']->getId());
        $this->assertSame($this->visitor, (int) $this->newTask($this->visible)['creator_id']);
        $this->assertSame($this->colleague, (int) $this->newTask($this->visible)['owner_id']);
        $this->assertSame(0, (int) $this->newTask($this->private)['owner_id']);
    }

    public function testTheVisitorIsBackAfterAFailure(): void
    {
        $session = $this->container['userSession'];
        try {
            (new SystemContext($this->container))->run(static fn () => throw new RuntimeException('stopped'));
            $this->fail('The failure should reach the caller.');
        } catch (RuntimeException $exception) {
            $this->assertSame('stopped', $exception->getMessage());
        }

        $this->assertSame($session, $this->container['userSession']);
        $this->assertSame($this->visitor, (int) $this->container['userSession']->getId());
    }

    /** The database can fail at any moment. The rest of the request must still be the visitor's. */
    public function testTheVisitorIsBackWhenTheSystemsAutomaticActionsCannotBeLoaded(): void
    {
        $session = $this->container['userSession'];
        $before = $this->actionListeners();
        $this->assertNotSame([], $before);
        $this->breakActions(failing: 'getAll');

        try {
            (new SystemContext($this->container))->run(fn () => $this->fail('The work must not start.'));
            $this->fail('The failure should reach the caller.');
        } catch (RuntimeException $exception) {
            $this->assertSame('database gone', $exception->getMessage());
        }

        $this->assertSame($session, $this->container['userSession']);
        $this->assertSame($before, $this->actionListeners());
    }

    public function testTheVisitorsOwnAutomaticActionsComeBackWithoutAskingTheDatabase(): void
    {
        $session = $this->container['userSession'];
        $before = $this->actionListeners();
        $this->breakActions(failing: 'getAllByUser');

        $this->assertSame('result', (new SystemContext($this->container))->run(function () use ($before): string {
            $this->assertNotSame($before, $this->actionListeners());

            return 'result';
        }));

        $this->assertSame($session, $this->container['userSession']);
        $this->assertSame($before, $this->actionListeners(), 'The very same listeners, and none of the system\'s.');
    }

    private function actionListeners(): array
    {
        $found = [];
        foreach ($this->container['dispatcher']->getListeners() as $event => $listeners) {
            foreach ($listeners as $listener) {
                if (is_array($listener) && $listener[0] instanceof Action) {
                    $found[] = [$event, $listener];
                }
            }
        }

        return $found;
    }

    private function breakActions(string $failing): void
    {
        $model = $this->createMock(ActionModel::class);
        foreach (['getAll', 'getAllByUser'] as $method) {
            $call = $model->method($method);
            $method === $failing ? $call->willThrowException(new RuntimeException('database gone')) : $call->willReturn([]);
        }

        unset($this->container['actionModel']);
        $this->container['actionModel'] = $model;
    }

    public function testBothBackgroundTriggersSweepAsTheSystem(): void
    {
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $pdo = $this->container['db']->getConnection();
        version_1($pdo);
        $pdo->exec("INSERT INTO deed_domains (name, created_by, created_at) VALUES ('example.com', 1, 0)");
        $this->container['deedRefreshService'] = $service = new class($this->container) {
            public array $seen = [];

            public function __construct(private $container)
            {
            }

            public function sweep(): array
            {
                $this->seen[] = $this->container['userSession']->isLogged();

                return ['refreshed' => 1, 'failed' => 0, 'skipped' => 0];
            }
        };
        $noon = new DateTimeImmutable('2026-11-23 12:00:00Z');

        $this->assertTrue((new WebCron($this->container))->maybeRun($noon));
        (new ForemanJob($this->container, $noon->getTimestamp(...)))->run($noon->getTimestamp() + 10, 'web');

        $this->assertSame([false, false], $service->seen);
        $this->assertTrue($this->container['userSession']->isLogged());
    }
}
