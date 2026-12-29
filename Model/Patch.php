<?php

namespace Kanboard\Plugin\Quartermaster\Model;

/**
 * What changed between two sets of files, as a patch that "git apply" takes, also for files that are not text.
 *
 * One of these is made for each comparison. All files in it share its room and its work, so that a package made to be
 * slow or to fill the memory costs no more than any other. When the work is used up, changed parts are replaced as a
 * whole: the patch stays right, it is only less neat. When the room is used up, there is no patch.
 */
final class Patch
{
    private const CONTEXT = 3;
    private const EDITS_MAX = 700;
    /** A list of lines takes far more memory than the text. */
    private const LINES_MAX = 20_000;
    private const BASE85 = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz!#$%&()*+-;<=>?@^_`{|}~';

    /**
     * @param int $room bytes of patches in all
     * @param int $work steps to find the smallest changes, in all
     */
    public function __construct(private int $room = 5_000_000, private int $work = 6_000_000)
    {
    }

    /**
     * The patch, or null when it is longer than there is room for.
     *
     * @param array<string, array{string, bool}> $old path => [bytes, executable]
     * @param array<string, array{string, bool}> $new
     * @param array<string, string> $names paths to write instead, for files that come from another repository
     */
    public function between(array $old, array $new, array $names = []): ?string
    {
        $paths = array_map(strval(...), array_keys($old + $new));
        sort($paths, SORT_STRING);
        $text = '';
        foreach ($paths as $path) {
            $file = $this->file($names[$path] ?? $path, $old[$path] ?? null, $new[$path] ?? null);
            if ($file === null) {
                return null;
            }
            $text .= $file;
        }
        return $text;
    }

    private function file(string $path, ?array $old, ?array $new): ?string
    {
        if ($old === $new) {
            return '';
        }
        $mode = static fn (array $file): string => $file[1] ? '100755' : '100644';
        $sha = static fn (?array $file): string => $file === null ? str_repeat('0', 40) : sha1('blob '.strlen($file[0])."\0".$file[0]);
        $head = "diff --git a/$path b/$path\n";
        $same = $old !== null && $new !== null && $old[1] === $new[1];
        if ($old === null) {
            $head .= 'new file mode '.$mode($new)."\n";
        } elseif ($new === null) {
            $head .= 'deleted file mode '.$mode($old)."\n";
        } elseif (!$same) {
            $head .= 'old mode '.$mode($old)."\nnew mode ".$mode($new)."\n";
        }
        [$a, $b] = [$old[0] ?? '', $new[0] ?? ''];
        if ($a === $b) {
            return $head.($old === null || $new === null ? 'index '.$sha($old).'..'.$sha($new)."\n" : '');
        }
        $head .= 'index '.$sha($old).'..'.$sha($new).($same ? ' '.$mode($new) : '')."\n";
        if (!self::isText($a) || !self::isText($b)) {
            [$there, $back] = [$this->literal($b), $this->literal($a)];
            return $there === null || $back === null ? null : $head."GIT binary patch\n".$there.$back;
        }
        $tab = str_contains($path, ' ') ? "\t" : '';
        $hunks = $this->hunks($a, $b);
        return $hunks === null ? null : $head.'--- '.($old === null ? '/dev/null' : "a/$path$tab")."\n+++ ".($new === null ? '/dev/null' : "b/$path$tab")."\n".$hunks;
    }

    public static function isText(string $bytes): bool
    {
        return !str_contains($bytes, "\0") && preg_match('//u', $bytes) === 1;
    }

