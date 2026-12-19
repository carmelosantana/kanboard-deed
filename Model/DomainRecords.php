<?php

namespace Kanboard\Plugin\Deed\Model;

use Closure;
use Kanboard\Model\ProjectModel;
use Kanboard\Plugin\Deed\Client\RdapClient;

final class DomainRecords
{
    private readonly Closure $clock;

    public function __construct(
        private readonly DomainModel $domains,
        private readonly ProjectModel $projects,
        private readonly RefreshService $refresh,
        private readonly RenewalService $renewals,
        ?Closure $clock = null
    ) {
        $this->clock = $clock ?? time(...);
    }

    public function rows(?int $projectId = null): array
    {
        return $this->buildRows($projectId, false);
    }

    /** The watchlist also shows the last error in its status cell. */
    public function watchlistRows(?int $projectId = null): array
    {
        return $this->buildRows($projectId, true);
    }

    /**
     * The detail record. $canViewProject decides whether the caller may see the open renewal task in a project,
     * as the detail page does: renewal_task_id is null when they cannot.
     */
    public function detail(array $domain, Closure $canViewProject): array
    {
        $projectNames = $this->projectNames([$domain]);
        $renewal = $this->renewals->openRenewalFor((int) $domain['id'], $canViewProject);

        return $this->buildRow($domain, $projectNames, intdiv(($this->clock)(), 86400)) + [
            'last_error' => $domain['last_error'],
            'registered_at' => $domain['registered_at'],
            'registry_expires_at' => $domain['registry_expires_at'],
            'registrar_expires_at' => $domain['registrar_expires_at'],
            'statuses' => $this->decodeList($domain['statuses']),
            'nameservers' => $this->decodeList($domain['nameservers']),
            'last_success_at' => $domain['last_success_at'],
            'renewal_task_id' => $renewal === null ? null : (int) $renewal['id'],
        ];
    }

    private function buildRows(?int $projectId, bool $includeLastError): array
    {
        $domains = $projectId === null ? $this->domains->listAll() : $this->domains->listForProject($projectId);
        $projectNames = $this->projectNames($domains);
        $today = intdiv(($this->clock)(), 86400);
        $rows = [];
        foreach ($domains as $domain) {
            $row = $this->buildRow($domain, $projectNames, $today);
            if ($includeLastError) {
                $row['last_error'] = $domain['last_error'];
            }
            $rows[] = $row;
        }

        return $rows;
    }

    private function buildRow(array $domain, array $projectNames, int $today): array
    {
        $expiry = RdapClient::effectiveExpiry($domain['registry_expires_at'], $domain['registrar_expires_at']);

        return [
            'id' => (int) $domain['id'],
            'name' => $domain['name'],
            'registrar' => $domain['registrar'],
            'expires_at' => $expiry,
            'days_left' => $expiry === null ? null : intdiv($expiry, 86400) - $today,
            'status' => $domain['status'],
            'project_id' => (int) $domain['project_id'],
            'project_name' => $projectNames[$domain['project_id']] ?? null,
            'assignee_id' => (int) $domain['assignee_id'],
            'last_checked_at' => $domain['last_checked_at'],
            'stale' => $this->refresh->isStale($domain),
        ];
    }

    private function projectNames(array $domains): array
    {
        $ids = array_unique(array_filter(array_column($domains, 'project_id')));

        return array_column($this->projects->getAllByIds($ids), 'name', 'id');
    }

    private function decodeList(?string $json): array
    {
        $decoded = json_decode($json ?? '[]');

        return is_array($decoded) ? $decoded : [];
    }
}
