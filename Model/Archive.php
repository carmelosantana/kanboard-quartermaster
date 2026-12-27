<?php

namespace Kanboard\Plugin\Quartermaster\Model;

use InvalidArgumentException;
use ZipArchive;

/**
 * Reads .zip and .tar.gz files without ever writing what is in them to the disk. Only plain files count. A link, a
 * device, or a path that leaves the folder is refused by name, and so is anything that grows too large.
 */
final class Archive
{
    private const ENTRIES_MAX = 20_000;
    /** Bytes that may come out of one archive, also of files nobody asked for. */
    private const OUT_MAX = 150_000_000;
    private const KEPT_MAX = 30_000_000;

    /**
     * The files of a .zip somebody uploaded.
     *
     * @return array<string, array{string, bool}> path => [bytes, executable]
     */
    public static function zip(string $file): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw new InvalidArgumentException('This Kanboard cannot open zip files. Send the files themselves.');
        }
        $zip = new ZipArchive();
        if ($zip->open($file, ZipArchive::RDONLY) !== true) {
            throw new InvalidArgumentException('This is not a zip file, or it is damaged.');
        }
        try {
            if ($zip->numFiles > Tree::FILES_MAX * 3) {
                throw new InvalidArgumentException('There are too many files in this archive.');
            }
            $contents = [];
            $size = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i, ZipArchive::FL_ENC_RAW);
                $path = (string) ($stat['name'] ?? '');
                $mode = $zip->getExternalAttributesIndex($i, $system, $attributes) && $system === ZipArchive::OPSYS_UNIX ? $attributes >> 16 : 0;
                if (($mode & 0170000) === 0120000) {
                    throw new InvalidArgumentException('This archive holds a link, so it is refused: '.self::shown($path));
                }
                if (str_ends_with($path, '/')) {
                    self::path(rtrim($path, '/'));
                    continue;
                }
                self::path($path);
                if (Shape::litter($path)) {
                    continue;
                }
                if (($stat['encryption_method'] ?? 0) !== 0) {
                    throw new InvalidArgumentException('This archive has a password.');
                }
                $size += (int) $stat['size'];
                if ((int) $stat['size'] > Tree::FILE_MAX || $size > Tree::SIZE_MAX || count($contents) >= Tree::FILES_MAX) {
                    throw new InvalidArgumentException('A package can have up to 1,000 files of up to 2 MB, and 10 MB in all.');
                }
                $stream = $zip->getStreamIndex($i);
                // The size in the list can lie, so no more than that is read.
                $bytes = $stream === false ? false : stream_get_contents($stream, (int) $stat['size'] + 1);
                if (!is_string($bytes) || strlen($bytes) !== (int) $stat['size']) {
                    throw new InvalidArgumentException('This archive is damaged at '.self::shown($path));
                }
                if (isset($contents[$path])) {
                    throw new InvalidArgumentException('A file is there twice: '.self::shown($path));
                }
                $contents[$path] = [$bytes, ($mode & 0100) !== 0];
            }
            return $contents;
        } finally {
            $zip->close();
        }
    }

    /**
     * Walks through a .tar.gz of a repository, without the folder GitHub puts around everything.
     *
     * @param callable(string $path, int $size): bool $wants answers whether the contents of a file are needed
     * @return array{files: array<string, array{string, bool}>, paths: array<string, int>, links: list<string>, comment: string}
     */
    public static function tar(string $file, callable $wants): array
    {
        $in = gzopen($file, 'rb');
        if ($in === false) {
            throw new InvalidArgumentException('This archive cannot be read.');
        }
        try {
            $files = $paths = $links = $next = [];
            $comment = '';
            $out = $kept = 0;
            for ($n = 0;; $n++) {
                $head = self::take($in, 512);
                if ($head === str_repeat("\0", 512)) {
                    break;
                }
                if ($n > self::ENTRIES_MAX) {
                    throw new InvalidArgumentException('There are too many files in this repository. Name a folder of it.');
                }
                $sum = array_sum(unpack('C*', substr_replace($head, '        ', 148, 8)));
                if ((int) octdec(trim(substr($head, 148, 8), " \0")) !== $sum) {
                    throw new InvalidArgumentException('This archive is damaged.');
                }
                $type = $head[156];
                $size = isset($next['size']) ? (int) $next['size'] : (int) octdec(trim(substr($head, 124, 12), " \0"));
                $out += $size;
                if ($size < 0 || $out > self::OUT_MAX) {
                    throw new InvalidArgumentException('This repository is too large. Name a folder of it, or push it from a checkout.');
                }
                $blocks = (int) (ceil($size / 512) * 512);
                if (in_array($type, ['x', 'g', 'L'], true)) {
                    if ($size > 65536) {
                        throw new InvalidArgumentException('This archive is damaged.');
                    }
                    $text = substr(self::take($in, $blocks), 0, $size);
                    if ($type === 'L') {
                        $next['path'] = rtrim($text, "\0");
                    } else {
                        $facts = self::pax($text);
                        $type === 'g' ? $comment = $facts['comment'] ?? $comment : $next = $facts + $next;
                    }
                    continue;
                }
                $prefix = rtrim(substr($head, 345, 155), "\0");
                $path = $next['path'] ?? ($prefix === '' || !str_starts_with(substr($head, 257, 6), 'ustar') ? '' : $prefix.'/').rtrim(substr($head, 0, 100), "\0");
                $next = [];
                self::path(rtrim($path, '/'));
                $path = explode('/', $path, 2)[1] ?? '';
                if ($type === '5' || $path === '') {
                    self::skip($in, $blocks);
                    continue;
                }
                if ($type !== '0' && $type !== "\0") {
                    $links[] = $path;
                    self::skip($in, $blocks);
                    continue;
                }
                if (isset($paths[$path])) {
                    throw new InvalidArgumentException('A file is there twice: '.self::shown($path));
                }
                $paths[$path] = $size;
                if (!$wants($path, $size)) {
                    self::skip($in, $blocks);
                    continue;
                }
                $kept += $size;
                if ($size > Tree::FILE_MAX || $kept > self::KEPT_MAX) {
                    throw new InvalidArgumentException($size > Tree::FILE_MAX ? 'A file is larger than 2 MB: '.self::shown($path) : 'These packages are too large to read at once. Name a folder.');
                }
                $files[$path] = [substr(self::take($in, $blocks), 0, $size), ((int) octdec(trim(substr($head, 100, 8), " \0")) & 0100) !== 0];
            }
            return ['files' => $files, 'paths' => $paths, 'links' => $links, 'comment' => $comment];
        } finally {
            gzclose($in);
        }
    }

    /** @param resource $in */
    private static function take($in, int $length): string
    {
        $bytes = '';
        while (strlen($bytes) < $length) {
            $more = gzread($in, min(1 << 16, $length - strlen($bytes)));
            if ($more === false || $more === '') {
                throw new InvalidArgumentException('This archive is cut off or damaged.');
            }
            $bytes .= $more;
        }
        return $bytes;
    }

    /** @param resource $in */
    private static function skip($in, int $length): void
    {
        for (; $length > 0; $length -= 1 << 16) {
            self::take($in, min(1 << 16, $length));
        }
    }

    /** @return array<string, string> */
    private static function pax(string $text): array
    {
        $facts = [];
        for ($at = 0; $at < strlen($text);) {
            if (!preg_match('/\G(\d{1,6}) ([^=\n]+)=/', $text, $m, 0, $at) || (int) $m[1] <= strlen($m[0])) {
                break;
            }
            $facts[$m[2]] = substr($text, $at + strlen($m[0]), (int) $m[1] - strlen($m[0]) - 1);
            $at += (int) $m[1];
        }
        return $facts;
    }

    private static function path(string $path): void
    {
        if ($path === '' || $path[0] === '/' || preg_match('~(?:^|/)\.\.?(?:/|$)|\\\\|\0|^[A-Za-z]:~', $path) === 1) {
            throw new InvalidArgumentException('This archive names a path outside its own folder, so it is refused: '.self::shown($path));
        }
    }

    private static function shown(string $path): string
    {
        return mb_strimwidth((string) preg_replace('/[\x00-\x1f\x7f]/', '?', mb_scrub($path, 'UTF-8')), 0, 120, '…');
    }
}
