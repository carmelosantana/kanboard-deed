<?php
// Fixture for mcp.sh: two projects and people of every role. Prints JSON.
require '/var/www/app/app/common.php';

$tokens = new Kanboard\Plugin\McpServer\Auth\TokenStore($container['db']);
$out = ['users' => [], 'tokens' => []];
$project = $out['project'] = (int) $container['projectModel']->create(['name' => 'Renewals']);
$out['foreign'] = (int) $container['projectModel']->create(['name' => 'Elsewhere']);
foreach (['manager' => ['app-manager', 'project-member'], 'onlooker' => ['app-manager', 'project-viewer'], 'member' => ['app-user', 'project-member'], 'stranger' => ['app-user', '']] as $name => [$role, $projectRole]) {
    $password = bin2hex(random_bytes(8));
    $id = (int) $container['userModel']->create(['username' => $name, 'password' => $password, 'role' => $role]);
    if ($projectRole !== '') {
        $container['projectUserRoleModel']->addUser($project, $id, $projectRole);
    }
    $out['users'][$name] = ['id' => $id, 'password' => $password];
    $out['tokens'][$name] = $name . ':' . $tokens->issue($id, 'live', 'write', null)['token'];
}
$out['tokens']['reader'] = 'manager:' . $tokens->issue($out['users']['manager']['id'], 'read', 'read', null)['token'];
echo json_encode($out);
