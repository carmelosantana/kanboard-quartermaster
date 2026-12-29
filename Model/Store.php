<?php

namespace Kanboard\Plugin\Quartermaster\Model;

/** File contents, one row per hash, and the lists of files that name them. Nothing here is ever changed. */
final class Store
{
    public function __construct(private readonly Db $db)
    {
    }

    /** Inside a write transaction. Whoever stores or clears waits for the other, so nothing in use is cleared. */
    public function lock(): void
    {
        $this->db->hold('qm_state', 'name = ?', ['store']);
    }

    /** @param array<string, array{string, bool}> $contents */
    public function put(array $contents): Tree
    {
        $tree = Tree::of($contents);
        $this->lock();
        if ($this->db->value('SELECT hash FROM qm_trees WHERE hash = ?', [$tree->hash]) !== null) {
            return $tree;
        }
        foreach ($contents as [$bytes]) {
            $this->db->insertOnce('qm_blobs', ['hash' => hash('sha256', $bytes), 'size' => strlen($bytes), 'body' => base64_encode($bytes)], 'hash');
        }
        $this->db->insertOnce('qm_trees', ['hash' => $tree->hash, 'files' => self::json($tree->files), 'size' => $tree->size, 'risks' => self::json(Risks::of($contents)), 'skills' => self::json(Shape::skills($contents))], 'hash');
        return $tree;
    }

    /** @return array{hash: string, size: int, files: list<array>, risks: list<array>, skills: list<array>} */
    public function tree(string $hash): array
    {
        $row = $this->db->one('SELECT * FROM qm_trees WHERE hash = ?', [$hash]) ?? throw new \RuntimeException('A version has lost its files.');
        return ['hash' => $hash, 'size' => (int) $row['size']] + array_map(static fn (string $json): array => json_decode($json, true, 512, JSON_THROW_ON_ERROR), ['files' => $row['files'], 'risks' => $row['risks'], 'skills' => $row['skills']]);
    }

    /** @return list<array> */
    public function files(string $hash): array
    {
        return json_decode((string) $this->db->value('SELECT files FROM qm_trees WHERE hash = ?', [$hash]), true) ?? [];
    }

    /** @return list<array> */
    public function risks(string $hash): array
    {
        return json_decode((string) $this->db->value('SELECT risks FROM qm_trees WHERE hash = ?', [$hash]), true) ?? [];
    }

    public function bytes(string $hash): ?string
    {
        $body = $this->db->value('SELECT body FROM qm_blobs WHERE hash = ?', [$hash]);
        return $body === null ? null : (string) base64_decode((string) $body);
    }

    /** Everything in a version, as it was given. @return array<string, array{string, bool}> */
    public function contents(string $tree): array
    {
        $contents = [];
        foreach ($this->files($tree) as [$path, $executable, , $hash]) {
            $contents[$path] = [$this->bytes($hash) ?? throw new \RuntimeException('A file has lost its contents.'), $executable];
        }
        return $contents;
    }

    /** Bytes that the lists of a version take. */
    public function lists(string $tree): int
    {
        return (int) $this->db->value('SELECT LENGTH(files) + LENGTH(risks) + LENGTH(skills) FROM qm_trees WHERE hash = ?', [$tree]);
    }

    /** Clears trees that no version and no suggestion names, then contents that no tree names. */
    public function sweep(): int
    {
        return $this->db->write(function (): int {
            $this->lock();
            $this->db->change('DELETE FROM qm_trees WHERE hash NOT IN (SELECT tree FROM qm_versions) AND hash NOT IN (SELECT tree FROM qm_proposals)');
            $used = [];
            foreach ($this->db->run('SELECT files FROM qm_trees') as $row) {
                $used += array_fill_keys(array_column(json_decode($row['files'], true), 3), true);
            }
            $unused = array_values(array_filter(array_column($this->db->all('SELECT hash FROM qm_blobs'), 'hash'), static fn (string $hash): bool => !isset($used[$hash])));
            foreach (array_chunk($unused, 200) as $some) {
                $this->db->change('DELETE FROM qm_blobs WHERE hash IN ('.implode(', ', array_fill(0, count($some), '?')).')', $some);
            }
            return count($unused);
        });
    }

    public static function json(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
