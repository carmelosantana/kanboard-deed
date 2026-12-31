<?php

namespace Kanboard\Plugin\Deed\Test;

use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Deed\Model\DomainAssignment;
use Kanboard\Plugin\Deed\Plugin;
use KanboardTests\units\Base;
use function Kanboard\Plugin\Deed\Schema\version_1;

require_once 'tests/units/Base.php';
require_once __DIR__.'/ReleasesConnection.php';

class DomainAssignmentTest extends Base
{
    use ReleasesConnection;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../Schema/'.ucfirst(DB_DRIVER).'.php';
        version_1($this->container['db']->getConnection());
        (new Plugin($this->container))->initialize();
    }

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

    public static function defaultProjectRoles(): iterable
    {
        yield 'not a member' => [null, false];
        yield 'viewer' => [Role::PROJECT_VIEWER, false];
        yield 'custom role' => ['Limited', false];
        yield 'member' => [Role::PROJECT_MEMBER, true];
        yield 'project manager' => [Role::PROJECT_MANAGER, true];
    }

    /**
     * Renewal tasks of a domain without a project go to the default one, so the same access is needed there.
     * @dataProvider defaultProjectRoles
     */
    public function testNoProjectNeedsWriteAccessToTheDefaultProject(?string $role, bool $allowed): void
    {
        $projects = $this->container['projectModel'];
        $default = (int) $projects->create(['name' => 'Default']);
        $own = (int) $projects->create(['name' => 'Own']);
        $manager = (int) $this->container['userModel']->create(['username' => 'manager', 'role' => Role::APP_MANAGER]);
        $this->container['projectUserRoleModel']->addUser($own, $manager, Role::PROJECT_MEMBER);
        if ($role === 'Limited') {
            $this->container['projectRoleModel']->create($default, $role);
        }
        if ($role !== null) {
            $this->container['projectUserRoleModel']->addUser($default, $manager, $role);
        }
        $assignment = new DomainAssignment($this->container);

        // Without a default project nothing is written anywhere.
        $this->assertNull($assignment->check($manager, false, 0, 0, 0));
        $this->assertArrayHasKey(0, $assignment->choices($manager, false));

        $this->container['configModel']->save(['deed_default_project_id' => (string) $default]);
        $this->assertSame($allowed ? null : 'project', $assignment->check($manager, false, 0, 0, 0));
        $this->assertSame($allowed ? null : 'project', $assignment->check($manager, false, $own, 0, 0));
        $this->assertSame($allowed, isset($assignment->choices($manager, false)[0]));
        $this->assertNull($assignment->check($manager, false, 0, $own, 0));
        $this->assertNull($assignment->check(1, true, 0, 0, 0));
        $this->assertArrayHasKey(0, $assignment->choices(1, true));

        // A default project that is gone receives nothing.
        $projects->remove($default);
        $this->assertNull($assignment->check($manager, false, 0, 0, 0));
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
