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
 * member role. Custom project roles can forbid creating or closing tasks, so they count as read-only.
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

    public function assignees(): array
    {
        return $this->userModel->getActiveUsersList();
    }

    /**
     * Null when the user may link the domain to $projectId with $assigneeId, else what is wrong:
     * 'project' (not writable; keeping the current project needs write access to it too),
     * 'assignee' (not an active user) or 'member' (cannot hold a task in that project).
     */
    public function check(int $userId, bool $isAdmin, int $currentProjectId, int $projectId, int $assigneeId): ?string
    {
        if ($projectId !== 0 && !isset($this->projects($userId, $isAdmin)[$projectId])
            && !($projectId === $currentProjectId && $this->canWriteProject($projectId, $userId, $isAdmin))) {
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
        $projectIds = $this->deedRenewalService->projectIdsWithOpenTasks((int) $domain['id']);
        $projectId = (int) $domain['project_id'];
        if (!$this->projectModel->exists($projectId)) {
            $projectId = (int) $this->configModel->getOption('deed_default_project_id', 0);
        }
        if ($this->projectModel->exists($projectId)) {
            $projectIds[] = $projectId;
        }

        foreach (array_unique($projectIds) as $id) {
            if (!$this->canWriteProject($id, $userId, $isAdmin)) {
                return false;
            }
        }

        return true;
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
