<?php

// Asks McpServer itself whether it accepts mcp-tools.json: every tool of Quartermaster as its catalogue sees it.
PHP_SAPI === 'cli' || exit(1);
chdir('/var/www/app');
$_SERVER['HTTP_HOST'] ??= '127.0.0.1:18431';
require '/var/www/app/app/common.php';

use Kanboard\Plugin\McpServer\Tools\Providers;

$manifest = json_decode((string) file_get_contents('/var/www/app/plugins/Quartermaster/mcp-tools.json'), false);
$found = Providers::check($manifest, (new Kanboard\Plugin\Quartermaster\Plugin($container))->getMcpHandlers(), $container);
echo json_encode(['tools' => count($manifest->tools), 'refused' => Providers::refusalsFor($container, 'full'), 'check' => $found]), "\n";
