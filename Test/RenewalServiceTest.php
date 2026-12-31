<?php

namespace Kanboard\Plugin\Deed\Test;

use Kanboard\Model\TaskModel;
use Kanboard\Plugin\Deed\Model\RenewalService;
use Kanboard\Plugin\Deed\Plugin;
use Kanboard\Subscriber\ProjectDailySummarySubscriber;
use KanboardTests\units\Base;
use Kanboard\Core\Security\Role;
use PDO;
use RuntimeException;
use SimpleQueue\Queue;
use function Kanboard\Plugin\Deed\Schema\version_1;

require_once 'tests/units/Base.php';
require_once __DIR__.'/ReleasesConnection.php';

class RenewalServiceTest extends Base
{
    use ReleasesConnection;

    private const DAY = 86400;

    private PDO $pdo;
    private RenewalService $renewals;
    private int $expiry;
    private int $project;
    private int $assignee;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        $this->pdo = $this->container['db']->getConnection();
        version_1($this->pdo);
        (new Plugin($this->container))->initialize();
        $this->renewals = $this->container['deedRenewalService'];
        $this->expiry = strtotime('2027-05-15 14:15:00 UTC');
        $this->project = $this->container['projectModel']->create(['name' => 'Renewals']);
        $this->assignee = $this->container['userModel']->create(['username' => 'renewal-owner']);
        $this->container['projectUserRoleModel']->addUser($this->project, $this->assignee, Role::PROJECT_MEMBER);
    }

    public function testRenewalTaskIsUnassignedWhenTheAssigneeIsNotAProjectMember(): void
    {
        $private = $this->container['projectModel']->create(['name' => 'Private']);
        $domain = $this->watch($private);

        $this->evaluate($domain, 30);

        $task = $this->container['taskFinderModel']->getById((int) $this->cycles()[0]['task_id']);
        $this->assertSame($private, (int) $task['project_id']);
        $this->assertSame(0, (int) $task['owner_id']);
    }

    public function testExistingRenewalTaskOwnedByANonMemberIsUnassignedOnTheNextEvaluation(): void
    {
        $private = $this->container['projectModel']->create(['name' => 'Private']);
        $domain = $this->watch($private);
        $this->evaluate($domain, 30);
        $taskId = (int) $this->cycles()[0]['task_id'];
        // A task created before the membership check kept the non-member owner.
        $this->pdo->prepare('UPDATE tasks SET owner_id = ? WHERE id = ?')->execute([$this->assignee, $taskId]);

        $this->evaluate($domain, 20);

        $this->assertSame(0, (int) $this->container['taskFinderModel']->getById($taskId)['owner_id']);
    }

    public function testRenewalOwnerRemovedFromTheProjectIsUnassignedOnTheNextEvaluation(): void
    {
        $domain = $this->watch($this->project);
        $this->evaluate($domain, 30);
        $taskId = (int) $this->cycles()[0]['task_id'];
        $this->assertSame($this->assignee, (int) $this->container['taskFinderModel']->getById($taskId)['owner_id']);

        $this->container['projectUserRoleModel']->removeUser($this->project, $this->assignee);
        $this->evaluate($domain, 14);

        $this->assertSame(0, (int) $this->container['taskFinderModel']->getById($taskId)['owner_id']);
        $this->assertSame(['Expires in 14 days.'], $this->comments($taskId));
    }

    public function testRenewalOwnerWhoIsStillAMemberKeepsTheTask(): void
    {
        $domain = $this->watch($this->project);
        $this->evaluate($domain, 30);
        $taskId = (int) $this->cycles()[0]['task_id'];

        $this->evaluate($domain, 20);
        $this->evaluate($domain, 14);

        $this->assertSame($this->assignee, (int) $this->container['taskFinderModel']->getById($taskId)['owner_id']);
    }

    public function testCreatesAtFirstThresholdUsingEarlierExpiryAndThenCommentsOncePerThreshold(): void
    {
        $domain = $this->watch($this->project);
        $fallback = $this->container['projectModel']->create(['name' => 'Fallback']);
        $this->container['configModel']->save(['deed_default_project_id' => (string) $fallback]);

        $this->evaluate($domain, 31);
        $this->assertSame(0, $this->taskCount());
        $this->assertSame([], $this->cycles());

        $this->evaluate($domain, 30);
        $this->evaluate($domain, 30);
        $this->assertSame(1, $this->taskCount());
        $cycles = $this->cycles();
        $this->assertCount(1, $cycles);
        $this->assertSame((int) $domain['id'], (int) $cycles[0]['domain_id']);
        $this->assertSame($this->expiry, (int) $cycles[0]['cycle_expires_at']);

        $taskId = (int) $cycles[0]['task_id'];
        $task = $this->container['taskFinderModel']->getById($taskId);
        $this->assertSame('Renew example.com (expires 2027-05-15)', $task['title']);
        $this->assertSame($this->expiry, (int) $task['date_due']);
        $this->assertSame($this->project, (int) $task['project_id']);
        $this->assertSame($this->assignee, (int) $task['owner_id']);
        $this->assertSame([], $this->comments($taskId));

        $this->evaluate($domain, 15);
        $this->assertSame([], $this->comments($taskId));
        $this->evaluate($domain, 14);
        $this->evaluate($domain, 14);
        $this->assertSame(['Expires in 14 days.'], $this->comments($taskId));
        $this->evaluate(array_replace($domain, ['status' => 'error']), 7);
        $this->evaluate($domain, 7);
        $this->assertSame(['Expires in 14 days.', 'Expires in 7 days.'], $this->comments($taskId));
        $this->assertSame([14, 7], json_decode($this->cycles()[0]['thresholds_sent'], true));
        $this->assertSame(1, $this->taskCount());
    }

    public function testReminderRoundsUpAtTheSweepHour(): void
    {
        $domain = $this->watch($this->project);
        $this->evaluate($domain, 30);
        $taskId = (int) $this->cycles()[0]['task_id'];
        $now = $this->expiry - 14 * self::DAY + 3600;
        $this->renewals->evaluate($domain, $now);
        $this->renewals->evaluate($domain, $now);

        $this->assertSame(['Expires in 14 days.'], $this->comments($taskId));
    }

    public function testFindsTheNewestOpenRenewalMatchingTheProjectFilter(): void
    {
        $domainId = (int) $this->watch($this->project)['id'];
        $this->assertNull($this->renewals->openRenewalFor($domainId));

        $tasks = $this->container['taskCreationModel'];
        $otherProject = $this->container['projectModel']->create(['name' => 'Other Project']);
        $older = $tasks->create(['title' => 'Older renewal', 'project_id' => $this->project]);
        $newer = $tasks->create(['title' => 'Newer renewal', 'project_id' => $otherProject]);
        $closed = $tasks->create(['title' => 'Closed renewal', 'project_id' => $this->project]);
        $superseded = $tasks->create(['title' => 'Superseded renewal', 'project_id' => $this->project]);
        $this->container['taskStatusModel']->close($closed);
        $insert = $this->pdo->prepare(
            'INSERT INTO deed_renewals (domain_id, cycle_expires_at, task_id, thresholds_sent, closed_at) VALUES (?, ?, ?, ?, ?)'
        );
        $insert->execute([$domainId, $this->expiry, $older, '[]', null]);
        $insert->execute([$domainId, $this->expiry + self::DAY, $newer, '[]', null]);
        $insert->execute([$domainId, $this->expiry + 2 * self::DAY, $closed, '[]', null]);
        $insert->execute([$domainId, $this->expiry + 3 * self::DAY, $superseded, '[]', $this->expiry]);

        $this->assertEquals($newer, $this->renewals->openRenewalFor($domainId)['id']);
        $visible = $this->renewals->openRenewalFor($domainId, fn (int $id): bool => $id === $this->project);
        $this->assertEquals($older, $visible['id']);
        $this->assertNull($this->renewals->openRenewalFor($domainId, static fn (): bool => false));
    }

    public function testLaterExpiryClosesOldCycleAndWaitsForNewThreshold(): void
    {
        $domain = $this->watch($this->project);
        $this->evaluate($domain, 30);
        $taskId = (int) $this->cycles()[0]['task_id'];
        $renewed = strtotime('2028-05-15 14:15:00 UTC');
        $domain['registrar_expires_at'] = $renewed;
        $domain['registry_expires_at'] = $renewed + self::DAY;
        $now = $this->expiry - 20 * self::DAY;

        $this->renewals->evaluate($domain, $now);
        $this->renewals->evaluate($domain, $now);
        $this->assertSame(['Renewed — registry now shows 2028-05-15.'], $this->comments($taskId));
        $this->assertTrue($this->container['taskStatusModel']->isClosed($taskId));
        $this->assertSame($now, (int) $this->cycles()[0]['closed_at']);
        $this->assertSame(1, $this->taskCount());

        $this->renewals->evaluate($domain, $renewed - 31 * self::DAY);
        $this->assertSame(1, $this->taskCount());
        $this->renewals->evaluate($domain, $renewed - 30 * self::DAY);
        $this->renewals->evaluate($domain, $renewed - 30 * self::DAY);

        $this->assertSame(2, $this->taskCount());
        $cycles = $this->cycles();
        $this->assertCount(2, $cycles);
        $this->assertSame($renewed, (int) $cycles[1]['cycle_expires_at']);
        $this->assertNull($cycles[1]['closed_at']);
        $this->assertTrue($this->container['taskStatusModel']->isOpen((int) $cycles[1]['task_id']));
    }

    public function testRenewalLifecycleWithSynchronousProjectMetrics(): void
    {
        $this->dispatcher->addSubscriber(new ProjectDailySummarySubscriber($this->container));
        $domain = $this->watch($this->project);
        $this->evaluate($domain, 30);
        $this->evaluate($domain, 30);
        $taskId = (int) $this->cycles()[0]['task_id'];
        $this->evaluate($domain, 14);
        $this->evaluate($domain, 7);

        $domain['registrar_expires_at'] += 365 * self::DAY;
        $domain['registry_expires_at'] += 365 * self::DAY;
        $this->evaluate($domain, 6);
        $this->evaluate($domain, 6);

        $this->assertSame(1, $this->taskCount());
        $this->assertCount(1, $this->cycles());
        $this->assertTrue($this->container['taskStatusModel']->isClosed($taskId));
        $this->assertSame($this->expiry - 6 * self::DAY, (int) $this->cycles()[0]['closed_at']);
        $this->assertSame([
            'Expires in 14 days.',
            'Expires in 7 days.',
            'Renewed — registry now shows 2028-05-14.',
        ], $this->comments($taskId));
    }

    public function testEarlierExpirySupersedesPreviousCycle(): void
    {
        $domain = $this->watch($this->project);
        $this->evaluate($domain, 30);
        $taskId = (int) $this->cycles()[0]['task_id'];
        $domain['registry_expires_at'] = $this->expiry - self::DAY;
        $this->evaluate($domain, 30);
        $this->evaluate($domain, 30);

        $cycles = $this->cycles();
        $this->assertCount(2, $cycles);
        $this->assertSame(2, $this->taskCount());
        $this->assertSame(['Expiry changed — registry now shows 2027-05-14.'], $this->comments($taskId));
        $this->assertSame($this->expiry - 30 * self::DAY, (int) $cycles[0]['closed_at']);
        $this->assertTrue($this->container['taskStatusModel']->isClosed($taskId));
        $this->assertNull($cycles[1]['closed_at']);
        $this->assertTrue($this->container['taskStatusModel']->isOpen((int) $cycles[1]['task_id']));
    }

    public function testLateCreationAndMissedSweepsCoalesceThresholds(): void
    {
        $domain = $this->watch($this->project);
        $this->evaluate($domain, 5);
        $this->evaluate($domain, 4);
        $taskId = (int) $this->cycles()[0]['task_id'];
        $this->assertSame(['Expires in 5 days.'], $this->comments($taskId));
        $this->assertSame([14, 7], json_decode($this->cycles()[0]['thresholds_sent'], true));

        $domain['registrar_expires_at'] += 365 * self::DAY;
        $domain['registry_expires_at'] += 365 * self::DAY;
        $expiry = $domain['registrar_expires_at'];
        $this->renewals->evaluate($domain, $expiry - 30 * self::DAY);
        $taskId = (int) $this->cycles()[1]['task_id'];
        $this->renewals->evaluate($domain, $expiry - 5 * self::DAY - 1);
        $this->renewals->evaluate($domain, $expiry - 5 * self::DAY);
        $this->assertSame(['Expires in 6 days.'], $this->comments($taskId));
        $this->assertSame([14, 7], json_decode($this->cycles()[1]['thresholds_sent'], true));
    }

    public function testReturningExpiryReusesCycleAndCreatesOneOpenTask(): void
    {
        $domain = $this->watch($this->project);
        $earlier = array_replace($domain, ['registry_expires_at' => $this->expiry - self::DAY]);
        $this->evaluate($domain, 14);
        $original = $this->cycles()[0];
        $this->evaluate($earlier, 14);
        $earlierTaskId = (int) $this->cycles()[1]['task_id'];

        $this->evaluate($domain, 14);
        $this->evaluate($domain, 14);

        $cycles = $this->cycles();
        $this->assertCount(2, $cycles);
        $this->assertSame($original['id'], $cycles[0]['id']);
        $this->assertNull($cycles[0]['closed_at']);
        $replacementId = (int) $cycles[0]['task_id'];
        $this->assertNotEquals($original['task_id'], $replacementId);
        $this->assertTrue($this->container['taskStatusModel']->isOpen($replacementId));
        $this->assertTrue($this->container['taskStatusModel']->isClosed((int) $original['task_id']));
        $this->assertTrue($this->container['taskStatusModel']->isClosed($earlierTaskId));
        $this->assertSame(['Expires in 14 days.'], $this->comments($replacementId));
        $this->assertSame(3, $this->taskCount());

        $this->evaluate($earlier, 13);
        $this->assertSame(3, $this->taskCount());
        $this->assertSame($earlierTaskId, (int) $this->cycles()[1]['task_id']);
        $this->assertTrue($this->container['taskStatusModel']->isClosed($earlierTaskId));
    }

    public function testHumanClosedTaskStaysClosedAndReceivesNoComments(): void
    {
        $domain = $this->watch($this->project);
        $this->evaluate($domain, 30);
        $taskId = (int) $this->cycles()[0]['task_id'];
        $this->assertTrue($this->container['taskStatusModel']->close($taskId));

        $this->evaluate($domain, 14);
        $domain['status'] = 'not_found';
        $this->evaluate($domain, 10);
        $domain['status'] = 'ok';
        $domain['registrar_expires_at'] += 365 * self::DAY;
        $domain['registry_expires_at'] += 365 * self::DAY;
        $this->evaluate($domain, 7);

        $this->assertSame(1, $this->taskCount());
        $this->assertTrue($this->container['taskStatusModel']->isClosed($taskId));
        $this->assertSame([], $this->comments($taskId));
    }

    public function testDeletedTaskIsNeverRecreatedForTheSameCycle(): void
    {
        $domain = $this->watch($this->project);
        $this->evaluate($domain, 30);
        $taskId = (int) $this->cycles()[0]['task_id'];

        $this->assertTrue($this->container['taskModel']->remove($taskId));
        $this->evaluate($domain, 30);
        $this->evaluate($domain, 14);

        $this->assertSame(0, $this->taskCount());
        $this->assertCount(1, $this->cycles());
        $this->assertSame($taskId, (int) $this->cycles()[0]['task_id']);
    }

    /** @dataProvider terminalTaskActions */
    public function testReturningExpiryDoesNotReplaceAHumanClosedOrDeletedTask(string $action): void
    {
        $domain = $this->watch($this->project);
        $this->evaluate($domain, 30);
        $taskId = (int) $this->cycles()[0]['task_id'];
        if ($action === 'close') {
            $this->assertTrue($this->container['taskStatusModel']->close($taskId));
        } else {
            // Keep SQLite from reusing the deleted task's ID for another task.
            $this->container['taskCreationModel']->create([
                'title' => 'Unrelated task',
                'project_id' => $this->project,
            ]);
            $this->assertTrue($this->container['taskModel']->remove($taskId));
        }

        $this->evaluate(array_replace($domain, ['registry_expires_at' => $this->expiry - self::DAY]), 29);
        $count = $this->taskCount();
        $this->evaluate($domain, 28);

        $cycle = $this->cycles()[0];
        $this->assertNotNull($cycle['closed_at']);
        $this->assertSame($taskId, (int) $cycle['task_id']);
        $this->assertSame($count, $this->taskCount());
        $this->assertSame([], $this->comments($taskId));
    }

    public static function terminalTaskActions(): array
    {
        return [['close'], ['delete']];
    }

    public function testNotFoundCommentsOnceOnAnExistingOpenTask(): void
    {
        $domain = $this->watch($this->project);
        $missing = array_replace($domain, ['status' => 'not_found']);
        $this->evaluate($missing, 30);
        $this->assertSame(0, $this->taskCount());

        $this->evaluate($domain, 30);
        $taskId = (int) $this->cycles()[0]['task_id'];
        $this->evaluate($missing, 29);
        $this->evaluate($missing, 28);

        $this->assertSame(['Registry reports example.com as not registered.'], $this->comments($taskId));
        $this->assertTrue($this->container['taskStatusModel']->isOpen($taskId));
    }

    public function testMissingProjectIsReportedAndDefaultProjectAllowsRetry(): void
    {
        $domain = $this->watch();
        $this->evaluate($domain, 30);

        $this->assertSame('no_project', $this->renewals->lastProblem());
        $this->assertSame(0, $this->taskCount());
        $this->assertSame([], $this->cycles());

        $this->container['configModel']->save(['deed_default_project_id' => (string) $this->project]);
        $this->evaluate($domain, 30);

        $this->assertNull($this->renewals->lastProblem());
        $task = $this->container['taskFinderModel']->getById($this->cycles()[0]['task_id']);
        $this->assertSame($this->project, (int) $task['project_id']);
    }

    public function testConfiguredThresholdsAndFallbackAfterProjectDeletion(): void
    {
        $deleted = $this->container['projectModel']->create(['name' => 'Deleted project']);
        $domain = $this->watch($deleted);
        $this->assertTrue($this->container['projectModel']->remove($deleted));
        $this->container['configModel']->save([
            'deed_default_project_id' => (string) $this->project,
            'deed_thresholds' => '60,7',
        ]);

        $this->evaluate($domain, 61);
        $this->assertSame(0, $this->taskCount());
        $this->evaluate($domain, 60);
        $this->assertSame(1, $this->taskCount());
        $taskId = (int) $this->cycles()[0]['task_id'];
        $task = $this->container['taskFinderModel']->getById($taskId);
        $this->assertSame($this->project, (int) $task['project_id']);

        $this->evaluate($domain, 14);
        $this->assertSame([], $this->comments($taskId));
        $this->evaluate($domain, 7);
        $this->assertSame(['Expires in 7 days.'], $this->comments($taskId));
    }

    public function testFailedTaskCreationLeavesClaimAndCanBeRetried(): void
    {
        $domain = $this->watch($this->project);
        $fail = true;
        $this->container['hook']->on('model:task:creation:prepare', static function () use (&$fail): void {
            if ($fail) {
                throw new RuntimeException('Task hook failed before saving');
            }
        });

        try {
            $this->evaluate($domain, 30);
            $this->fail('Expected the task hook to interrupt evaluation');
        } catch (RuntimeException $exception) {
            $this->assertSame('Task hook failed before saving', $exception->getMessage());
        }

        $this->assertSame(0, $this->taskCount());
        $cycles = $this->cycles();
        $this->assertCount(1, $cycles);
        $this->assertSame(0, (int) $cycles[0]['task_id']);

        $fail = false;
        $this->evaluate($domain, 30);
        $this->evaluate($domain, 30);
        $this->assertSame(1, $this->taskCount());
        $this->assertSame($cycles[0]['id'], $this->cycles()[0]['id']);
        $this->assertGreaterThan(0, (int) $this->cycles()[0]['task_id']);
    }

    public function testPersistedTaskSurvivesCreationHookFailureWithoutDuplication(): void
    {
        $domain = $this->watch($this->project);
        $fail = true;
        $this->container['hook']->on('model:task:creation:aftersave', static function () use (&$fail): void {
            if ($fail) {
                throw new RuntimeException('Task hook failed after saving');
            }
        });

        try {
            $this->evaluate($domain, 30);
            $this->fail('Expected the task hook to interrupt evaluation');
        } catch (RuntimeException $exception) {
            $this->assertSame('Task hook failed after saving', $exception->getMessage());
        }

        $this->assertSame(1, $this->taskCount());
        $this->assertCount(1, $this->cycles());
        $taskId = (int) $this->pdo->query('SELECT id FROM tasks')->fetchColumn();

        $fail = false;
        $this->evaluate($domain, 30);
        $this->evaluate($domain, 30);
        $this->assertSame(1, $this->taskCount());
        $this->assertCount(1, $this->cycles());
        $this->assertSame($taskId, (int) $this->cycles()[0]['task_id']);
    }

    public function testALaterRunNeverAdoptsATaskByItsReference(): void
    {
        $domain = $this->watch($this->project);
        $elsewhere = $this->container['projectModel']->create(['name' => 'Somebody else']);
        $older = $this->newTask($this->project);
        $this->evaluate($domain, 30);
        $first = (int) $this->cycles()[0]['task_id'];
        $reference = $this->container['taskFinderModel']->getById($first)['reference'];
        // Anybody in the project can read the reference and write it on any task they may edit.
        $this->copyReference($older, $reference);
        $copies = [$older, $this->newTask($this->project, $reference), $this->newTask($elsewhere, $reference)];
        // As if that run had stopped before it could link its task.
        $this->pdo->exec('UPDATE deed_renewals SET task_id = 0');

        $this->evaluate($domain, 14);

        $second = (int) $this->cycles()[0]['task_id'];
        $this->assertNotContains($second, [$first, ...$copies]);
        $this->assertSame(['Expires in 14 days.'], $this->comments($second));

        $domain['registry_expires_at'] += 365 * self::DAY;
        $domain['registrar_expires_at'] += 365 * self::DAY;
        $this->evaluate($domain, 7);

        $this->assertTrue($this->container['taskStatusModel']->isClosed($second));
        foreach ([$first, ...$copies] as $task) {
            $this->assertSame([], $this->comments($task));
            $this->assertTrue($this->container['taskStatusModel']->isOpen($task));
        }
    }

    public function testAnUnlinkedRenewalLeavesEveryTaskAloneWhenItEnds(): void
    {
        $domain = $this->watch($this->project);
        $this->evaluate($domain, 30);
        $first = (int) $this->cycles()[0]['task_id'];
        $older = $this->newTask($this->project, $this->container['taskFinderModel']->getById($first)['reference']);
        $this->pdo->exec('UPDATE deed_renewals SET task_id = 0');

        $this->evaluate(['status' => 'not_found'] + $domain, 14);
        $this->evaluate(array_replace($domain, ['registrar_expires_at' => $this->expiry - self::DAY]), 30);

        $cycles = $this->cycles();
        $this->assertCount(2, $cycles);
        $this->assertNotNull($cycles[0]['closed_at']);
        $this->assertSame(0, (int) $cycles[0]['task_id']);
        $this->assertTrue($this->container['taskStatusModel']->isOpen((int) $cycles[1]['task_id']));
        foreach ([$first, $older] as $task) {
            $this->assertSame([], $this->comments($task));
            $this->assertTrue($this->container['taskStatusModel']->isOpen($task));
        }
    }

    public static function substitutes(): iterable
    {
        yield 'a task saved just before it, with the reference copied over' => [false];
        yield 'a new task with its reference, which is then taken off the real one' => [true];
    }

    /**
     * Other people's requests run at the same time, and everybody in the project can read and edit a task reference.
     * The hooks only put their writes at the worst moments.
     * @dataProvider substitutes
     */
    public function testAFailureAfterSavingLinksTheTaskThisRunMade(bool $replaced): void
    {
        $domain = $this->watch($this->project);
        $made = $substitute = null;
        $this->container['hook']->on('model:task:creation:prepare', function (array &$values) use (&$substitute): void {
            if ($substitute === null && str_starts_with($values['reference'] ?? '', 'deed:')) {
                $substitute = 0;
                $substitute = $this->newTask($this->project);
            }
        });
        $this->container['hook']->on('model:task:creation:aftersave', function ($id) use (&$made, &$substitute, $replaced): void {
            $reference = $this->container['taskFinderModel']->getById($id)['reference'];
            if ($made !== null || !str_starts_with($reference, 'deed:')) {
                return;
            }
            $made = (int) $id;
            if ($replaced) {
                $substitute = $this->newTask($this->project, $reference);
                $this->copyReference($made, 'edited');
            } else {
                $this->copyReference($substitute, $reference);
            }
            throw new RuntimeException('Task hook failed after saving');
        });

        $this->assertInterrupted('Task hook failed after saving', $domain, 14);
        $this->assertNotNull($made);
        $this->assertNotNull($substitute);
        $this->assertSame($made, (int) $this->cycles()[0]['task_id']);

        $this->evaluate($domain, 14);
        $domain['registry_expires_at'] += 365 * self::DAY;
        $domain['registrar_expires_at'] += 365 * self::DAY;
        $this->evaluate($domain, 7);
        $this->assertTrue($this->container['taskStatusModel']->isClosed($made));
        $this->assertTrue($this->container['taskStatusModel']->isOpen($substitute));
        $this->assertSame([], $this->comments($substitute));
    }

    public function testAFailingEventListenerDoesNotCauseASecondTask(): void
    {
        $domain = $this->watch($this->project);
        $this->container['dispatcher']->addListener(TaskModel::EVENT_CREATE_UPDATE, static function (): void {
            throw new RuntimeException('Listener failed');
        });

        $this->assertInterrupted('Listener failed', $domain, 30);
        $taskId = (int) $this->cycles()[0]['task_id'];
        $this->assertGreaterThan(0, $taskId);

        $this->evaluate($domain, 14);
        $this->assertSame(1, $this->taskCount());
        $this->assertSame(['Expires in 14 days.'], $this->comments($taskId));
    }

    /** An automatic action can duplicate the new task at once. The copy has the same reference. */
    public function testACopyMadeByAnAutomaticActionIsNotTheRenewal(): void
    {
        $domain = $this->watch($this->project);
        $copy = null;
        $this->container['dispatcher']->addListener(TaskModel::EVENT_CREATE, function ($event) use (&$copy): void {
            if ($copy === null) {
                $copy = 0;
                $copy = (int) $this->container['taskDuplicationModel']->duplicate($event['task']['id']);
                throw new RuntimeException('Action failed');
            }
        });

        $this->assertInterrupted('Action failed', $domain, 30);
        $made = (int) $this->cycles()[0]['task_id'];

        $this->assertGreaterThan(0, $copy);
        $this->assertSame(
            $this->container['taskFinderModel']->getById($made)['reference'],
            $this->container['taskFinderModel']->getById($copy)['reference']
        );
        $this->assertLessThan($copy, $made);
    }

    /** With a job queue, another process announces the task, so nothing vouches for its number here. */
    public function testWithoutAnAnnouncementOnlyAFinishedCreationIsLinked(): void
    {
        $this->container['queueManager']->setQueue($this->createMock(Queue::class));
        $domain = $this->watch($this->project);
        $fail = true;
        $this->container['hook']->on('model:task:creation:aftersave', static function () use (&$fail): void {
            if ($fail) {
                throw new RuntimeException('Task hook failed after saving');
            }
        });
        $this->assertInterrupted('Task hook failed after saving', $domain, 30);
        $this->assertSame(0, (int) $this->cycles()[0]['task_id']);

        $fail = false;
        $this->evaluate($domain, 30);
        $this->assertSame(2, $this->taskCount());
        $this->assertSame((int) $this->pdo->query('SELECT MAX(id) FROM tasks')->fetchColumn(), (int) $this->cycles()[0]['task_id']);
    }

    public function testNoListenerStaysBehind(): void
    {
        $count = fn (): int => count($this->container['dispatcher']->getListeners(TaskModel::EVENT_CREATE_UPDATE));
        $before = $count();
        $domain = $this->watch($this->project);
        $this->interruptBeforeTheTaskIsSaved($domain);
        $this->assertSame($before, $count());

        $this->evaluate($domain, 30);
        $this->assertSame($before, $count());
    }

    private function interruptBeforeTheTaskIsSaved(array $domain): void
    {
        $fail = true;
        $this->container['hook']->on('model:task:creation:prepare', static function () use (&$fail): void {
            if ($fail) {
                throw new RuntimeException('interrupted');
            }
        });
        $this->assertInterrupted('interrupted', $domain, 30);
        $fail = false;
    }

    private function assertInterrupted(string $message, array $domain, int $days): void
    {
        try {
            $this->evaluate($domain, $days);
        } catch (RuntimeException $exception) {
            $this->assertSame($message, $exception->getMessage());
            return;
        }
        $this->fail('Expected the evaluation to be interrupted');
    }

    public function testEachRenewalTaskHasAReferenceNobodyCanGuess(): void
    {
        $this->evaluate($this->watch($this->project), 30);

        $cycle = $this->cycles()[0];
        $reference = $this->container['taskFinderModel']->getById((int) $cycle['task_id'])['reference'];
        $this->assertMatchesRegularExpression('/^deed:renewal:'.$cycle['id'].':[0-9a-f]{32}$/', $reference);
    }

    public function testAChangedReferenceDoesNotStopAReturningExpiry(): void
    {
        $domain = $this->watch($this->project);
        $this->evaluate($domain, 14);
        $first = (int) $this->cycles()[0]['task_id'];
        $this->copyReference($first, 'INV-7');
        $this->evaluate(array_replace($domain, ['registry_expires_at' => $this->expiry - self::DAY]), 14);

        $this->evaluate($domain, 14);

        $cycle = $this->cycles()[0];
        $this->assertNull($cycle['closed_at']);
        $this->assertNotSame($first, (int) $cycle['task_id']);
        $this->assertSame('INV-7', $this->container['taskFinderModel']->getById($first)['reference']);
    }

    private function newTask(int $project, string $reference = ''): int
    {
        return $this->container['taskCreationModel']->create(['title' => 'T', 'project_id' => $project, 'reference' => $reference]);
    }

    private function copyReference(int $task, string $reference): void
    {
        $this->container['taskModificationModel']->update(['id' => $task, 'reference' => $reference]);
    }

    private function watch(int $project = 0): array
    {
        $domains = $this->container['deedDomainModel'];
        $id = $domains->create('example.com', 1, $project, $this->assignee);

        return array_replace($domains->get($id), [
            'status' => 'ok',
            'registry_expires_at' => $this->expiry + self::DAY,
            'registrar_expires_at' => $this->expiry,
        ]);
    }

    private function evaluate(array $domain, int $days): void
    {
        $this->renewals->evaluate($domain, $this->expiry - $days * self::DAY);
    }

    private function taskCount(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM tasks')->fetchColumn();
    }

    private function cycles(): array
    {
        return $this->pdo->query('SELECT * FROM deed_renewals ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    }

    private function comments(int $taskId): array
    {
        return array_column($this->container['commentModel']->getAll($taskId), 'comment');
    }
}
