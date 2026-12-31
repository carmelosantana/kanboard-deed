<?php

declare(strict_types=1);

namespace Kanboard\Plugin\Deed\Model;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Base;

/**
 * The MCP domain tools. McpServer has already authenticated a named token. The rules are the web pages' own:
 * app managers run the watchlist, and anyone who can open a project's Domains page can list that project.
 */
final class McpDomains extends Base
{
    /** Seconds for all registry requests of one call. What follows can still wait 10 s for the renewal lock. */
    private const REGISTRY_SECONDS = 40;
    private const DEFAULT_LIMIT = 25;
    private const MAX_LIMIT = 100;
    private const MAX_CHANGES = 10;
    private const MAX_TEXT = 255;
    private const MAX_ITEMS = 50;

    public function isToolEnabled(string $tool): bool
    {
        return match ($tool) {
            'deed_domains' => $this->userSession->isLogged(),
            'deed_watch' => $this->isManager(),
            'deed_lookup' => $this->helper->user->hasAccess('LookupController', 'index'),
            default => false,
        };
    }

    public function listDomains(array $args): array
    {
        $projectId = $args['project_id'] ?? null;
        $isManager = $this->isManager();
        if (!$isManager) {
            $this->assertAllowed($this->userSession->isLogged());
            if ($projectId === null) {
                throw new InvalidArgumentException('project_id is required. Only app managers can list every domain.');
            }
            $this->assertAllowed($this->helper->user->hasProjectAccess('ProjectDomainsController', 'index', $projectId));
        }

        $limit = $args['limit'] ?? self::DEFAULT_LIMIT;
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('limit must be from 1 to '.self::MAX_LIMIT.'.');
        }
        $offset = $args['offset'] ?? 0;
        if ($offset < 0) {
            throw new InvalidArgumentException('offset must be 0 or more.');
        }
        $days = $args['expiring_within_days'] ?? null;
        if ($days !== null && $days < 0) {
            throw new InvalidArgumentException('expiring_within_days must be 0 or more.');
        }

        $rows = $this->deedDomainRecords->watchlistRows($projectId);
        $known = array_filter($rows, static fn (array $row): bool => $row['days_left'] !== null);
        $matches = $days === null ? $rows : array_filter($known, static fn (array $row): bool => $row['days_left'] <= $days);
        // Others see what the project page shows.
        $fields = $isManager ? null : array_flip(['name', 'registrar', 'expires_at', 'status']);

