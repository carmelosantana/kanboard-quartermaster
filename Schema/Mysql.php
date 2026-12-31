<?php

namespace Kanboard\Plugin\Quartermaster\Schema;

use PDO;

const VERSION = 2;

require_once __DIR__.'/Tables.php';

function version_1(PDO $pdo): void
{
    create_tables($pdo, ['id' => 'INTEGER NOT NULL AUTO_INCREMENT PRIMARY KEY', 'big' => 'BIGINT', 'text' => 'MEDIUMTEXT', 'bin' => ' COLLATE utf8mb4_bin', 'engine' => ' ENGINE=InnoDB ROW_FORMAT=DYNAMIC DEFAULT CHARSET=utf8mb4']);
}

function version_2(PDO $pdo): void
{
    add_reasons($pdo);
}
