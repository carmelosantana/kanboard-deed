<?php

namespace Kanboard\Plugin\Deed\Trigger;

use Closure;
use DateTimeImmutable;
use Kanboard\Plugin\Deed\Model\SweepRunning;
use PDO;
use Pimple\Container;

/** Refreshes due domains from Foreman, a slice at a time, so no page visit has to. */
final class ForemanJob
{
    public const ID = 'deed.refresh';

    /**
     * Each domain is due a day after its own last check, and an hour after a failed one. A job that ran once a day
     * at the refresh hour would find yesterday's domains due a few seconds too late and leave them until tomorrow.
     */
    private const INTERVAL = 900;

    private readonly Closure $clock;

    public function __construct(private readonly Container $container, ?Closure $clock = null)
    {
        $this->clock = $clock ?? time(...);
    }

    public function descriptor(): array
    {
        return [
            'id' => self::ID,
            'plugin' => 'Deed',
            'title' => t('Refresh due domains'),
            'interval' => self::INTERVAL,
            'budget' => WebCron::DEFAULT_BUDGET_SECONDS,
            'link' => ['controller' => 'DomainController', 'action' => 'index', 'params' => [], 'plugin' => 'Deed'],
            'run' => $this->run(...),
        ];
    }

    /** @return array{status: 'done'|'more'|'failed', summary: string} */
    public function run(int $deadline, string $trigger): array
    {
        $webCron = new WebCron($this->container);
        $now = ($this->clock)();
        // "Run now" is a person asking, so it does not wait for the hour.
        if ($trigger !== 'manual' && !$webCron->isPastRefreshHour(new DateTimeImmutable('@'.$now))) {
            return ['status' => 'done', 'summary' => sprintf('Waits until %d:00', $webCron->refreshHour())];
        }

        $due = $this->countDue($now);
        if ($due === 0) {
            return ['status' => 'done', 'summary' => 'Nothing was due'];
        }

        // Foreman runs its jobs one after the other, so this one never takes the whole tick.
        $budget = max(1, min($webCron->budget(), $deadline - $now));
        try {
            $counts = (new SystemContext($this->container))
                ->run(fn (): array => $this->container['deedRefreshService']->sweep(null, $budget));
        } catch (SweepRunning $exception) {
            return ['status' => 'done', 'summary' => $exception->getMessage()];
        }
        // Counted against the same moment: a domain that was checked is no longer due then.
        $left = $this->countDue($now);
        if ($left >= $due) {
            return ['status' => 'failed', 'summary' => sprintf('The list of registries could not be loaded, %d left', $left)];
        }

        $summary = sprintf('Refreshed %d, failed %d, skipped %d', $counts['refreshed'], $counts['failed'], $counts['skipped']);

        return $left === 0
            ? ['status' => 'done', 'summary' => $summary]
            : ['status' => 'more', 'summary' => sprintf('%s, %d left', $summary, $left)];
    }

    private function countDue(int $now): int
    {
        $statement = $this->container['db']->getConnection()
            ->prepare('SELECT COUNT(*) FROM deed_domains WHERE next_check_at <= ?');
        $statement->bindValue(1, $now, PDO::PARAM_INT);
        $statement->execute();

        return (int) $statement->fetchColumn();
    }
}
