<?php

namespace Kanboard\Plugin\Quartermaster\Model;

use InvalidArgumentException;

/** What makes a set of files a package: its folders, its skills, the words that describe it, and what may not travel well. */
final class Shape
{
    private const NAME = '/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/';
    /** A larger file with settings was not written by hand. Lists in PHP take fifty times the room they have in a file. */
    private const JSON_MAX = 262_144;

    /**
     * Puts files where a package has them. One skill becomes a package of one, and a folder around everything goes.
     *
     * @param array<string, array{string, bool}> $contents
     * @return array<string, array{string, bool}>
     */
    public static function package(array $contents, string $name): array
    {
        $contents = array_filter($contents, static fn (string|int $path): bool => !self::litter((string) $path), ARRAY_FILTER_USE_KEY);
        while (true) {
            $paths = array_map(strval(...), array_keys($contents));
            $tops = array_unique(array_map(static fn (string $p): string => explode('/', $p, 2)[0], $paths));
            if (count($tops) !== 1 || !str_contains($paths[0], '/') || in_array($tops[array_key_first($tops)], ['skills', 'hooks', 'agents', 'commands'], true) || $tops[array_key_first($tops)][0] === '.') {
                break;
            }
            $contents = array_combine(array_map(static fn (string $p): string => explode('/', $p, 2)[1], $paths), array_values($contents));
        }
        if (isset($contents['SKILL.md']) && !self::skillPaths($contents)) {
            $said = self::front($contents['SKILL.md'][0])['name'] ?? '';
            $contents = self::under($contents, 'skills/'.(preg_match(self::NAME, $said) ? $said : $name).'/');
        } elseif (self::skillPaths($contents) === [] && array_filter(array_keys($contents), static fn ($p): bool => preg_match('~\A[^/]+/SKILL\.md\z~', (string) $p) === 1) !== []) {
            $contents = self::under($contents, 'skills/');
        }
        $servers = isset($contents['.mcp.json']) || isset($contents['hooks/hooks.json']);
        if (self::skillPaths($contents) === [] && !$servers) {
            throw new InvalidArgumentException('There is no skill in these files. A skill is a folder with a file named SKILL.md.');
        }
        return $contents;
    }

    private static function under(array $contents, string $folder): array
    {
        return array_combine(array_map(static fn (string|int $p): string => $folder.$p, array_keys($contents)), array_values($contents));
    }

    /** What computers leave lying around. */
    public static function litter(string $path): bool
    {
        return preg_match('~(?:^|/)(?:\.DS_Store|Thumbs\.db|desktop\.ini|__MACOSX|__pycache__|\._[^/]*)(?:/|$)|\.pyc$~', $path) === 1;
    }

    /** @return array<string, string> folder => name */
    private static function skillPaths(array $contents): array
    {
        $found = [];
        foreach (array_keys($contents) as $path) {
            if (preg_match('~\Askills/([^/]+)/SKILL\.md\z~', (string) $path, $m)) {
                $found[(string) $path] = $m[1];
            }
        }
        return $found;
    }

    /** @return list<array{name: string, about: string}> */
    public static function skills(array $contents): array
    {
        $skills = [];
        foreach (self::skillPaths($contents) as $path => $folder) {
            $skills[] = ['name' => $folder, 'about' => mb_strimwidth(self::front($contents[$path][0])['description'] ?? '', 0, 600, '…')];
        }
        usort($skills, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        return $skills;
    }

    /**
     * A file with settings, or null when it is no JSON, too large to be read, or has two entries with one name in one place:
     * PHP reads the last of them, and another program may read the first.
     */
    public static function json(string $bytes): ?array
    {
        $data = strlen($bytes) > self::JSON_MAX ? null : json_decode($bytes, true);
        // Outside of texts, a colon stands behind each name and nowhere else.
        return is_array($data) && substr_count((string) preg_replace('~"(?:[^"\\\\]++|\\\\.)*+"~s', '', $bytes), ':') === self::entries(json_decode($bytes)) ? $data : null;
    }

    private static function entries(mixed $data): int
    {
        $count = is_object($data) ? count((array) $data) : 0;
        foreach (is_object($data) || is_array($data) ? (array) $data : [] as $value) {
            $count += self::entries($value);
        }
        return $count;
    }

    /** One sentence about the package, from its manifest or its only skill. */
    public static function about(array $contents): string
    {
        foreach (['.claude-plugin/plugin.json', '.codex-plugin/plugin.json', 'plugin.json'] as $path) {
            $said = self::json($contents[$path][0] ?? '')['description'] ?? null;
            if (is_string($said) && trim($said) !== '') {
                return mb_strimwidth(trim(mb_scrub($said)), 0, 1000, '…');
            }
        }
        $skills = self::skills($contents);
        return $skills === [] ? '' : (count($skills) === 1 ? $skills[0]['about'] : implode(', ', array_column($skills, 'name')));
    }

    /** The plain text entries at the top of a skill, read as text and nothing else. @return array<string, string> */
    public static function front(string $text): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        if (!preg_match('/\A(?:\xEF\xBB\xBF)?\s*---[ \t]*\n(.*?)\n---[ \t]*(?:\n|\z)/s', $text, $m)) {
            return [];
        }
        $front = [];
        preg_match_all('/^([A-Za-z_-]+)[ \t]*:(.*(?:\n(?:[ \t]+.*|[ \t]*))*)/m', $m[1], $keys, PREG_SET_ORDER);
        foreach ($keys as [, $key, $value]) {
            $value = trim((string) preg_replace('/\s*\n\s*/', ' ', (string) preg_replace('/\A\s*[>|][+-]?\d?[ \t]*\n/', '', $value)));
            if (preg_match('/\A"(.*)"\z/s', $value, $q)) {
                $value = stripcslashes($q[1]);
            } elseif (preg_match("/\A'(.*)'\z/s", $value, $q)) {
                $value = str_replace("''", "'", $q[1]);
            }
            $front[strtolower($key)] ??= mb_scrub($value);
        }
        return $front;
    }