    /** The changed parts with three lines around them, or null when there is no room for them. */
    public function hunks(string $a, string $b): ?string
    {
        if ($a === $b) {
            return '';
        }
        // What is the same at both ends is left out first, on the bytes, so that only the part between becomes a list.
        $same = strspn($a ^ $b, "\0");
        $first = $start = $same === 0 ? 0 : (int) strrpos("\n".$a, "\n", $same - strlen($a) - 1);
        for ($i = 0; $i < self::CONTEXT && $start > 0; $i++) {
            $start = $start < 2 ? 0 : (int) strrpos("\n".$a, "\n", $start - 2 - strlen($a));
        }
        $most = min(strlen($a), strlen($b)) - $first;
        $tail = $most === 0 ? 0 : strspn(strrev(substr($a, -$most)) ^ strrev(substr($b, -$most)), "\0");
        $lastA = strlen($a) - $tail;
        $longer = strlen($b) - strlen($a);
        if (($lastA > 0 && $a[$lastA - 1] !== "\n") || ($lastA + $longer > 0 && $b[$lastA + $longer - 1] !== "\n")) {
            $lastA = self::nextLine($a, $lastA);
        }
        for ($i = 0, $endA = $lastA; $i < self::CONTEXT; $i++) {
            $endA = self::nextLine($a, $endA);
        }
        $at = substr_count($a, "\n", 0, $start);
        [$oldPart, $newPart] = [substr($a, $first, $lastA - $first), substr($b, $first, $lastA + $longer - $first)];
        if (strlen($oldPart) + strlen($newPart) > $this->room) {
            return null;
        }
        $edits = substr_count($oldPart, "\n") + substr_count($newPart, "\n") > self::LINES_MAX ? null : $this->neat(substr($a, $start, $endA - $start), substr($b, $start, $endA + $longer - $start), $at);
        $text = $edits ?? self::whole(substr($a, $start, $first - $start), $oldPart, $newPart, substr($a, $lastA, $endA - $lastA), $at);
        $this->room -= strlen($text);
        return $this->room < 0 ? null : $text;
    }

    /** Where the line after this one begins, or the end of the text. */
    private static function nextLine(string $text, int $at): int
    {
        $end = $at >= strlen($text) ? false : strpos($text, "\n", $at);
        return $end === false ? strlen($text) : $end + 1;
    }

    /** One changed part for everything between the lines before and after it. It needs no list of lines. */
    private static function whole(string $before, string $old, string $new, string $after, int $at): string
    {
        $count = static fn (string $text): int => substr_count($text, "\n") + ($text === '' || str_ends_with($text, "\n") ? 0 : 1);
        $lines = static function (string $sign, string $text): string {
            $full = str_ends_with($text, "\n");
            return $text === '' ? '' : $sign.str_replace("\n", "\n".$sign, $full ? substr($text, 0, -1) : $text)."\n".($full ? '' : "\\ No newline at end of file\n");
        };
        $around = $count($before) + $count($after);
        return self::head($at, $around + $count($old), $at, $around + $count($new)).$lines(' ', $before).$lines('-', $old).$lines('+', $new).$lines(' ', $after);
    }

    private static function head(int $x, int $old, int $y, int $new): string
    {
        $range = static fn (int $start, int $count): string => ($count === 0 ? $start : $start + 1).($count === 1 ? '' : ','.$count);
        return '@@ -'.$range($x, $old).' +'.$range($y, $new)." @@\n";
    }

    /** The smallest changes, or null when there are too many of them. $at counts the lines before the text. */
    private function neat(string $a, string $b, int $at): ?string
    {
        $a = self::lines($a);
        $b = self::lines($b);
        $edits = $this->edits($a, $b);
        if ($edits === null) {
            return null;
        }
        $text = '';
        for ($i = 0, $n = count($edits); $i < $n;) {
            if ($edits[$i][0] === ' ') {
                $i++;
                continue;
            }
            $from = max(0, $i - self::CONTEXT);
            for ($to = $i, $calm = 0; $to < $n && $calm <= 2 * self::CONTEXT; $to++) {
                $calm = $edits[$to][0] === ' ' ? $calm + 1 : 0;
            }
            $to = min($n, $to - max(0, $calm - self::CONTEXT));
            [$x, $y] = [$edits[$from][1], $edits[$from][2]];
            $body = '';
            $counts = ['-' => 0, '+' => 0];
            for ($j = $from; $j < $to; $j++) {
                [$kind, $p, $q] = $edits[$j];
                $line = $kind === '+' ? $b[$q] : $a[$p];
                $counts['-'] += $kind !== '+' ? 1 : 0;
                $counts['+'] += $kind !== '-' ? 1 : 0;
                $body .= $kind.$line.(str_ends_with($line, "\n") ? '' : "\n\\ No newline at end of file\n");
            }
            $text .= self::head($at + $x, $counts['-'], $at + $y, $counts['+']).$body;
            $i = $to;
        }
        return $text;
    }

