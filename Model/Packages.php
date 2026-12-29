<?php

namespace Kanboard\Plugin\Quartermaster\Model;

use InvalidArgumentException;

/** Packages and their versions. It checks what is true, not who asks: Service does that. */
final class Packages
{
    public function __construct(private readonly Quartermaster $app)
    {
    }

    public function find(int $id): ?array
    {
        return $this->app->db->one('SELECT * FROM qm_packages WHERE id = ?', [$id]);
    }

    public function named(string $name): ?array
    {
        return $this->app->db->one('SELECT * FROM qm_packages WHERE name = ?', [$name]);
    }

    public function version(int $package, int $number): ?array
    {
        return $this->app->db->one('SELECT * FROM qm_versions WHERE package_id = ? AND number = ?', [$package, $number]);
    }

    /** The newest version that is released and was not recalled. */
    public function released(int $package, int $upTo = PHP_INT_MAX): ?array
    {
        return $this->app->db->one('SELECT * FROM qm_versions WHERE package_id = ? AND released_at > 0 AND recalled_at = 0 AND number <= ? ORDER BY number DESC LIMIT 1', [$package, min($upTo, 2147483647)]);
    }

    /** Skill names of other packages that the one who asks may see. @return array<string, string> skill => package */
    public function skillNames(int $except = 0): array
    {
        $names = [];
        $user = $this->app->access->id();
        foreach ($this->app->db->all('SELECT p.name, p.project_id, t.skills FROM qm_packages p JOIN qm_versions v ON v.package_id = p.id AND v.number = p.head JOIN qm_trees t ON t.hash = v.tree WHERE p.id <> ? ORDER BY p.name', [$except]) as $row) {
            foreach ($this->app->access->sees($user, $row) ? json_decode($row['skills'], true) : [] as $skill) {
                $names[$skill['name']] ??= $row['name'];
            }
        }
        return $names;
    }

    /**
     * @param array<string, array{string, bool}> $contents
     * @param array{origin: string, note?: string, source?: array, commit?: string, agents?: array, owner?: string} $facts
     * @return array{array, array} the package and its first version
     */
    public function create(string $name, ?int $project, string $owner, array $contents, int $author, array $facts): array
    {
        $name = Shape::name($name);
        return $this->app->db->write(function () use ($name, $project, $owner, $contents, $author, $facts): array {
            $this->app->store->lock();
            if ($this->named($name) !== null) {
                throw new InvalidArgumentException("The name \"$name\" is taken.");
            }
            $now = $this->app->now();
            $id = $this->app->db->insert('qm_packages', ['name' => $name, 'about' => '', 'project_id' => $project, 'owner' => $owner, 'source' => Store::json($facts['source'] ?? []), 'agents' => Store::json($facts['agents'] ?? []), 'created_by' => $author, 'created_at' => $now, 'updated_at' => $now]);
            $version = $this->add($id, 0, $contents, $author, $facts);
            return [$this->find($id), $version];
        });
    }

    /**
     * Adds a version on top of $base. Null when the files are the same as in the newest one. It is refused when someone
     * else than the one in $facts owns the package by now.
     *
     * @param array<string, array{string, bool}> $contents
     */
    public function add(int $id, int $base, array $contents, int $author, array $facts): ?array
    {
        return $this->app->db->write(function () use ($id, $base, $contents, $author, $facts): ?array {
            $this->app->store->lock();
            $package = $this->app->db->hold('qm_packages', 'id = ?', [$id]) ?? throw new InvalidArgumentException('That package is gone.');
            if (isset($facts['owner']) && $facts['owner'] !== $package['owner']) {
                throw new InvalidArgumentException('Someone just changed who owns this package. Look at it again.');
            }
            $head = (int) $package['head'];
            if ($base !== $head) {
                throw new Stale($base, $head);
            }
            $tree = $this->app->store->put($contents);
            if ($head > 0 && $this->version($id, $head)['tree'] === $tree->hash) {
                return null;
            }
            $source = json_decode($package['source'], true);
            $agent = $this->app->access->isAgent($author);
            $this->app->db->insert('qm_versions', [
                'package_id' => $id, 'number' => $head + 1, 'tree' => $tree->hash, 'base' => $base, 'origin' => $facts['origin'], 'note' => self::cut($facts['note'] ?? '', 500), 'author' => $author, 'by_agent' => (int) $agent,
                'owner' => $package['owner'], 'source' => $package['owner'] === 'git' ? self::cut(Sources::label($source), 255) : '', 'commit_id' => $facts['commit'] ?? '', 'created_at' => $this->app->now(),
            ]);
            $this->app->db->update('qm_packages', ['head' => $head + 1, 'about' => Shape::about($contents), 'updated_at' => $this->app->now()], $id);
            $this->log($package, $author, $head === 0 ? 'made' : $facts['origin'], $head + 1, $facts['note'] ?? '');
            return $this->version($id, $head + 1);
        });
    }

