<?php

namespace Kanboard\Plugin\Quartermaster\Model;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;

/** Reads what a caller sent. A wrong value gets one plain sentence. */
final class Input
{
    /** An id that has to exist. A wrong one gets the same answer as one that is not there. */
    public static function id(mixed $value): int
    {
        return self::whole($value, 1) ?? throw new AccessDeniedException();
    }

    public static function number(mixed $value, string $name, int $least = 0, int $most = 2147483647): int
    {
        $number = self::whole($value, $least);
        return $number !== null && $number <= $most ? $number : throw new InvalidArgumentException("$name must be a whole number".($most < 2147483647 ? " from $least to $most" : " of at least $least").'.');
    }

    private static function whole(mixed $value, int $least): ?int
    {
        $value = is_string($value) && preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', $value) === 1 ? (int) $value : $value;
        return is_int($value) && $value >= $least && $value <= 2147483647 ? $value : null;
    }

    public static function text(mixed $value, string $name, int $most): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $most || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value) === 1) {
            throw new InvalidArgumentException("$name must be text of up to $most characters.");
        }
        return trim($value);
    }

    public static function yes(mixed $value, string $name): bool
    {
        return match (true) {
            is_bool($value) => $value,
            in_array($value, [0, 1, '0', '1'], true) => (bool) (int) $value,
            default => throw new InvalidArgumentException("$name must be true or false."),
        };
    }

    /**
     * Files in either form: a map from path to text (null for "leave it out"), or a list of {path, content |
     * content_base64, executable}.
     *
     * @return array<string, array{string, ?bool}> path => [bytes, executable or null when not said]
     */
    public static function files(mixed $files): array
    {
        if (!is_array($files)) {
            throw new InvalidArgumentException('files must be a map from path to text, or a list of objects with path and content.');
        }
        if (count($files) > Tree::FILES_MAX) {
            throw new InvalidArgumentException('A package can have up to 1,000 files.');
        }
        $contents = [];
        $list = array_is_list($files);
        $total = 0;
        foreach ($files as $key => $file) {
            $path = $list ? ($file['path'] ?? null) : (string) $key;
            $executable = $list && isset($file['executable']) ? self::yes($file['executable'], 'executable') : null;
            $text = $list ? ($file['content'] ?? null) : $file;
            if ($list && is_array($file) && isset($file['content_base64'])) {
                $text = is_string($file['content_base64']) ? self::base64($file['content_base64'], Tree::FILE_MAX) ?? throw new InvalidArgumentException('A file is larger than 2 MB: '.Packages::cut(is_string($path) ? $path : '', 120)) : null;
            }
            if (!is_string($path) || !is_string($text)) {
                throw new InvalidArgumentException('Each file needs a path and its content as text or base64.');
            }
            Tree::check($path);
            if (isset($contents[$path])) {
                throw new InvalidArgumentException('A file is there twice: '.$path);
            }
            $total += strlen($text);
            if (strlen($text) > Tree::FILE_MAX || $total > Tree::SIZE_MAX) {
                throw new InvalidArgumentException(strlen($text) > Tree::FILE_MAX ? 'A file is larger than 2 MB: '.$path : 'A package can be up to 10 MB.');
            }
            $contents[$path] = [$text, $executable];
        }
        return $contents;
    }

    /** The bytes, false when it is no base64, or null when it is too much to unpack for that many bytes. Mail programs break its lines, hence the room. */
    public static function base64(string $text, int $most): string|false|null
    {
        return strlen($text) > (int) ($most * 1.4) + 16 ? null : base64_decode($text, true);
    }

    /**
     * What the editor or a computer sends as JSON, or null when it is none. A list of very small things takes fifty times
     * the memory of its text. So objects, lists and entries are counted in the text first, and $says is said when there
     * are more than $most.
     */
    public static function json(string $text, int $most, string $says): ?array
    {
        $end = strlen($text);
        for ($at = $things = 0; ($at += strcspn($text, '"{[,', $at)) < $end; $at++) {
            if ($text[$at] !== '"') {
                if (++$things > $most) {
                    throw new InvalidArgumentException($says);
                }
                continue;
            }
            for ($at++; ($at += strcspn($text, '"\\', $at)) < $end && $text[$at] === '\\'; $at += 2);
        }
        $value = json_decode($text, true, 32);
        return is_array($value) ? $value : null;
    }

    /** A browser sends a text with CRLF or LF, whatever the file had. Files keep the kind of line they had. */
    public static function lines(string $text, string $like = ''): string
    {
        if (strlen($text) > 2 * Tree::FILE_MAX) {
            throw new InvalidArgumentException('A file is larger than 2 MB.'); // also when every other byte is half a line end
        }
        $text = str_replace("\r\n", "\n", $text);
        return str_contains($like, "\r\n") ? str_replace("\n", "\r\n", $text) : $text;
    }

    /** @return list<string> */
    public static function paths(mixed $paths): array
    {
        if (!is_array($paths) || count($paths) > Tree::FILES_MAX || array_filter($paths, static fn (mixed $p): bool => !is_string($p)) !== []) {
            throw new InvalidArgumentException('leave_out must be a list of paths.');
        }
        return array_values($paths);
    }
}
