<?php

namespace Kanboard\Plugin\Quartermaster\Model;

use InvalidArgumentException;

/**
 * The files of one version: a list of [path, executable, size, sha256], sorted by the bytes of the path. The hash of
 * that list is the name of the version everywhere. The client computes it the same way (client/lib/tree.mjs).
 */
final class Tree
{
    public const FILE_MAX = 2_000_000;
    public const SIZE_MAX = 10_000_000;
    public const FILES_MAX = 1000;
    private const PATH_MAX = 200;
    private const DEPTH_MAX = 12;

    /** @param list<array{string, bool, int, string}> $files */
    private function __construct(public readonly array $files, public readonly string $hash, public readonly int $size)
    {
    }

    /** @param array<string, array{string, bool}> $contents path => [bytes, executable] */
    public static function of(array $contents): self
    {
        $files = [];
        foreach ($contents as $path => [$bytes, $executable]) {
            if (strlen($bytes) > self::FILE_MAX) {
                throw new InvalidArgumentException('A file is larger than 2 MB: '.self::shown((string) $path));
            }
            $files[] = [(string) $path, (bool) $executable, strlen($bytes), hash('sha256', $bytes)];
        }
        return self::fromFiles($files);
    }

    /** Checks a list that came from somewhere else. */
    public static function fromFiles(array $files): self
    {
        if ($files === []) {
            throw new InvalidArgumentException('There are no files.');
        }
        if (count($files) > self::FILES_MAX) {
            throw new InvalidArgumentException('A package can have up to 1,000 files.');
        }
        usort($files, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));
        $size = 0;
        $seen = $folders = [];
        $text = '';
        foreach ($files as [$path, $executable, $bytes, $hash]) {
            self::check($path);
            $size += $bytes;
            $name = self::fold($path, extension_loaded('intl')) ?? throw new InvalidArgumentException('Write the accents in this file name as one letter each: '.self::shown($path));
            for ($folder = $name; ($at = strrpos($folder, '/')) !== false;) {
                $folder = substr($folder, 0, $at);
                $folders[$folder] = $path;
            }
            if (isset($seen[$name])) {
                throw new InvalidArgumentException('Two names are the same file on some computers: '.self::shown($seen[$name]).' and '.self::shown($path));
            }
            $seen[$name] = $path;
            $text .= $path."\0".($executable ? 'x' : '-')."\0".$bytes."\0".$hash."\n";
        }
        foreach (array_intersect_key($seen, $folders) as $path) {
            throw new InvalidArgumentException('A file and a folder have the same name: '.self::shown($path));
        }
        if ($size > self::SIZE_MAX) {
            throw new InvalidArgumentException('A package can be up to 10 MB.');
        }
        return new self(array_values($files), hash('sha256', $text), $size);
    }

    /** Refuses a path that is not a plain relative one on every system. */
    public static function check(string $path): void
    {
        $parts = explode('/', $path);
        $plain = $path !== '' && strlen($path) <= self::PATH_MAX && count($parts) <= self::DEPTH_MAX && preg_match('//u', $path) === 1
            && preg_match('/[\x00-\x1f\x7f\\\\:*?"<>|]/', $path) === 0;
        foreach ($parts as $part) {
            $plain = $plain && $part !== '' && !in_array(substr($part, -1), ['.', ' '], true) && strtolower($part) !== '.git';
        }
        if (!$plain) {
            throw new InvalidArgumentException('This file name cannot be used: '.self::shown($path));
        }
    }

    /** What two names share when some computer keeps them as one file. Null when that cannot be told here. */
    public static function fold(string $path, bool $intl): ?string
    {
        if ($intl) {
            return (string) \Normalizer::normalize(mb_strtolower((string) \Normalizer::normalize($path, \Normalizer::FORM_C)), \Normalizer::FORM_C);
        }
        return preg_match('/\p{M}/u', $path) === 1 ? null : mb_strtolower($path);
    }

    private static function shown(string $path): string
    {
        return mb_strimwidth((string) preg_replace('/[\x00-\x1f\x7f]/', '?', mb_scrub($path, 'UTF-8')), 0, 120, '…');
    }

    /** @return array{added: list<string>, changed: list<string>, gone: list<string>} */
    public static function difference(array $old, array $new): array
    {
        $old = array_column($old, null, 0);
        $new = array_column($new, null, 0);
        $names = static fn (array $files): array => array_map(strval(...), array_keys($files));
        return [
            'added' => $names(array_diff_key($new, $old)),
            'changed' => $names(array_filter(array_intersect_key($new, $old), static fn (array $f): bool => [$f[1], $f[3]] !== [$old[$f[0]][1], $old[$f[0]][3]])),
            'gone' => $names(array_diff_key($old, $new)),
        ];
    }

    /** Every path that is not the same in both, sorted. @return list<string> */
    public static function changed(array $old, array $new): array
    {
        $paths = array_merge(...array_values(self::difference($old, $new)));
        sort($paths, SORT_STRING);
        return $paths;
    }
}
