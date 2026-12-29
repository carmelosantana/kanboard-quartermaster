<?php

namespace Kanboard\Plugin\Quartermaster\Test;

use Kanboard\Plugin\Quartermaster\Model\Patch;
use PHPUnit\Framework\TestCase;

/** Every patch is given to the real git, which has to turn the old files into the new ones. */
final class PatchTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        exec('git --version 2>/dev/null', $_, $code);
        if ($code !== 0) {
            $this->markTestSkipped('git is not here.');
        }
        $this->dir = sys_get_temp_dir().'/qm-patch-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        isset($this->dir) && exec('rm -rf '.escapeshellarg($this->dir));
    }

    private function applied(array $old, array $new): array
    {
        exec('rm -rf '.escapeshellarg($this->dir).'/r && mkdir '.escapeshellarg($this->dir).'/r');
        $root = $this->dir.'/r';
        foreach ($old as $path => [$bytes, $x]) {
            @mkdir(dirname("$root/$path"), 0755, true);
            file_put_contents("$root/$path", $bytes);
            chmod("$root/$path", $x ? 0755 : 0644);
        }
        file_put_contents($this->dir.'/p', (new Patch())->between($old, $new));
        exec('cd '.escapeshellarg($root).' && GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_SYSTEM=/dev/null git init -q . && git apply '.escapeshellarg($this->dir.'/p').' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out)."\n".mb_scrub((string) file_get_contents($this->dir.'/p')));
        $have = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = substr($file->getPathname(), strlen($root) + 1);
            if (!str_starts_with($path, '.git/')) {
                $have[$path] = [(string) file_get_contents($file->getPathname()), is_executable($file->getPathname())];
            }
        }
        ksort($have);
        return $have;
    }

    public function testGitTurnsTheOldFilesIntoTheNewOnes(): void
    {
        $lines = implode("\n", range(1, 60))."\n";
        $old = ['a.md' => [$lines, false], 'gone.md' => ["x\ny\n", false], 'gone.bin' => ["\0gone", false], 'mode.sh' => ["echo\n", false], 'end.md' => ["a\nb", false], 'empty' => ['', false], 'with space é.md' => ["1\n2\n", false], 'bin.dat' => [random_bytes(300)."\0", false], 'same' => ["s\n", true]];
        $new = ['a.md' => [str_replace(["\n5\n", "\n40\n", "\n41\n"], ["\nfive\nand\n", "\n", "\n41!\n"], $lines), false], 'mode.sh' => ["echo\n", true], 'end.md' => ["a\nb\n", false], 'empty' => ["now\n", false], 'with space é.md' => ["1\nzwei\n", false], 'bin.dat' => [random_bytes(500)."\0", true],
            'deep/new.md' => ["n\n", false], 'deep/run' => ["#!/bin/sh\n", true], 'new.bin' => ["\0\1\2", false], 'new-empty' => ['', false], 'same' => ["s\n", true]];
        ksort($new);
        $this->assertSame($new, $this->applied($old, $new));
        ksort($old);
        $this->assertSame($old, $this->applied($new, $old), 'and back');
    }

    public function testManyRandomEditsHoldToo(): void
    {
        mt_srand(7);
        for ($i = 0; $i < 25; $i++) {
            $a = array_map(static fn (): string => (string) mt_rand(0, 9), range(1, mt_rand(1, 80)));
            $b = $a;
            for ($j = 0; $j < mt_rand(1, 15); $j++) {
                array_splice($b, mt_rand(0, count($b)), mt_rand(0, 3), array_map(static fn (): string => (string) mt_rand(0, 9), range(1, mt_rand(1, 3))));
            }
            $new = ['f' => [implode("\n", $b).(mt_rand(0, 1) ? "\n" : ''), false]];
            $old = ['f' => [implode("\n", $a).(mt_rand(0, 1) ? "\n" : ''), false]];
            $old['f'] === $new['f'] || $this->assertSame($new, $this->applied($old, $new));
        }
    }

    public function testAVeryDifferentLargeFileStaysQuick(): void
    {
        $a = implode("\n", array_map(static fn (int $i): string => "a$i", range(1, 20000)))."\n";
        $b = implode("\n", array_map(static fn (int $i): string => "b$i", range(1, 20000)))."\n";
        $start = microtime(true);
        $this->assertSame(['f' => [$b, false]], $this->applied(['f' => [$a, false]], ['f' => [$b, false]]));
        $this->assertLessThan(3, microtime(true) - $start);
    }

    /** Lines cost far more memory than bytes, and comparing costs far more time. Both have an end, and the patch stays right. */
    public function testManyLinesTakeLittleMemoryAndTime(): void
    {
        $a = str_repeat("\n", 400_000);
        $far = implode('', array_map(static fn (int $i): string => ($i * 7919 % 9973)."\n", range(1, 30_000)));
        $near = "first\n".substr($far, 0, 90_000)."middle\n".substr($far, 90_000);
        foreach ([['', $a], [$a, ''], [$a, str_repeat("x\n", 400_000)], [$a.'end', 'start'.$a], [$far, strrev($far)], [$far, $near], ["a\n".$far."b", "a\n".strrev($far)."b"]] as $i => [$old, $new]) {
            gc_collect_cycles();
            $before = memory_get_usage();
            memory_reset_peak_usage();
            $from = hrtime(true);
            $hunks = (new Patch())->hunks($old, $new);
            $this->assertLessThan(25, (memory_get_peak_usage() - $before) / 1e6, "MB, $i");
            $this->assertLessThan(2, (hrtime(true) - $from) / 1e9, "seconds, $i");
            $this->assertNotNull($hunks);
            $this->assertSame(sha1($new), sha1($this->applied(['f' => [$old, false]], ['f' => [$new, false]])['f'][0] ?? ''), (string) $i); // a difference of so many lines takes minutes to show
        }
    }

    /** One comparison of a whole package has one end, however many files are in it. */
    public function testTheWorkForManyFilesHasAnEnd(): void
    {
        $old = $new = [];
        mt_srand(3);
        for ($i = 0; $i < 60; $i++) {
            $lines = array_map(static fn (): string => (string) mt_rand(0, 40), range(1, 5000));
            $old["f$i"] = [implode("\n", $lines), false];
            shuffle($lines);
            $new["f$i"] = [implode("\n", $lines), false];
        }
        $sorted = static function (array $files): array {
            ksort($files);
            return $files;
        };
        $from = hrtime(true);
        $this->assertNotNull((new Patch())->between($old, $new));
        $this->assertLessThan(3, (hrtime(true) - $from) / 1e9);
        $this->assertNull((new Patch(room: 10_000))->between($old, $new), 'no half patch');
        $this->assertSame(sha1(serialize($sorted($new))), sha1(serialize($this->applied($old, $new))));
    }

    public function testTwoAddedLinesAreTwoAddedLines(): void
    {
        $changes = static fn (string $text): array => array_values(array_filter(explode("\n", $text), static fn (string $l): bool => $l !== '' && in_array($l[0], ['+', '-'], true)));
        foreach ([60, 5000] as $length) {
            $old = implode("\n", range(1, $length))."\n";
            $this->assertSame(['+first', '+second'], $changes((new Patch())->hunks($old, str_replace("\n30\n", "\n30\nfirst\nsecond\n", $old))), "$length lines");
        }
        $this->assertSame(['-2', '+two', '+six'], $changes((new Patch())->hunks("1\n2\n3\n4\n5\n", "1\ntwo\n3\n4\n5\nsix\n")));
    }
}