    public function release(int $id, int $number, int $by, bool $rule = false): void
    {
        $this->app->db->write(function () use ($id, $number, $by, $rule): void {
            $package = $this->app->db->hold('qm_packages', 'id = ?', [$id]);
            $version = $this->version($id, $number) ?? throw new InvalidArgumentException("There is no version $number.");
            if ((int) $version['released_at'] > 0 && (int) $version['recalled_at'] === 0) {
                throw new InvalidArgumentException("Version $number is released already.");
            }
            if ($number < (int) ($this->released($id)['number'] ?? 0)) {
                throw new InvalidArgumentException("A newer version is released. To go back to version $number, bring it back as a new version, or recall the newer one.");
            }
            $this->app->db->update('qm_versions', ['released_at' => $this->app->now(), 'released_by' => $by, 'recalled_at' => 0, 'recalled_by' => 0, 'reason' => ''], (int) $version['id']);
            $this->log($package, $by, $rule ? 'released by rule' : 'released', $number);
        });
    }

    public function recall(int $id, int $number, int $by, string $reason): void
    {
        $this->app->db->write(function () use ($id, $number, $by, $reason): void {
            $package = $this->app->db->hold('qm_packages', 'id = ?', [$id]);
            $version = $this->version($id, $number) ?? throw new InvalidArgumentException("There is no version $number.");
            if ((int) $version['released_at'] === 0 || (int) $version['recalled_at'] > 0) {
                throw new InvalidArgumentException("Version $number is not released.");
            }
            $this->app->db->update('qm_versions', ['recalled_at' => $this->app->now(), 'recalled_by' => $by, 'reason' => self::cut($reason, 190)], (int) $version['id']);
            $this->log($package, $by, 'recalled', $number, $reason);
        });
    }

    public function delete(int $id, int $by): void
    {
        $this->app->db->write(function () use ($id, $by): void {
            $package = $this->find($id);
            foreach (['qm_reports', 'qm_proposals', 'qm_decisions', 'qm_choices', 'qm_assignments', 'qm_versions'] as $table) {
                $this->app->db->change("DELETE FROM $table WHERE package_id = ?", [$id]);
            }
            $this->app->db->change('DELETE FROM qm_packages WHERE id = ?', [$id]);
            $this->log($package, $by, 'deleted', (int) $package['head']);
        });
        $this->app->store->sweep();
    }

    public function log(array $package, int $actor, string $what, int $number = 0, string $detail = ''): void
    {
        $this->app->db->insert('qm_events', ['package_id' => (int) $package['id'], 'name' => $package['name'], 'project_id' => (int) $package['project_id'], 'actor' => $actor, 'by_agent' => (int) $this->app->access->isAgent($actor), 'what' => $what, 'number' => $number, 'detail' => self::cut($detail, 500), 'at' => $this->app->now()]);
    }

    public static function cut(string $text, int $length): string
    {
        return mb_strimwidth(trim(mb_scrub($text, 'UTF-8')), 0, $length, '…');
    }
}