        return [
            'domains' => array_map(
                static fn (array $row): array => self::plain($fields === null ? $row : array_intersect_key($row, $fields)),
                array_slice($matches, $offset, $limit)
            ),
            'total' => count($matches),
            'unknown_expiry' => count($rows) - count($known),
            'next_offset' => count($matches) > $offset + $limit ? $offset + $limit : null,
        ];
    }

    public function getDomain(array $args): array
    {
        $this->assertAllowed($this->isManager());

        return $this->record($this->watched($args['name']));
    }

    public function addDomains(array $args): array
    {
        $this->assertAllowed($this->isManager());
        $domains = implode("\n", $args['domains']);
        if (preg_match('/\A[,\s]*\z/u', $domains) === 1) {
            throw new InvalidArgumentException('Give at least one domain name.');
        }
        $projectId = $args['project_id'] ?? 0;
        $assigneeId = $args['assignee_id'] ?? 0;
        $this->assertAssignable(0, $projectId, $assigneeId);

        try {
            $result = $this->deedDomainModel->bulkAdd($domains, (int) $this->userSession->getId(), $projectId, $assigneeId);
        } catch (BulkLimitException $exception) {
            throw new InvalidArgumentException($exception->reason(), previous: $exception);
        }
        $result['invalid'] = array_map(static fn (string $name): array => [
            'name' => self::text($name),
            'reason' => preg_match('/[^\x00-\x7f]/', $name) === 1 ? 'use_punycode' : 'invalid_domain',
        ], $result['invalid']);

        return $result;
    }

    public function refreshDomain(array $args): array
    {
        $this->assertAllowed($this->isManager());
        $domain = $this->watched($args['name']);
        if (!$this->deedDomainAssignment->canRefresh($domain, (int) $this->userSession->getId(), $this->userSession->isAdmin())) {
            throw new InvalidArgumentException('You cannot refresh a domain whose renewal tasks are in a project you cannot write to.');
        }

        $updated = $this->deedHttp->within(
            self::REGISTRY_SECONDS,
            fn (): ?array => $this->deedRefreshService->refresh((int) $domain['id'])
        );
        if ($updated === null) {
            throw new InvalidArgumentException('Another refresh of this domain finished first. Get the domain to see its current data.');
        }

        return $this->record($updated);
    }

    public function assignDomain(array $args): array
    {
        $this->assertAllowed($this->isManager());
        if (!isset($args['project_id']) && !isset($args['assignee_id'])) {
            throw new InvalidArgumentException('Give project_id, assignee_id or both.');
        }
        $domain = $this->watched($args['name']);
        $currentProjectId = (int) $domain['project_id'];
        $projectId = $args['project_id'] ?? $currentProjectId;
        $assigneeId = $args['assignee_id'] ?? (int) $domain['assignee_id'];
        $this->assertAssignable($currentProjectId, $projectId, $assigneeId);
        $this->deedDomainModel->update((int) $domain['id'], $projectId, $assigneeId);

        return $this->record($this->watched($domain['name']));
    }

    public function lookup(array $args): array
    {
        $this->assertAllowed($this->helper->user->hasAccess('LookupController', 'index'));
        try {
            [$type, $value] = LookupQuery::classify(trim($args['query']));
        } catch (InvalidArgumentException $exception) {
            throw self::invalidName($exception, 'query must be a domain name, IP address or ASN.');
        }
        $record = $this->deedHttp->within(
            self::REGISTRY_SECONDS,
            fn (): array => $this->deedRdap->lookupQuery($type, $value)
        );

        return ['type' => $type, 'value' => $value]
            + ($type === 'domain' ? ['watched' => $this->deedDomainModel->getByName($value) !== null] : [])
            + self::plain($record);
    }

    private function isManager(): bool
    {
        return $this->helper->user->hasAccess('DomainController', 'index');
    }

    private function assertAllowed(bool $allowed): void
    {
        if (!$allowed) {
            throw new AccessDeniedException();
        }
    }

    private function assertAssignable(int $currentProjectId, int $projectId, int $assigneeId): void
    {
        $problem = $this->deedDomainAssignment->check(
            (int) $this->userSession->getId(),
            $this->userSession->isAdmin(),
            $currentProjectId,
            $projectId,
            $assigneeId
        );
        if ($problem !== null) {
            throw new InvalidArgumentException(match ($problem) {
                'project' => $projectId === 0
                    ? 'Without a project, renewal tasks go to the default project, and you are not a project manager or member there. Give project_id.'
                    : "Project $projectId does not exist, or you are not a project manager or member there.",
                'member' => 'The assignee cannot hold tasks in that project.',
                default => 'assignee_id must be an active user.',
            });
        }
    }

    /** The watched domain with this name. Only managers get here, and they may see every name. */
    private function watched(string $input): array
    {
        try {
            $name = DomainModel::normalise($input);
        } catch (InvalidArgumentException $exception) {
            throw self::invalidName($exception, 'name is not a valid domain name.');
        }

        return $this->deedDomainModel->getByName($name)
            ?? throw new InvalidArgumentException("$name is not on the watchlist.");
    }

    private static function invalidName(InvalidArgumentException $exception, string $message): InvalidArgumentException
    {
        return new InvalidArgumentException($exception->getMessage() === 'idn_unsupported'
            ? 'Use Punycode for international domain names, such as xn--bcher-kva.example.'
            : $message, previous: $exception);
    }

    private function record(array $domain): array
    {
        $record = $this->deedDomainRecords->detail(
            $domain,
            fn (int $projectId): bool => $this->helper->user->hasProjectAccess('TaskViewController', 'show', $projectId)
        );
        $history = $this->deedSnapshotModel->history((int) $domain['id'], self::MAX_CHANGES + 1);

        return self::plain($record) + [
            'changes' => array_map(static fn (array $entry): array => [
                'observed_at' => self::value('observed_at', $entry['observed_at']),
                'changes' => array_map(static fn (string $field, array $change): array => [
                    'field' => $field,
                    'before' => self::value($field, $change['before']),
                    'after' => self::value($field, $change['after']),
                ], array_keys($entry['changes']), $entry['changes']),
            ], array_slice($history, 0, self::MAX_CHANGES)),
            'changes_truncated' => count($history) > self::MAX_CHANGES,
        ];
    }

    /** Registry text is a stranger's, so every field goes out as bounded plain data. Domains are known by name. */
    private static function plain(array $record): array
    {
        unset($record['id']);
        foreach ($record as $field => $value) {
            $record[$field] = self::value($field, $value);
        }

        return $record;
    }

    private static function value(string $field, mixed $value): mixed
    {
        return match (true) {
            $value === null => null,
            str_ends_with($field, '_at') => gmdate('Y-m-d\TH:i:s\Z', (int) $value),
            // An exception's message can land here, such as a database error during a sweep.
            in_array($field, ['error', 'last_error', 'referral_error'], true) => preg_match('/\A[a-z0-9_]{1,64}\z/', $value) === 1 ? $value : 'internal_error',
            is_array($value) => array_map(self::text(...), array_slice(array_values(array_filter($value, is_string(...))), 0, self::MAX_ITEMS)),
            is_string($value) => self::text($value),
            default => $value,
        };
    }

    private static function text(string $text): string
    {
        return mb_substr($text, 0, self::MAX_TEXT);
    }
}
