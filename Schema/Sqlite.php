<?php

namespace Kanboard\Plugin\Quartermaster\Schema;

use PDO;

const VERSION = 2;

require_once __DIR__.'/Tables.php';

function version_1(PDO $pdo): void
{
    create_tables($pdo, ['id' => 'INTEGER PRIMARY KEY AUTOINCREMENT', 'big' => 'INTEGER', 'text' => 'TEXT', 'bin' => '', 'engine' => '']);
}

function version_2(PDO $pdo): void
{
    add_reasons($pdo);
}
