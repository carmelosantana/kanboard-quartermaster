<?php

// Only for the test stack: says yes for a person through the method behind Kanboard's own page.
// accept.php <user id> <package id> <version> <tree> [by itself: 0|1]
PHP_SAPI === 'cli' || exit(1);
chdir('/var/www/app');
$_SERVER['HTTP_HOST'] ??= '127.0.0.1:18431';
require '/var/www/app/app/common.php';
[, $user, $package, $version, $tree] = $argv;
$container['userSession']->initialize($container['userModel']->getById((int) $user));
echo json_encode($container['quartermaster']->people->decideHere((int) $package, (int) $version, $tree, true, isset($argv[5]) ? (bool) $argv[5] : null)), "\n";
