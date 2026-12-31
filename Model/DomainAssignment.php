<?php

namespace Kanboard\Plugin\Deed\Model;

use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;

/**
 * Who may link a domain to which project and assignee, and who may refresh it. The edit page and the
 * JSON-RPC procedures both ask here, so they cannot drift.
 *
 * Deed creates, comments on and closes renewal tasks in the linked project (or the default one), so every
 * rule is about write access there: app admins may write anywhere, others need a built-in project manager or
 * member role. A domain without a project counts as one in the default project. Custom project roles can forbid creating or closing tasks, so they count as read-only.
 */
final class DomainAssignment extends Base
{
    /** Projects the user may link a domain to (id => name), without a "None" entry. */
    public function projects(int $userId, bool $isAdmin): array
    {
        if ($isAdmin) {
            return $this->projectModel->getList(false, false);
        }

        return array_filter(
            $this->projectUserRoleModel->getProjectsByUser($userId),
            fn ($name, $projectId) => $this->hasWriteRole((int) $projectId, $userId),
            ARRAY_FILTER_USE_BOTH
        );
    }

    /** What a form offers: those projects, and 0 for none when the user may also write to the default project. */
    public function choices(int $userId, bool $isAdmin): array
    {
        return ($this->canWriteRenewals(0, $userId, $isAdmin) ? [0 => t('None')] : []) + $this->projects($userId, $isAdmin);
    }

    public function assignees(): array
    {
        return $this->userModel->getActiveUsersList();
    }

    /**
     * Null when the user may link the domain to $projectId with $assigneeId, else what is wrong:
     * 'project' (not writable, nor is the default project for 0; keeping the current project needs write access too),
     * 'assignee' (not an active user) or 'member' (cannot hold a task in that project).
     */
    public function check(int $userId, bool $isAdmin, int $currentProjectId, int $projectId, int $assigneeId): ?string
    {
        if ($projectId !== 0 && !isset($this->projects($userId, $isAdmin)[$projectId])
            && !($projectId === $currentProjectId && $this->canWriteProject($projectId, $userId, $isAdmin))) {
            return 'project';
        }
        if (!$this->canWriteRenewals($projectId, $userId, $isAdmin)) {
            return 'project';
        }
        if ($assigneeId !== 0 && !isset($this->assignees()[$assigneeId])) {
            return 'assignee';
        }
        if ($assigneeId !== 0 && $projectId !== 0 && !$this->projectPermissionModel->isAssignable($projectId, $assigneeId)) {
            return 'member';
        }

        return null;
    }

    /**
     * A refresh evaluates the renewal, which writes to the project it targets (the linked one, else the default)
     * and to every project still holding an open renewal task for the domain, which it comments on and closes.
     */
    public function canRefresh(array $domain, int $userId, bool $isAdmin): bool
    {
        foreach ($this->deedRenewalService->projectIdsWithOpenTasks((int) $domain['id']) as $id) {
            if (!$this->canWriteProject($id, $userId, $isAdmin)) {
                return false;
            }
        }

        return $this->canWriteRenewals((int) $domain['project_id'], $userId, $isAdmin);
    }

    /** Whether the user may write where a domain linked to $projectId gets its renewal tasks, if anywhere. */
    private function canWriteRenewals(int $projectId, int $userId, bool $isAdmin): bool
    {
        $target = $this->deedRenewalService->projectIdFor($projectId);

        return $target === 0 || $this->canWriteProject($target, $userId, $isAdmin);
    }

    private function canWriteProject(int $projectId, int $userId, bool $isAdmin): bool
    {
        return $isAdmin || $this->hasWriteRole($projectId, $userId);
    }

    private function hasWriteRole(int $projectId, int $userId): bool
    {
        // getUserRole merges group-derived roles.
        return in_array($this->projectUserRoleModel->getUserRole($projectId, $userId), [Role::PROJECT_MANAGER, Role::PROJECT_MEMBER], true);
    }
}
