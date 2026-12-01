<?php

namespace Kanboard\Plugin\Deed\Test;

use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Deed\Model\DomainAssignment;
use KanboardTests\units\Base;

require_once 'tests/units/Base.php';
require_once __DIR__.'/ReleasesConnection.php';

class DomainAssignmentTest extends Base
{
    use ReleasesConnection;

    public function testProjectsFollowWriteRolesAndKeepingNeedsWriteAccess(): void
    {
        $projects = $this->container['projectModel'];
        $allowed = (int) $projects->create(['name' => 'Project A'], 1, true);
        $hidden = (int) $projects->create(['name' => 'Project B', 'is_private' => 1]);
        $manager = (int) $this->container['userModel']->create(['username' => 'manager', 'role' => Role::APP_MANAGER]);
        $this->container['projectUserRoleModel']->addUser($allowed, $manager, Role::PROJECT_MEMBER);
        $assignment = new DomainAssignment($this->container);

        $this->assertSame([$allowed => 'Project A'], $assignment->projects($manager, false));
        $this->assertSame([$allowed => 'Project A', $hidden => 'Project B'], $assignment->projects(1, true));
        $this->assertSame('project', $assignment->check($manager, false, $allowed, $hidden, 0));
        $this->assertSame('project', $assignment->check($manager, false, $hidden, $hidden, 0));
        $this->assertNull($assignment->check($manager, false, $hidden, $allowed, 0));
        $this->assertNull($assignment->check($manager, false, $hidden, 0, 0));
        $this->assertNull($assignment->check(1, true, $allowed, $hidden, 0));
    }

    public function testOnlyActiveUsersMayBeAssigned(): void
    {
        $users = $this->container['userModel'];
        $active = (int) $users->create(['username' => 'active-owner']);
        $disabled = (int) $users->create(['username' => 'disabled-owner']);
        $users->disable($disabled);
        $assignment = new DomainAssignment($this->container);

        $this->assertSame('active-owner', $assignment->assignees()[$active]);
        $this->assertArrayNotHasKey($disabled, $assignment->assignees());
        $this->assertArrayNotHasKey(0, $assignment->assignees());
        $this->assertSame('assignee', $assignment->check(1, true, 0, 0, $disabled));
        $this->assertNull($assignment->check(1, true, 0, 0, $active));
        $this->assertNull($assignment->check(1, true, 0, 0, 0));
    }
}
