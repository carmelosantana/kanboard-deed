<?php

namespace Kanboard\Plugin\Deed\Trigger;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Kanboard\Core\Base;
use Kanboard\Model\ConfigModel;
use Kanboard\Plugin\Deed\Model\SweepRunning;
use PDO;
use Pimple\Container;
use Throwable;

/** Refreshes due domains from page visits, on installs without Foreman. */
final class WebCron extends Base
{
    public const DEFAULT_BUDGET_SECONDS = 10;

    private const LAST_SWEEP = 'deed_last_sweep';
    private const SLOT_SECONDS = 300;

    private readonly Closure $defer;
    private readonly Closure $finishResponse;

    public function __construct(Container $container, ?Closure $defer = null, ?Closure $finishResponse = null)
    {
        parent::__construct($container);
        $this->defer = $defer ?? register_shutdown_function(...);
        $this->finishResponse = $finishResponse
            ?? (function_exists('fastcgi_finish_request') ? fastcgi_finish_request(...) : self::flushResponse(...));
    }

    /** Called while a page is being built: decides whether there is work, and leaves it until the page has been sent. */
    public function arm(?DateTimeImmutable $now = null): bool
    {
        if (isset($this->container['foreman']) || $this->openSlot($now ?? new DateTimeImmutable()) === null) {
            return false;
        }

        ($this->defer)($this->runAfterResponse(...));

        return true;
    }

    public function maybeRun(?DateTimeImmutable $now = null): bool
    {
        $now ??= new DateTimeImmutable();
        $lastSweep = $this->openSlot($now);
        if ($lastSweep === null || !$this->claimSlot($lastSweep, $now->getTimestamp())) {
            return false;
        }

        try {
            (new SystemContext($this->container))->run(fn () => $this->deedRefreshService->sweep(null, $this->budget()));
        } catch (SweepRunning) {
            return false;
        }

        return true;
    }

    public function refreshHour(): int
    {
        return (int) $this->configModel->get('deed_refresh_hour', 6);
    }

    public function isPastRefreshHour(DateTimeImmutable $now): bool
    {
        return (int) $this->local($now)->format('G') >= $this->refreshHour();
    }

    public function budget(): int
    {
        $budget = (int) $this->configModel->get('deed_web_budget_seconds', self::DEFAULT_BUDGET_SECONDS);

        return $budget > 0 ? $budget : self::DEFAULT_BUDGET_SECONDS;
    }

    private function runAfterResponse(): void
    {
        try {
            // Let go of the session first, or the visitor's next page could wait for this one.
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            ignore_user_abort(true);
            // The answer is not checked: PHP-FPM says false when another plugin has already sent the response.
            ($this->finishResponse)();
            $this->maybeRun();
        } catch (Throwable $exception) {
            $this->logger->error('Deed web-cron failed: '.$exception->getMessage());
        }
    }

    /** Without PHP-FPM the connection stays open, but the browser has the whole page. */
    private static function flushResponse(): void
    {
        while (ob_get_level() > 0 && ob_end_flush()) {
            // Every open buffer goes out.
        }
        flush();
    }

    /** The stamp of the previous sweep when another one may start now, or null. */
    private function openSlot(DateTimeImmutable $now): ?string
    {
        if (!$this->isPastRefreshHour($now)) {
            return null;
        }

        $timestamp = $now->getTimestamp();
        $lastSweep = $this->configModel->getOption(self::LAST_SWEEP);
        // Honor a legacy date stamp through the day it claimed.
        if ($lastSweep === $this->local($now)->format('Y-m-d') || (int) $lastSweep > $timestamp - self::SLOT_SECONDS) {
            return null;
        }

        $dueId = $this->db->table('deed_domains')->lte('next_check_at', $timestamp)->findOneColumn('id');

        return $dueId === false ? null : $lastSweep;
    }

    private function local(DateTimeImmutable $now): DateTimeImmutable
    {
        return $now->setTimezone(new DateTimeZone($this->configModel->get('application_timezone', 'UTC')));
    }

    private function claimSlot(string $lastSweep, int $timestamp): bool
    {
        $pdo = $this->db->getConnection();
        $table = ConfigModel::TABLE;
        $parameters = [self::LAST_SWEEP, (string) $timestamp, $timestamp, $lastSweep];
        // Only replace the value used to check eligibility. A concurrent claim changes that value.
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $sql = "INSERT INTO {$table} (`option`, `value`, changed_on) VALUES (?, ?, ?)
                    ON DUPLICATE KEY UPDATE
                        changed_on = IF(COALESCE(`value`, '') = ?, VALUES(changed_on), changed_on),
                        `value` = IF(COALESCE(`value`, '') = ?, VALUES(`value`), `value`)";
            $parameters[] = $lastSweep;
        } else {
            $sql = "INSERT INTO {$table} (\"option\", \"value\", changed_on) VALUES (?, ?, ?)
                    ON CONFLICT (\"option\") DO UPDATE SET
                        \"value\" = excluded.\"value\", changed_on = excluded.changed_on
                    WHERE COALESCE({$table}.\"value\", '') = ?";
        }

        $statement = $pdo->prepare($sql);
        $statement->execute($parameters);

        return $statement->rowCount() > 0;
    }
}