    public static function name(mixed $name): string
    {
        $name = is_string($name) ? trim($name) : '';
        if (strlen($name) > 48 || preg_match(self::NAME, $name) !== 1) {
            throw new InvalidArgumentException('A package name has lowercase letters, digits and single hyphens, up to 48 characters. For example: release-notes');
        }
        return $name;
    }

    /**
     * What works here and may not work on another computer.
     *
     * @param array<string, string> $elsewhere skill name => package that has it already
     * @return list<string>
     */
    public static function warnings(array $contents, string $name, array $elsewhere = []): array
    {
        $said = [];
        $places = [];
        foreach ($contents as $path => [$bytes]) {
            if (count($places) < 300 && strlen($bytes) < 400_000 && !str_contains($bytes, "\0") && preg_match_all('~(?<![\w.])(?:\~/(?:Projects|Documents|Desktop|Code|code|src|dev|work|repos?)/[\w.-]+|/(?:home|Users)/[a-z][\w.-]*|\$HOME/(?:Projects|Documents|Code|code|src|dev)/[\w.-]+)~', $bytes, $m)) {
                foreach (array_unique($m[0]) as $place) {
                    $places[$place][] = (string) $path;
                }
            }
        }
        ksort($places);
        foreach (array_slice($places, 0, 12, true) as $place => $files) {
            $said[] = 'It names a folder of one computer: '.$place.' in '.$files[0].(count($files) > 1 ? ' and '.(count($files) - 1).' more' : '').'.';
        }
        count($places) > 12 && $said[] = (count($places) - 12).' more folders of one computer are named.';
        foreach (self::skillPaths($contents) as $path => $folder) {
            $front = self::front($contents[$path][0]);
            if (preg_match(self::NAME, $folder) !== 1 || strlen($folder) > 64) {
                $said[] = "Some agents skip the skill \"$folder\", because its folder has more than lowercase letters, digits and single hyphens.";
            }
            if (($front['description'] ?? '') === '') {
                $said[] = "The skill \"$folder\" has no description, so some agents do not load it.";
            } elseif (mb_strlen($front['description']) > 1024) {
                $said[] = "The description of the skill \"$folder\" is longer than 1,024 characters. Some agents cut or refuse it.";
            }
            if (($front['name'] ?? $folder) !== $folder) {
                $said[] = "The skill \"$folder\" calls itself \"{$front['name']}\". Some agents want the folder's name.";
            }
            if (isset($elsewhere[$folder]) && $elsewhere[$folder] !== $name) {
                $said[] = "The package \"{$elsewhere[$folder]}\" has a skill \"$folder\" too. Agents tell them apart only by the package name.";
            }
        }
        return $said;
    }

    /**
     * Files that were copied from another repository, by the UPSTREAM records in the package: lines "repo", "from",
     * "commit", and one "sha256 path" for each file.
     *
     * @return array<string, array{repo: string, commit: string, path: string}> path here => where it comes from
     */
    public static function upstream(array $contents): array
    {
        $true = [];
        $size = 0;
        foreach ($contents as $record => [$bytes]) {
            if (!preg_match('~\A((?:[^/]+/)*)UPSTREAM\z~', (string) $record, $m) || ($size += strlen($bytes)) > 400_000) {
                continue;
            }
            preg_match_all('/^(repo|from|commit) (\S+)$/m', $bytes, $facts, PREG_SET_ORDER);
            $facts = array_column($facts, 2, 1);
            if (!isset($facts['repo'], $facts['commit']) || !preg_match('/\A[0-9a-f]{7,64}\z/', $facts['commit'])) {
                continue;
            }
            preg_match_all('/^[0-9a-f]{64} (.+)$/m', $bytes, $files);
            foreach ($files[1] as $path) {
                $from = $facts['from'] ?? '';
                $there = str_starts_with($path, 'skills/') && $from !== '' && $from !== '.' ? $from.substr($path, 6) : $path;
                $true[$m[1].$path] = ['repo' => $facts['repo'], 'commit' => $facts['commit'], 'path' => $there];
            }
        }
        return $true;
    }
}
