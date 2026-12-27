<?php

// Only for the test stack: a token for the MCP server, as its own page makes one. token.php <user id>
PHP_SAPI === 'cli' || exit(1);
chdir('/var/www/app');
require '/var/www/app/app/common.php';
echo json_encode((new Kanboard\Plugin\McpServer\Auth\TokenStore($container['db']))->issue((int) $argv[1], 'test', 'write', time() + 3600)), "\n";
