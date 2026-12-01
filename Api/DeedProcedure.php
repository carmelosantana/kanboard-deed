<?php

namespace Kanboard\Plugin\Deed\Api;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Exception\ResponseException;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Deed\Model\DomainModel;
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

        return $domain === null ? null : $this->container['deedDomainRecords']->detail($domain);
    }

    public function deedDomainAdd(mixed $domains = null, mixed $project_id = 0, mixed $assignee_id = 0): never
    {
        $this->guard();
        throw new ResponseException('Not implemented', -32601);
    }

    public function deedDomainRefresh(mixed $domain_id = null): never
    {
        $this->guard();
        throw new ResponseException('Not implemented', -32601);
    }

    public function deedDomainUpdate(mixed $domain_id = null, mixed $project_id = null, mixed $assignee_id = null): never
    {
        $this->guard();
        throw new ResponseException('Not implemented', -32601);
    }

    public function deedDomainRemove(mixed $domain_id = null): never
    {
        $this->guard();
        throw new ResponseException('Not implemented', -32601);
    }

    public function deedLookup(mixed $query = null): never
    {
        $this->guard();
        throw new ResponseException('Not implemented', -32601);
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
