<?php

namespace Kanboard\Plugin\Deed\Model;

use Kanboard\Core\Base;

final class DomainAssignment extends Base
{
    public function projects(int $userId, bool $isAdmin): array
    {
        return $isAdmin
            ? $this->projectModel->getList(false, false)
            : $this->projectUserRoleModel->getProjectsByUser($userId);
    }

    public function assignees(): array
    {
        return $this->userModel->getActiveUsersList();
    }

    public function check(int $userId, bool $isAdmin, int $currentProjectId, int $projectId, int $assigneeId): ?string
    {
        if ($projectId !== 0 && $projectId !== $currentProjectId && !isset($this->projects($userId, $isAdmin)[$projectId])) {
            return 'project';
        }
        if ($assigneeId !== 0 && !isset($this->assignees()[$assigneeId])) {
            return 'assignee';
        }

        return null;
    }
}
