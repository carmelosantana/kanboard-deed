<?php

namespace Kanboard\Plugin\Deed\Model;

use Closure;
use PDO;
use RuntimeException;

/**
 * Locks that core's own commits do not release. Each ends with its closure, and at the latest with the database
 * connection (MySQL, Postgres) or the process (SQLite), so a run that dies never leaves one behind.
 */
final class Locks
{
    /** Domain ids start at 1. */
    private const SWEEP = 0;
    private const RENEWAL_WAIT_SECONDS = 10;
    private const POSTGRES_NAMESPACE = 0x44454544; // DEED
    private const MYSQL_KEY = "CONCAT('deed:', LEFT(SHA2(DATABASE(), 256), 40), ':', ?)";

    private readonly string $driver;

    public function __construct(private readonly PDO $pdo)
    {
        $this->driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    /** Waits for whoever is evaluating this domain's renewals. */
    public function renewals(int $domainId): Closure
    {
        return $this->acquire($domainId, self::RENEWAL_WAIT_SECONDS)
            ?? throw new RuntimeException('Could not lock Deed renewals');
    }

    /** Null, at once, while another process is refreshing the due domains. */
    public function sweep(): ?Closure
    {
        return $this->acquire(self::SWEEP, 0);
    }

    private function acquire(int $id, int $waitSeconds): ?Closure
    {
        return match ($this->driver) {
            'sqlite' => $this->lockFile($id === self::SWEEP ? 'sweep' : 'renewals', $waitSeconds > 0),
            'mysql' => $this->lockMysql($id, $waitSeconds),
            default => $this->lockPostgres($id, $waitSeconds),
        };
    }

    private function lockFile(string $name, bool $wait): ?Closure
    {
        $path = $this->pdo->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'];
        if ($path === '') {
            // Kanboard's in-memory SQLite database is private to this connection.
            return static function (): void {};
        }
        $path .= '.deed-'.$name.'.lock';
        // Somebody else may own the file, such as root after `./cli`. Reading is enough to lock it.
        $lock = @fopen($path, 'c') ?: @fopen($path, 'r');
        if ($lock === false) {
            throw new RuntimeException('Could not open the Deed lock file');
        }
        if (!flock($lock, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
            fclose($lock);
            return null;
        }

        return static function () use ($lock): void {
            fclose($lock);
        };
    }

    private function lockMysql(int $id, int $waitSeconds): ?Closure
    {
        $statement = $this->pdo->prepare('SELECT GET_LOCK('.self::MYSQL_KEY.', '.$waitSeconds.')');
        $statement->execute([$id]);
        if ((int) $statement->fetchColumn() !== 1) {
            return null;
        }

        return function () use ($id): void {
            $this->pdo->prepare('SELECT RELEASE_LOCK('.self::MYSQL_KEY.')')->execute([$id]);
        };
    }

    private function lockPostgres(int $id, int $waitSeconds): ?Closure
    {
        $key = self::POSTGRES_NAMESPACE.', ?';
        $statement = $this->pdo->prepare("SELECT CASE WHEN pg_try_advisory_lock($key) THEN 1 ELSE 0 END");
        $deadline = hrtime(true) + $waitSeconds * 1_000_000_000;
        while (true) {
            $statement->execute([$id]);
            if ((int) $statement->fetchColumn() === 1) {
                return function () use ($key, $id): void {
                    $this->pdo->prepare("SELECT pg_advisory_unlock($key)")->execute([$id]);
                };
            }
            $remaining = $deadline - hrtime(true);
            if ($remaining <= 0) {
                return null;
            }
            usleep((int) min(50_000, intdiv($remaining, 1000)));
        }
    }
}