    /** @return list<string> lines with their line ends */
    private static function lines(string $text): array
    {
        return $text === '' ? [] : preg_split('/(?<=\n)(?!\z)/', $text);
    }

    /** @return ?list<array{string, int, int}> kind and the place in each file */
    private function edits(array $a, array $b): ?array
    {
        [$n, $m] = [count($a), count($b)];
        for ($start = 0; $start < min($n, $m) && $a[$start] === $b[$start]; $start++);
        for ($end = 0; $end < min($n, $m) - $start && $a[$n - 1 - $end] === $b[$m - 1 - $end]; $end++);
        $middle = $this->middle($a, $b, $start, $n - $end, $m - $end);
        if ($middle === null) {
            return null;
        }
        $edits = [];
        for ($i = 0; $i < $start; $i++) {
            $edits[] = [' ', $i, $i];
        }
        array_push($edits, ...$middle);
        for ($i = $end; $i > 0; $i--) {
            $edits[] = [' ', $n - $i, $m - $i];
        }
        return $edits;
    }

    /** Myers' shortest edit script for the part between $start and the two ends, or null when it takes too long to find. */
    private function middle(array $a, array $b, int $start, int $endA, int $endB): ?array
    {
        [$n, $m] = [$endA - $start, $endB - $start];
        $trace = [];
        $v = [1 => 0];
        $found = -1;
        for ($d = 0; $d <= min($n + $m, self::EDITS_MAX) && $found < 0; $d++) {
            if ($this->work <= 0) {
                return null;
            }
            $this->work -= $d + 1;
            $trace[] = $v;
            for ($k = -$d; $k <= $d; $k += 2) {
                $x = $k === -$d || ($k !== $d && $v[$k - 1] < $v[$k + 1]) ? $v[$k + 1] : $v[$k - 1] + 1;
                $y = $x - $k;
                $was = $x;
                while ($x < $n && $y < $m && $a[$start + $x] === $b[$start + $y]) {
                    $x++;
                    $y++;
                }
                $this->work -= $x - $was;
                $v[$k] = $x;
                if ($x >= $n && $y >= $m) {
                    $found = $d;
                    break;
                }
            }
        }
        if ($found < 0) {
            return null;
        }
        $edits = [];
        [$x, $y] = [$n, $m];
        for ($d = $found; $d >= 0; $d--) {
            $v = $trace[$d];
            $k = $x - $y;
            $before = $k === -$d || ($k !== $d && $v[$k - 1] < $v[$k + 1]) ? $k + 1 : $k - 1;
            $fromX = $v[$before];
            $fromY = $fromX - $before;
            while ($x > $fromX && $y > $fromY && $x > 0 && $y > 0) {
                $edits[] = [' ', $start + --$x, $start + --$y];
            }
            if ($d > 0) {
                if ($x === $fromX) {
                    $edits[] = ['+', $start + $x, $start + --$y];
                } else {
                    $edits[] = ['-', $start + --$x, $start + $y];
                }
            }
        }
        return array_reverse($edits);
    }

    private function literal(string $bytes): ?string
    {
        $packed = (string) gzcompress($bytes, 9);
        $this->room -= (int) (strlen($packed) * 1.3);
        if ($this->room < 0) {
            return null;
        }
        $text = 'literal '.strlen($bytes)."\n";
        foreach (str_split($packed, 52) as $part) {
            $length = strlen($part);
            $text .= chr($length <= 26 ? 64 + $length : 70 + $length);
            foreach (str_split($part, 4) as $four) {
                $number = unpack('N', str_pad($four, 4, "\0"))[1];
                $five = '';
                for ($i = 0; $i < 5; $i++) {
                    $five = self::BASE85[$number % 85].$five;
                    $number = intdiv($number, 85);
                }
                $text .= $five;
            }
            $text .= "\n";
        }
        return $text."\n";
    }
}
