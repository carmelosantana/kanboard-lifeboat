<?php
// Seeds the throwaway Kanboard of mcp.sh and prints its users, passwords and MCP tokens as JSON. Never for a real one.
require '/var/www/app/app/common.php';

use Kanboard\Plugin\McpServer\Auth\TokenStore;

$password = bin2hex(random_bytes(12));
// Inside the container nginx listens on port 80: the exposure check asks the real web server.
$container['configModel']->save(['application_url' => 'http://127.0.0.1/']);
$admin = (int) $container['userModel']->create(['username' => 'e2e-admin', 'password' => $password, 'role' => 'app-admin']);
$user = (int) $container['userModel']->create(['username' => 'e2e-user', 'password' => $password, 'role' => 'app-manager']);
$project = (int) $container['projectModel']->create(['name' => 'E2E'], $admin, true);
$task = (int) $container['taskCreationModel']->create(['title' => 'before', 'project_id' => $project]);
// Attachments that do not compress, so a run lasts long enough to be caught at work.
for ($i = 0; $i < 6; $i++) {
    $path = 'tasks/'.$task.'/'.bin2hex(random_bytes(20));
    @mkdir(dirname(FILES_DIR.'/'.$path), 0755, true);
    $fh = fopen(FILES_DIR.'/'.$path, 'wb');
    for ($mb = 0; $mb < 20; $mb++) {
        fwrite($fh, random_bytes(1 << 20));
    }
    fclose($fh);
    $container['db']->table('task_has_files')->insert(['name' => "file$i.bin", 'path' => $path, 'task_id' => $task, 'size' => 20 << 20, 'date' => time(), 'user_id' => $admin, 'is_image' => 0]);
}
$tokens = new TokenStore($container['db']);
echo json_encode([
    'password' => $password,
    'task' => $task,
    'write' => 'e2e-admin:'.$tokens->issue($admin, 'write', 'write', null)['token'],
    'read' => 'e2e-admin:'.$tokens->issue($admin, 'read', 'read', null)['token'],
    'user' => 'e2e-user:'.$tokens->issue($user, 'user', 'write', null)['token'],
]);
