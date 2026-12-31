<?php

namespace Kanboard\Plugin\Deed\Model;

use Closure;
use Kanboard\Event\TaskEvent;
use Kanboard\Model\CommentModel;
use Kanboard\Model\ConfigModel;
use Kanboard\Model\ProjectModel;
use Kanboard\Model\ProjectPermissionModel;
use Kanboard\Model\TaskCreationModel;
use Kanboard\Model\TaskModel;
use Kanboard\Model\TaskStatusModel;
use Kanboard\Plugin\Deed\Client\RdapClient;
use PDO;
use PDOException;
use RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final class RenewalService
{
    private const DAY = 86400;
    private const DEFAULT_THRESHOLDS = [30, 14, 7];
    private const EXPIRY_CHANGED = 'expiry_changed';
    private const EXPIRY_CHANGED_COMMENT = 'Expiry changed — registry now shows ';

    private readonly string $driver;
    private readonly Locks $locks;
    private ?string $lastProblem = null;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ConfigModel $config,
        private readonly ProjectModel $projects,
        private readonly TaskCreationModel $taskCreation,
        private readonly TaskStatusModel $taskStatus,
        private readonly CommentModel $comments,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly ?ProjectPermissionModel $permissions = null
    ) {
        $this->driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $this->locks = new Locks($pdo);
    }

    public function lastProblem(): ?string
    {
        return $this->lastProblem;
    }

    public function openRenewalFor(int $domainId, ?Closure $canAccessProject = null): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT tasks.id, tasks.title, tasks.project_id FROM deed_renewals
             JOIN tasks ON tasks.id = deed_renewals.task_id
             WHERE deed_renewals.domain_id = ? AND deed_renewals.closed_at IS NULL AND tasks.is_active = ?
             ORDER BY deed_renewals.cycle_expires_at DESC'
        );
        $statement->execute([$domainId, TaskModel::STATUS_OPEN]);
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $task) {
            if ($canAccessProject === null || $canAccessProject((int) $task['project_id'])) {
                return $task;
            }
        }

        return null;
    }

    /** Projects holding an open renewal task for the domain: an evaluation comments on and closes those tasks. */
    public function projectIdsWithOpenTasks(int $domainId): array
    {
        $statement = $this->pdo->prepare(
            'SELECT DISTINCT tasks.project_id FROM deed_renewals
             JOIN tasks ON tasks.id = deed_renewals.task_id
             WHERE deed_renewals.domain_id = ? AND deed_renewals.closed_at IS NULL AND tasks.is_active = ?'
        );
        $statement->execute([$domainId, TaskModel::STATUS_OPEN]);

        return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Where a domain linked to $projectId gets its renewal tasks: there, else in the default project. 0 for nowhere. */
    public function projectIdFor(int $projectId): int
    {
        foreach ([$projectId, (int) $this->config->getOption('deed_default_project_id', 0)] as $id) {
            if ($this->projects->exists($id)) {
                return $id;
            }
        }

        return 0;
    }

    public function evaluate(array $domain, int $now): void
    {
        $this->lastProblem = null;
        $expiry = RdapClient::effectiveExpiry($domain['registry_expires_at'], $domain['registrar_expires_at']);
        if ($expiry === null && $domain['status'] !== 'not_found') {
            return;
        }

        // Concurrent evaluations must not both retry a claim.
        $release = $this->locks->renewals((int) $domain['id']);
        try {
            if ($this->isCurrentDomain($domain)) {
                $this->evaluateCycles($domain, $now, $expiry);
            }
        } finally {
            $release();
        }
    }

    private function isCurrentDomain(array $domain): bool
    {
        $statement = $this->pdo->prepare('SELECT last_checked_at FROM deed_domains WHERE id = ?');
        $statement->execute([$domain['id']]);
        $current = $statement->fetch(PDO::FETCH_ASSOC);

        return $current !== false
            && (string) $current['last_checked_at'] === (string) ($domain['last_checked_at'] ?? null);
    }

    private function evaluateCycles(array $domain, int $now, ?int $expiry): void
    {
        $statement = $this->pdo->prepare(
            'SELECT * FROM deed_renewals WHERE domain_id = ? AND (closed_at IS NULL OR cycle_expires_at = ?) ORDER BY id'
        );
        $statement->execute([$domain['id'], $expiry]);
        $current = null;
        $notFound = $domain['status'] === 'not_found';
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $cycle) {
            if ($cycle['closed_at'] === null) {
                $this->reconcileOwner((int) $cycle['task_id']);
            }
            if ($notFound) {
                $this->sendNotices($cycle, ['not_found' => "Registry reports {$domain['name']} as not registered."]);
            } elseif ((int) $cycle['cycle_expires_at'] === $expiry) {
                $current = $cycle;
            } else {
                $this->closeCycle($cycle, $expiry, $now);
            }
        }

        if ($notFound) {
            return;
        }

        if ($current !== null && $current['closed_at'] !== null) {
            $current = $this->reopenSupersededCycle($current);
        }

        $thresholds = $this->thresholds();
        $first = array_shift($thresholds);
        $secondsLeft = $expiry - $now;
        if (($current === null || ($current['closed_at'] === null && (int) $current['task_id'] === 0))
            && $secondsLeft <= $first * self::DAY) {
            $current = $this->createCycle($domain, $expiry, $current);
        }

        if ($current !== null) {
            $days = max(0, (int) ceil($secondsLeft / self::DAY));
            $notices = [];
            foreach ($thresholds as $threshold) {
                if ($secondsLeft <= $threshold * self::DAY) {
                    $notices[$threshold] = "Expires in {$days} days.";
                }
            }
            $this->sendNotices($current, $notices);
        }
    }

    private function thresholds(): array
    {
        $thresholds = [];
        foreach (explode(',', $this->config->getOption('deed_thresholds')) as $part) {
            $value = filter_var(trim($part), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($value !== false) {
                $thresholds[$value] = $value;
            }
        }
        rsort($thresholds, SORT_NUMERIC);

        return $thresholds ?: self::DEFAULT_THRESHOLDS;
    }

    /** The assignee, unless they cannot hold a task in the project (a non-member would see it on their dashboard). */
    private function ownerFor(int $projectId, int $assigneeId): int
    {
        if ($assigneeId === 0 || $this->permissions === null) {
            return $assigneeId;
        }
        return $this->permissions->isAssignable($projectId, $assigneeId) ? $assigneeId : 0;
    }

    /**
     * Unassign an open renewal task whose owner can no longer hold a task in its project,
     * e.g. one created before the membership check or an owner later removed from the project.
     * No migration is needed: the sweep re-evaluates every open renewal task at least daily.
     */
    private function reconcileOwner(int $taskId): void
    {
        if ($taskId === 0 || $this->permissions === null) {
            return;
        }
        $statement = $this->pdo->prepare('SELECT project_id, owner_id FROM tasks WHERE id = ? AND is_active = ?');
        $statement->execute([$taskId, TaskModel::STATUS_OPEN]);
        $task = $statement->fetch(PDO::FETCH_ASSOC);
        if ($task === false || (int) $task['owner_id'] === 0
            || $this->ownerFor((int) $task['project_id'], (int) $task['owner_id']) !== 0) {
            return;
        }
        $this->pdo->prepare('UPDATE tasks SET owner_id = 0, date_modification = ? WHERE id = ? AND owner_id = ?')
            ->execute([time(), $taskId, $task['owner_id']]);
    }

    private function createCycle(array $domain, int $expiry, ?array $cycle): ?array
    {
        $projectId = $this->projectIdFor((int) $domain['project_id']);
        if ($projectId === 0) {
            $this->lastProblem = 'no_project';
            return null;
        }

        if ($cycle === null) {
            $cycle = $this->claimCycle((int) $domain['id'], $expiry);
            if ($cycle === null) {
                return null;
            }
        }

        $taskId = $this->createTask((int) $cycle['id'], [
            'title' => "Renew {$domain['name']} (expires ".gmdate('Y-m-d', $expiry).')',
            'project_id' => $projectId,
            'date_due' => $expiry,
            'owner_id' => $this->ownerFor($projectId, (int) $domain['assignee_id']),
        ]);
        $cycle['task_id'] = $taskId;
        return $cycle;
    }

    private function claimCycle(int $domainId, int $expiry): ?array
    {
        $sql = 'INSERT INTO deed_renewals (domain_id, cycle_expires_at, task_id) VALUES (?, ?, 0)';
        if ($this->driver !== 'mysql') {
            $sql .= ' ON CONFLICT (domain_id, cycle_expires_at) DO NOTHING';
        }
        $statement = $this->pdo->prepare($sql);
        try {
            $statement->execute([$domainId, $expiry]);
        } catch (PDOException $exception) {
            if ($this->driver === 'mysql' && (int) ($exception->errorInfo[1] ?? 0) === 1062) {
                return null;
            }
            throw $exception;
        }
        if ($statement->rowCount() === 0) {
            return null;
        }

        $statement = $this->pdo->prepare(
            'SELECT * FROM deed_renewals WHERE domain_id = ? AND cycle_expires_at = ?'
        );
        $statement->execute([$domainId, $expiry]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Creates the cycle's task and links it. Hooks and listeners can fail after core has saved the task, and it must not
     * be created again tomorrow, so the link is made as soon as core announces it here, before anybody else hears of it.
     * Nothing ever looks a task up by its reference: everybody in the project can edit that.
     */
    private function createTask(int $cycleId, array $values): int
    {
        $values['reference'] = 'deed:renewal:'.$cycleId.':'.bin2hex(random_bytes(16));
        $announced = false;
        $link = function (TaskEvent $event) use (&$announced, $cycleId, $values): void {
            // Only the first: an automatic action can copy the task, with its reference.
            if (!$announced && $event['task']['reference'] === $values['reference']) {
                $announced = true;
                $this->linkTask($cycleId, (int) $event['task']['id']);
            }
        };
        $this->dispatcher->addListener(TaskModel::EVENT_CREATE_UPDATE, $link, PHP_INT_MAX);
        try {
            $taskId = $this->taskCreation->create($values);
        } finally {
            $this->dispatcher->removeListener(TaskModel::EVENT_CREATE_UPDATE, $link);
        }
        if ($taskId <= 0) {
            throw new RuntimeException('Could not create Deed renewal task');
        }
        $this->linkTask($cycleId, $taskId);

        return $taskId;
    }

    private function linkTask(int $cycleId, int $taskId): void
    {
        $this->pdo->prepare('UPDATE deed_renewals SET task_id = ? WHERE id = ?')->execute([$taskId, $cycleId]);
    }

    private function closeCycle(array $cycle, int $expiry, int $now): void
    {
        $taskId = (int) $cycle['task_id'];
        if ($this->isOpenTask($taskId)) {
            $superseded = $expiry < (int) $cycle['cycle_expires_at'];
            $prefix = $superseded ? self::EXPIRY_CHANGED_COMMENT : 'Renewed — registry now shows ';
            $this->comment($taskId, $prefix.gmdate('Y-m-d', $expiry).'.');
            if (!$this->taskStatus->close($taskId)) {
                throw new RuntimeException('Could not close Deed renewal task');
            }
            if ($superseded) {
                $sent = json_decode($cycle['thresholds_sent'], true, flags: JSON_THROW_ON_ERROR);
                $sent[] = self::EXPIRY_CHANGED;
                $cycle['thresholds_sent'] = json_encode($sent, JSON_THROW_ON_ERROR);
            }
        }

        $this->pdo->prepare('UPDATE deed_renewals SET closed_at = ?, thresholds_sent = ? WHERE id = ?')
            ->execute([$now, $cycle['thresholds_sent'], $cycle['id']]);
    }

    private function reopenSupersededCycle(array $cycle): array
    {
        $taskId = (int) $cycle['task_id'];
        if (!$this->taskStatus->isClosed($taskId)) {
            return $cycle;
        }

        $sent = json_decode($cycle['thresholds_sent'], true, flags: JSON_THROW_ON_ERROR);
        if (!in_array(self::EXPIRY_CHANGED, $sent, true)) {
            // Earlier versions recorded the closure reason only in the task comment.
            $statement = $this->pdo->prepare(
                'SELECT 1 FROM comments WHERE task_id = ? AND user_id = 0 AND comment LIKE ? LIMIT 1'
            );
            $statement->execute([$taskId, self::EXPIRY_CHANGED_COMMENT.'%']);
            if (!$statement->fetchColumn()) {
                return $cycle;
            }
        }

        // One statement, so a task somebody reopens or removes right now keeps its cycle closed.
        $statement = $this->pdo->prepare(
            'UPDATE deed_renewals SET closed_at = NULL, task_id = 0, thresholds_sent = ?
             WHERE id = ? AND EXISTS (SELECT 1 FROM tasks WHERE id = ? AND is_active = ?)'
        );
        $statement->execute(['[]', $cycle['id'], $taskId, TaskModel::STATUS_CLOSED]);
        if ($statement->rowCount() === 0) {
            return $cycle;
        }

        return array_replace($cycle, ['closed_at' => null, 'task_id' => 0, 'thresholds_sent' => '[]']);
    }

    private function sendNotices(array $cycle, array $notices): void
    {
        if ($cycle['closed_at'] !== null || $notices === []) {
            return;
        }

        $sent = json_decode($cycle['thresholds_sent'], true, flags: JSON_THROW_ON_ERROR);
        $pending = array_diff_key($notices, array_fill_keys($sent, true));
        $taskId = (int) $cycle['task_id'];
        if ($pending === [] || !$this->isOpenTask($taskId)) {
            return;
        }

        $this->comment($taskId, reset($pending));
        $sent = array_merge($sent, array_keys($pending));

        $statement = $this->pdo->prepare(
            'UPDATE deed_renewals SET thresholds_sent = ? WHERE domain_id = ? AND cycle_expires_at = ?'
        );
        $statement->execute([json_encode($sent, JSON_THROW_ON_ERROR), $cycle['domain_id'], $cycle['cycle_expires_at']]);
    }

    private function isOpenTask(int $taskId): bool
    {
        $statement = $this->pdo->prepare('SELECT is_active FROM tasks WHERE id = ?');
        $statement->execute([$taskId]);

        return (int) $statement->fetchColumn() === TaskModel::STATUS_OPEN;
    }

    private function comment(int $taskId, string $message): void
    {
        if (!$this->comments->create(['task_id' => $taskId, 'user_id' => 0, 'comment' => $message])) {
            throw new RuntimeException('Could not comment on Deed renewal task');
        }
    }
}
