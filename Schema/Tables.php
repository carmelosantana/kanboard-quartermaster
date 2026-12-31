<?php

namespace Kanboard\Plugin\Quartermaster\Schema;

use PDO;

/** Version 1 for every driver. $t names the driver's spelling of id (auto primary key), big, text, bin (exact compare) and engine. */
function create_tables(PDO $pdo, array $t): void
{
    ['id' => $id, 'big' => $big, 'text' => $text, 'bin' => $bin, 'engine' => $engine] = $t;
    $table = static fn (string $name, string $columns) => $pdo->exec("CREATE TABLE IF NOT EXISTS $name ($columns)$engine");
    $user = 'FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE';
    $package = 'FOREIGN KEY (package_id) REFERENCES qm_packages(id) ON DELETE CASCADE';

    $table('qm_state', "name VARCHAR(80) NOT NULL PRIMARY KEY, value $text NOT NULL");
    // Contents and trees are named by their hash, never change, and are shared by every version that holds them.
    $table('qm_blobs', "hash CHAR(64) NOT NULL PRIMARY KEY, size INTEGER NOT NULL, body $text NOT NULL");
    $table('qm_trees', "hash CHAR(64) NOT NULL PRIMARY KEY, files $text NOT NULL, size INTEGER NOT NULL, risks $text NOT NULL, skills $text NOT NULL");
    $table('qm_packages', "id $id, name VARCHAR(64)$bin NOT NULL UNIQUE, about $text NOT NULL, project_id INTEGER NULL,
        owner VARCHAR(8) NOT NULL, source $text NOT NULL, agents $text NOT NULL, head INTEGER NOT NULL DEFAULT 0,
        created_by INTEGER NOT NULL, created_at $big NOT NULL, updated_at $big NOT NULL, checked_at $big NOT NULL DEFAULT 0, trouble VARCHAR(190) NOT NULL DEFAULT '',
        FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE");
    $table('qm_versions', "id $id, package_id INTEGER NOT NULL, number INTEGER NOT NULL, tree CHAR(64) NOT NULL, base INTEGER NOT NULL, origin VARCHAR(10) NOT NULL,
        note VARCHAR(500) NOT NULL DEFAULT '', author INTEGER NOT NULL, by_agent INTEGER NOT NULL DEFAULT 0, owner VARCHAR(8) NOT NULL, source VARCHAR(255) NOT NULL DEFAULT '', commit_id VARCHAR(64) NOT NULL DEFAULT '',
        created_at $big NOT NULL, released_at $big NOT NULL DEFAULT 0, released_by INTEGER NOT NULL DEFAULT 0, recalled_at $big NOT NULL DEFAULT 0, recalled_by INTEGER NOT NULL DEFAULT 0, reason VARCHAR(190) NOT NULL DEFAULT '',
        UNIQUE (package_id, number), $package");
    $table('qm_assignments', "id $id, package_id INTEGER NOT NULL, scope VARCHAR(8) NOT NULL, target INTEGER NOT NULL DEFAULT 0, pinned INTEGER NOT NULL DEFAULT 0, required INTEGER NOT NULL DEFAULT 0,
        created_by INTEGER NOT NULL, created_at $big NOT NULL, UNIQUE (package_id, scope, target), $package");
    // A yes or no belongs to one person and to the exact files of one version.
    $table('qm_decisions', "id $id, user_id INTEGER NOT NULL, package_id INTEGER NOT NULL, tree CHAR(64) NOT NULL, number INTEGER NOT NULL, yes INTEGER NOT NULL, via VARCHAR(8) NOT NULL, at $big NOT NULL,
        UNIQUE (user_id, package_id, tree), $user, $package");
    $table('qm_choices', "user_id INTEGER NOT NULL, package_id INTEGER NOT NULL, auto INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (user_id, package_id), $user, $package");
    // The number a person's devices remember. It only grows.
    $table('qm_sets', "user_id INTEGER NOT NULL PRIMARY KEY, number INTEGER NOT NULL, hash CHAR(64) NOT NULL, at $big NOT NULL, $user");
    $table('qm_devices', "id $id, user_id INTEGER NOT NULL, name VARCHAR(80) NOT NULL, token CHAR(64) NOT NULL DEFAULT '', code CHAR(64) NOT NULL DEFAULT '', code_until $big NOT NULL DEFAULT 0,
        created_at $big NOT NULL, seen_at $big NOT NULL DEFAULT 0, number INTEGER NOT NULL DEFAULT 0, may_push INTEGER NOT NULL DEFAULT 0, client VARCHAR(40) NOT NULL DEFAULT '', platform VARCHAR(40) NOT NULL DEFAULT '', agents $text NOT NULL, warnings $text NOT NULL, $user");
    $table('qm_reports', "device_id INTEGER NOT NULL, package_id INTEGER NOT NULL, project_id INTEGER NOT NULL DEFAULT 0, state VARCHAR(12) NOT NULL, tree CHAR(64) NOT NULL DEFAULT '', note VARCHAR(500) NOT NULL DEFAULT '', places $text NOT NULL, at $big NOT NULL,
        PRIMARY KEY (device_id, package_id, project_id), FOREIGN KEY (device_id) REFERENCES qm_devices(id) ON DELETE CASCADE, $package");
    $table('qm_proposals', "id $id, package_id INTEGER NOT NULL, base INTEGER NOT NULL, commit_id VARCHAR(64) NOT NULL DEFAULT '', tree CHAR(64) NOT NULL, title VARCHAR(190) NOT NULL, note $text NOT NULL, author INTEGER NOT NULL, by_agent INTEGER NOT NULL DEFAULT 0,
        device VARCHAR(80) NOT NULL DEFAULT '', state VARCHAR(8) NOT NULL, size INTEGER NOT NULL DEFAULT 0, created_at $big NOT NULL, closed_at $big NOT NULL DEFAULT 0, closed_by INTEGER NOT NULL DEFAULT 0, $package");
    $table('qm_events', "id $id, package_id INTEGER NOT NULL, name VARCHAR(64) NOT NULL, project_id INTEGER NOT NULL DEFAULT 0, actor INTEGER NOT NULL, by_agent INTEGER NOT NULL DEFAULT 0, what VARCHAR(24) NOT NULL, number INTEGER NOT NULL DEFAULT 0, detail VARCHAR(500) NOT NULL DEFAULT '', at $big NOT NULL");

    foreach (['qm_versions_tree' => 'qm_versions (tree)', 'qm_assignments_target' => 'qm_assignments (scope, target)', 'qm_devices_user' => 'qm_devices (user_id)', 'qm_devices_code' => 'qm_devices (code)',
        'qm_proposals_state' => 'qm_proposals (package_id, state)', 'qm_proposals_tree' => 'qm_proposals (tree)', 'qm_proposals_author' => 'qm_proposals (author, state)', 'qm_events_package' => 'qm_events (package_id, id)', 'qm_packages_project' => 'qm_packages (project_id)'] as $name => $on) {
        $pdo->exec("CREATE INDEX $name ON $on");
    }
    $pdo->exec("INSERT INTO qm_state (name, value) VALUES ('store', '')");
}

/** Version 2: a no can say why. */
function add_reasons(PDO $pdo): void
{
    $pdo->exec("ALTER TABLE qm_decisions ADD COLUMN reason VARCHAR(300) NOT NULL DEFAULT ''");
}
