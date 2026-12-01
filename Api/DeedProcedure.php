<?php

namespace Kanboard\Plugin\Deed\Api;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Exception\ResponseException;
use Kanboard\Plugin\Deed\Model\BulkLimitException;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Deed\Model\DomainModel;
use Kanboard\Plugin\Deed\Model\LookupQuery;
use Pimple\Container;

// JSON null is an invalid selector, so omission needs a distinct default.
enum DomainSelector
{
    case Omitted;
}

final class DeedProcedure
{
    public function __construct(private readonly Container $container)
    {
    }

    public function deedDomainList(mixed $project_id = 0): array
    {
        $this->guard();
        if (!is_int($project_id)) {
            throw new ResponseException('Invalid params', -32602);
        }

        return $this->container['deedDomainRecords']->rows($project_id === 0 ? null : $project_id);
    }

    public function deedDomainGet(
        mixed $domain_id = DomainSelector::Omitted,
        mixed $name = DomainSelector::Omitted
    ): ?array {
        $this->guard();
        if (($domain_id === DomainSelector::Omitted) === ($name === DomainSelector::Omitted)) {
            throw new ResponseException('Invalid params', -32602);
        }

        if ($domain_id !== DomainSelector::Omitted) {
            if (!is_int($domain_id)) {
                throw new ResponseException('Invalid params', -32602);
            }
            $domain = $this->container['deedDomainModel']->get($domain_id);
        } else {
            if (!is_string($name)) {
                throw new ResponseException('Invalid params', -32602);
            }
            try {
                $name = DomainModel::normalise($name);
            } catch (InvalidArgumentException) {
                throw new ResponseException('Invalid params', -32602);
            }
            $domain = $this->container['db']->table('deed_domains')->eq('name', $name)->findOne();
        }

        return $domain === null ? null : $this->container['deedDomainRecords']->detail($domain, $this->canViewProject());
    }

    public function deedDomainAdd(mixed $domains = null, mixed $project_id = 0, mixed $assignee_id = 0): array
    {
        $this->guard();
        if (!is_int($project_id) || !is_int($assignee_id)) {
            throw new ResponseException('Invalid params', -32602);
        }
        if (is_array($domains) && array_is_list($domains)) {
            foreach ($domains as $domain) {
                if (!is_string($domain)) {
                    throw new ResponseException('Invalid params', -32602);
                }
            }
            $domains = implode("\n", $domains);
        }
        if (!is_string($domains) || preg_match('/\A[,\s]*\z/u', $domains) === 1) {
            throw new ResponseException('Invalid params', -32602);
        }

        $this->checkAssignment(0, $project_id, $assignee_id);

        try {
            return $this->container['deedDomainModel']->bulkAdd(
                $domains,
                $this->container['userSession']->getId(),
                $project_id,
                $assignee_id
            );
        } catch (BulkLimitException $exception) {
            throw new ResponseException('Invalid params', -32602, $exception, $exception->reason());
        }
    }

    public function deedDomainRefresh(mixed $domain_id = null): ?array
    {
        $this->guard();
        if (!is_int($domain_id)) {
            throw new ResponseException('Invalid params', -32602);
        }

        $existing = $this->container['deedDomainModel']->get($domain_id);
        if ($existing === null) {
            return null;
        }
        // Same rule as the Refresh button: a refresh writes renewal tasks in the linked (or default) project
        // and in every project still holding an open renewal task for the domain.
        $userSession = $this->container['userSession'];
        if (!$this->container['deedDomainAssignment']->canRefresh($existing, $userSession->getId(), $userSession->isAdmin())) {
            throw new AccessDeniedException();
        }

        $domain = $this->container['deedRefreshService']->refresh($domain_id);
        if ($domain === null) {
            return null;
        }

        $detail = $this->container['deedDomainRecords']->detail($domain, $this->canViewProject());

        return array_intersect_key($detail, array_flip([
            'id', 'name', 'registrar', 'expires_at', 'days_left', 'status',
            'project_id', 'project_name', 'assignee_id', 'last_checked_at', 'stale',
        ]));
    }

    public function deedDomainUpdate(mixed $domain_id = null, mixed $project_id = null, mixed $assignee_id = null): bool
    {
        $this->guard();
        if (!is_int($domain_id) || !is_int($project_id) || !is_int($assignee_id)) {
            throw new ResponseException('Invalid params', -32602);
        }

        $domains = $this->container['deedDomainModel'];
        $domain = $domains->get($domain_id);
        if ($domain === null) {
            throw new ResponseException('Invalid params', -32602);
        }
        $this->checkAssignment((int) $domain['project_id'], $project_id, $assignee_id);
        $domains->update($domain_id, $project_id, $assignee_id);

        return true;
    }

    public function deedDomainRemove(mixed $domain_id = null): bool
    {
        $this->guard();
        if (!is_int($domain_id)) {
            throw new ResponseException('Invalid params', -32602);
        }

        return $this->container['deedDomainModel']->remove($domain_id);
    }

    public function deedLookup(mixed $query = null): array
    {
        $this->guard();
        if (!is_string($query)) {
            throw new ResponseException('Invalid params', -32602);
        }

        try {
            [$type, $value] = LookupQuery::classify(trim($query));
        } catch (InvalidArgumentException) {
            throw new ResponseException('Invalid params', -32602);
        }

        $rdap = $this->container['deedRdap'];
        $record = match ($type) {
            'domain' => $rdap->lookupDomain($value),
            'network' => $rdap->lookupIp($value),
            'autnum' => $rdap->lookupAsn($value),
        };

        return ['type' => $type, 'value' => $value, 'record' => $record];
    }

    private function checkAssignment(int $currentProjectId, int $projectId, int $assigneeId): void
    {
        $session = $this->container['userSession'];
        $invalidAssignment = $this->container['deedDomainAssignment']->check(
            $session->getId(),
            $session->isAdmin(),
            $currentProjectId,
            $projectId,
            $assigneeId
        );
        if ($invalidAssignment !== null) {
            throw new ResponseException('Invalid params', -32602);
        }
    }

    /** The detail page's rule for showing a renewal task: the caller can open tasks in its project. */
    private function canViewProject(): \Closure
    {
        return fn (int $projectId): bool => $this->container['helper']->user->hasProjectAccess('TaskViewController', 'show', $projectId);
    }

    private function guard(): void
    {
        $session = $this->container['userSession'];
        if ($session->getId() <= 0
            || $this->container['api']->getUsername() === 'jsonrpc'
            || !in_array($session->getRole(), [Role::APP_MANAGER, Role::APP_ADMIN], true)
        ) {
            throw new AccessDeniedException();
        }
    }
}
