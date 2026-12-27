<?php

namespace Kanboard\Plugin\Quartermaster\Model;

/** What changed between two sets of files, as a patch that "git apply" takes, also for files that are not text. */
final class Patch
{
    private const CONTEXT = 3;
    /** Above this many edits a block is replaced as a whole. The patch stays right, it is only less neat. */
    private const EDITS_MAX = 700;
    private const BASE85 = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz!#$%&()*+-;<=>?@^_`{|}~';

    /**
     * @param array<string, array{string, bool}> $old path => [bytes, executable]
     * @param array<string, array{string, bool}> $new
     * @param array<string, string> $names paths to write instead, for files that come from another repository
     */
    public static function between(array $old, array $new, array $names = []): string
    {
        $paths = array_map(strval(...), array_keys($old + $new));
        sort($paths, SORT_STRING);
        $text = '';
        foreach ($paths as $path) {
            $text .= self::file($names[$path] ?? $path, $old[$path] ?? null, $new[$path] ?? null);
        }
        return $text;
    }

    private static function file(string $path, ?array $old, ?array $new): string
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
            return $head."GIT binary patch\n".self::literal($b).self::literal($a);
        }
        $tab = str_contains($path, ' ') ? "\t" : '';
        return $head.'--- '.($old === null ? '/dev/null' : "a/$path$tab")."\n+++ ".($new === null ? '/dev/null' : "b/$path$tab")."\n".self::hunks($a, $b);
    }

    public static function isText(string $bytes): bool
    {
        return !str_contains($bytes, "\0") && preg_match('//u', $bytes) === 1;
    }

    /** The changed parts with three lines around them. */
    public static function hunks(string $a, string $b): string
    {
        $a = self::lines($a);
        $b = self::lines($b);
        $edits = self::edits($a, $b);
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
            $range = static fn (int $start, int $count): string => ($count === 0 ? $start : $start + 1).($count === 1 ? '' : ','.$count);
            $text .= '@@ -'.$range($x, $counts['-']).' +'.$range($y, $counts['+'])." @@\n".$body;
            $i = $to;
        }
        return $text;
    }

    /** @return list<string> lines with their line ends */
    private static function lines(string $text): array
    {
        return $text === '' ? [] : preg_split('/(?<=\n)(?!\z)/', $text);
    }

    /** @return list<array{string, int, int}> kind and the place in each file */
    private static function edits(array $a, array $b): array
    {
        [$n, $m] = [count($a), count($b)];
        for ($start = 0; $start < min($n, $m) && $a[$start] === $b[$start]; $start++);
        for ($end = 0; $end < min($n, $m) - $start && $a[$n - 1 - $end] === $b[$m - 1 - $end]; $end++);
        $edits = [];
        for ($i = 0; $i < $start; $i++) {
            $edits[] = [' ', $i, $i];
        }
        array_push($edits, ...self::middle($a, $b, $start, $n - $end, $m - $end));
        for ($i = $end; $i > 0; $i--) {
            $edits[] = [' ', $n - $i, $m - $i];
        }
        return $edits;
    }

    /** Myers' shortest edit script for the part between $start and the two ends. */
    private static function middle(array $a, array $b, int $start, int $endA, int $endB): array
    {
        [$n, $m] = [$endA - $start, $endB - $start];
        $trace = [];
        $v = [1 => 0];
        $found = -1;
        for ($d = 0; $d <= min($n + $m, self::EDITS_MAX) && $found < 0; $d++) {
            $trace[] = $v;
            for ($k = -$d; $k <= $d; $k += 2) {
                $x = $k === -$d || ($k !== $d && $v[$k - 1] < $v[$k + 1]) ? $v[$k + 1] : $v[$k - 1] + 1;
                $y = $x - $k;
                while ($x < $n && $y < $m && $a[$start + $x] === $b[$start + $y]) {
                    $x++;
                    $y++;
                }
                $v[$k] = $x;
                if ($x >= $n && $y >= $m) {
                    $found = $d;
                    break;
                }
            }
        }
        $edits = [];
        if ($found < 0) {
            for ($i = 0; $i < $n; $i++) {
                $edits[] = ['-', $start + $i, $start];
            }
            for ($i = 0; $i < $m; $i++) {
                $edits[] = ['+', $endA, $start + $i];
            }
            return $edits;
        }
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

    private static function literal(string $bytes): string
    {
        $text = 'literal '.strlen($bytes)."\n";
        foreach (str_split((string) gzcompress($bytes, 9), 52) as $part) {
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
