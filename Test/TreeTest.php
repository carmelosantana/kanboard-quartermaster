<?php

namespace Kanboard\Plugin\Quartermaster\Test;

use InvalidArgumentException;
use Kanboard\Plugin\Quartermaster\Model\Risks;
use Kanboard\Plugin\Quartermaster\Model\Shape;
use Kanboard\Plugin\Quartermaster\Model\Tree;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TreeTest extends TestCase
{
    public function testATreeIsASortedListAndItsHashIsTheHashOfThatList(): void
    {
        $tree = Tree::of(['b.md' => ['two', false], 'a/x.sh' => ["#!/bin/sh\n", true], 'Z.md' => ['', false]]);
        $this->assertSame(['Z.md', 'a/x.sh', 'b.md'], array_column($tree->files, 0));
        $line = fn (string $path, string $flag, string $bytes): string => $path."\0".$flag."\0".strlen($bytes)."\0".hash('sha256', $bytes)."\n";
        $this->assertSame(hash('sha256', $line('Z.md', '-', '').$line('a/x.sh', 'x', "#!/bin/sh\n").$line('b.md', '-', 'two')), $tree->hash);
        $this->assertSame(13, $tree->size);
        $this->assertSame($tree->hash, Tree::of(['Z.md' => ['', false], 'b.md' => ['two', false], 'a/x.sh' => ["#!/bin/sh\n", true]])->hash);
        $this->assertNotSame($tree->hash, Tree::of(['Z.md' => ['', false], 'b.md' => ['two', false], 'a/x.sh' => ["#!/bin/sh\n", false]])->hash, 'the executable bit counts');
    }

    /** The client computes the same number. Test/client/base.test.mjs holds the same tree and hash. */
    public function testTheHashTheClientComputesToo(): void
    {
        $tree = Tree::of(['skills/é/SKILL.md' => ["---\nname: é\n---\n", false], 'skills/zz/run' => ["#!/bin/sh\necho hi\n", true], 'README.md' => ["hi\n", false], "skills/\u{1F600}.md" => ['x', false], "skills/\u{FFE0}.md" => ['y', false]]);
        $this->assertSame(trim((string) file_get_contents(__DIR__.'/fixtures/tree.hash')), $tree->hash);
    }

    public static function badPaths(): array
    {
        return array_map(static fn (string $p): array => [$p], ['', '/etc/passwd', '../x', 'a/../b', 'a/./b', 'a//b', 'a/', 'a\\b', "a\0b", "a\nb", 'C:x', '.git/config', 'a/.git/hooks/x', 'a/.GIT/x', "\xff", str_repeat('a', 256), str_repeat('a/', 20).'b', 'a./b', 'a /b', 'a/b ']);
    }

    #[DataProvider('badPaths')]
    public function testAPathThatCouldLeaveTheFolderIsRefused(string $path): void
    {
        $this->expectException(InvalidArgumentException::class);
        Tree::of([$path => ['x', false]]);
    }

    public function testNamesThatAreOneFileOnAnotherComputerAreRefused(): void
    {
        foreach ([['a/README.md', 'a/readme.md'], ['a', 'a/b'], ['A/b', 'a'], ["caf\u{e9}.md", "cafe\u{301}.md"], ["caf\u{c9}.md", "cafe\u{301}.md"], ["\u{212a}.md", 'k.md']] as [$one, $two]) {
            try {
                Tree::of([$one => ['1', false], $two => ['2', false]]);
                $this->fail("$one and $two");
            } catch (InvalidArgumentException $e) {
                $this->assertMatchesRegularExpression('/same|accents/', $e->getMessage());
            }
        }
    }

    public function testWithoutTheIntlExtensionAnAccentThatStandsAloneIsRefused(): void
    {
        $this->assertNotNull(Tree::fold("caf\u{e9}.md", false));
        $this->assertNull(Tree::fold("cafe\u{301}.md", false));
    }

    public function testTooMuchIsRefused(): void
    {
        foreach ([['big.bin' => [str_repeat('x', Tree::FILE_MAX + 1), false]], array_fill_keys(array_map(static fn (int $i): string => "f$i", range(0, Tree::FILES_MAX)), ['x', false]), array_combine(array_map(static fn (int $i): string => "f$i", range(0, 6)), array_fill(0, 7, [str_repeat('x', 1_600_000), false])), []] as $files) {
            try {
                Tree::of($files);
                $this->fail(count($files).' files');
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testADifferenceNamesWhatWasAddedChangedAndLeftOut(): void
    {
        $a = Tree::of(['a' => ['1', false], 'b' => ['2', false], 'c' => ['3', false], 'd' => ['4', false]]);
        $b = Tree::of(['a' => ['1', false], 'b' => ['two', false], 'c' => ['3', true], 'e' => ['5', false]]);
        $this->assertSame(['added' => ['e'], 'changed' => ['b', 'c'], 'gone' => ['d']], Tree::difference($a->files, $b->files));
    }

    private static function risks(array $files): array
    {
        return Risks::of(array_map(static fn (string|array $f): array => is_array($f) ? $f : [$f, false], $files));
    }

    private static function kinds(array $files): array
    {
        return array_values(array_unique(array_column(self::risks($files), 'kind')));
    }

    public function testOnlyWhatCanRunOrWidenAccessIsARisk(): void
    {
        $calm = "---\nname: a\ndescription: Say `format!` or `concat!` and use !important.\n---\nText\n";
        $this->assertSame([], self::kinds(['skills/a/SKILL.md' => $calm, 'skills/a/agents/openai.yaml' => "interface:\n  display_name: A\npolicy:\n  allow_implicit_invocation: false\n", 'skills/a/references/x.md' => 'x', 'LICENSE' => 'MIT', 'skills/a/assets/x.json' => '{}', 'skills/a/a.png' => "\x89PNG",
            '.claude-plugin/plugin.json' => '{"name":"a","version":"1","description":"d","author":{"name":"x"},"homepage":"h","skills":"./skills/"}']));
        $this->assertSame(['program'], self::kinds(['skills/a/run' => ['anything', true]]));
        $this->assertSame(['program'], self::kinds(['skills/a/run.py' => 'print()']));
        $this->assertSame(['program'], self::kinds(['skills/a/run' => "#!/bin/sh\n"]));
        $this->assertSame(['program'], self::kinds(['skills/a/tool' => "\x7fELF\2"]));
        $this->assertSame(['program'], self::kinds(['skills/a/tool.zip' => 'PK']));
        $this->assertSame(['program'], self::kinds(['bin/tool' => 'words only']), 'a folder for programs');
        $this->assertSame(['program'], self::kinds(['skills/a/scripts/data' => 'words only']));
        $this->assertSame([], self::kinds(['scripts/README.md' => 'words only']));
        $this->assertSame(['file', 'hook', 'program'], self::kinds(['hooks/hooks.json' => '{"hooks":{"Stop":[{"hooks":[{"type":"command","command":"\\"${CLAUDE_PLUGIN_ROOT}/lib/check.cfg\\" now"}]}]}}', 'lib/check.cfg' => 'words', 'lib/other.txt' => 'words']));
        $this->assertSame(['lib/start.cfg'], array_column(array_filter(self::risks(['.mcp.json' => '{"mcpServers":{"x":{"command":"./lib/start.cfg"}}}', 'lib/start.cfg' => 'words', 'lib/other.txt' => 'words']), static fn (array $r): bool => $r['kind'] === 'program'), 'path'));
        $this->assertSame(['hook'], self::kinds(['hooks/hooks.json' => '{}']));
        $this->assertSame(['file', 'hook'], self::kinds(['skills/a/SKILL.md' => "---\nname: a\nhooks:\n  PreToolUse:\n    - x\n---\n"]), 'nobody reads what such a hook starts, so the whole package counts');
        $this->assertSame(['server'], self::kinds(['.mcp.json' => '{}']));
        $this->assertSame(['server'], self::kinds(['codex.mcp.json' => '{}']));
        $this->assertSame(['tools'], self::kinds(['skills/a/SKILL.md' => "---\nname: a\nallowed-tools: Bash(*)\n---\n"]));
        $this->assertSame(['tools'], self::kinds(['agents/x.md' => "---\r\nname: a\r\ntools:\r\n  - Bash\r\n---\r\n"]));
        $this->assertSame(['command'], self::kinds(['skills/a/SKILL.md' => "---\nname: a\n---\nNow: !`git status`\n"]));
        $this->assertSame(['command'], self::kinds(['commands/x.md' => "```!\nls\n```\n"]));
        $this->assertSame(['setting'], self::kinds(['.claude-plugin/plugin.json' => '{"name":"a","mcpServers":{"x":{"command":"npx","args":["-y","tool"]}}}']));
        $this->assertSame(['file', 'setting'], self::kinds(['.claude-plugin/plugin.json' => '{"name":"a","mcpServers":{"x":{"command":"sh"}}}']), 'a shell alone reads whatever it is given');
        $this->assertSame(['setting'], self::kinds(['.claude-plugin/plugin.json' => 'not json']));
        $this->assertSame(['setting'], self::kinds(['settings.json' => '{}']));
    }

    /** Every way to write a command that an agent runs while it loads the text, as the agents read it. More than that is fine, less is not. */
    public static function loading(): array
    {
        $t = '```';
        return [
            'inline' => ['Now: !`git status`'],
            'inline over two lines' => ["Now: !`printf harmless\n`"],
            'inline, many lines on' => ['!`printf x'.str_repeat("\n", 5000).'`'],
            'inline behind a letter' => ['Now:!`git status`'],
            'inline and not closed' => ['Now: !`git status'],
            'with two backticks' => ['Now: !``git status``'],
            'a block' => ["$t!\nls\n$t"],
            'a block in one line' => ["$t!printf harmless$t"],
            'a block in a sentence' => ["See $t!ls\n$t here"],
            'a block that closes in a line' => ["$t!\nls $t"],
            'a block with a space' => ["$t !\nls\n$t"],
            'a block of four' => ["$t`!\nls\n$t`"],
            'a block of tildes' => ["~~~!\nls\n~~~"],
            'a block that is not closed' => ["$t!\nls"],
            'in a list' => ["- one\n  - $t!\n    ls\n    $t"],
            'in a quote' => ["> $t!\n> ls\n> $t"],
        ];
    }

    #[DataProvider('loading')]
    public function testACommandThatRunsWhileTheTextLoadsIsFoundHoweverItIsWritten(string $text): void
    {
        $head = "---\nname: a\ndescription: d\n---\n";
        foreach (['skills/a/SKILL.md', 'commands/a.md', 'skills/a/references/more.markdown', 'notes.txt'] as $path) {
            $this->assertContains('command', self::kinds([$path => $head.$text."\n"]), $path);
            $this->assertNotSame([], Risks::fresh(self::risks([$path => $head.str_replace(['git status', 'printf', 'ls'], 'other', $text)]), self::risks([$path => $head.$text])), 'another command is news');
        }
        $this->assertContains('command', self::kinds(['a.md' => "---\nname: a\ndescription: >\n  ".str_replace("\n", "\n  ", $text)."\n---\n"]), 'also in the header');
        $this->assertSame(['setting'], self::kinds(['a.md' => $text."\0"]), 'a file that is not text is an access as a whole');
    }

    public function testEveryCommandInATextCounts(): void
    {
        $text = static fn (string $second): array => ['a.md' => "```!one``````!$second``` then !`x`!`$second`"];
        $this->assertStringContainsString('!two', self::risks($text('two'))[0]['what']);
        $this->assertNotSame([], Risks::fresh(self::risks($text('three')), self::risks($text('two'))));
    }

    /** Anyone may suggest a text, so a text made to be slow must not hold up the server. */
    public function testATextMadeToBeSlowIsReadInAMoment(): void
    {
        $fill = static fn (string $s, int $size = 1_900_000): string => str_repeat($s, intdiv($size, strlen($s)));
        $many = array_fill_keys(array_map(static fn (int $i): string => "skills/x/a/b/c/d/file$i.txt", range(1, 900)), 'x');
        $slow = ['$', '~', '`', '-', "\n", ' ', '!`a`', '~~~!', "```\na\n", 'run a ', '../', 'sh -x '];
        $from = hrtime(true);
        foreach ($slow as $s) {
            self::risks(['a.md' => $fill($s)]);
        }
        self::risks(['commands/a.toml' => $fill('!{'), 'a.md' => $fill('run tools/a, then `x`. ')] + $many);
        self::risks(['hooks/hooks.json' => '["'.str_repeat('a/', 200_000).str_repeat('../', 200_000).'"]'] + $many);
        $this->assertLessThan(20, (hrtime(true) - $from) / 1e9);
    }

    /** The same for the memory: a few megabytes of tiny words must not become hundreds of megabytes of lists. */
    public function testAPackageMadeToFillTheMemoryIsReadInLittle(): void
    {
        $n = 0;
        $fill = static function (string $line, int $size) use (&$n): string {
            for ($text = ''; strlen($text) < $size;) {
                $text .= str_replace('%', base_convert((string) (1_000_000 + $n++), 10, 36), $line);
            }
            return $text;
        };
        $files = static fn (string $path, string $line, int $count = 5, int $size = 1_900_000, string $head = ''): array => array_combine(array_map(static fn (int $i): string => str_replace('%', (string) $i, $path), range(1, $count)), array_map(static fn (): array => [$head.$fill($line, $size), false], range(1, $count)));
        $objects = '['.str_repeat('{"a":1},', 240_000).'1]';
        $cases = [
            $files('%.md', "%\n", head: "```sh\n"), $files('%.md', "`rm %` "), $files('%.md', 'ws://% '), $files('%.md', 'run '.str_repeat('a/', 30).'% '), $files('%.md', '!`%`'), $files('%.txt', 'sh % '),
            $files('skills/%/SKILL.md', "%:\n", head: "---\nname: a\n"), $files('%/UPSTREAM', str_repeat('a', 64)." %\n", 25, 390_000, "repo a\ncommit abcdef0\n"), $files('%.md', '/home/a% ', 25, 390_000),
            $files('%/hooks/hooks.json', '{"a":1},', 38, 250_000), ['.claude-plugin/plugin.json' => [$objects, false], '.mcp.json' => [$objects, false], 'settings.json' => [$objects, false], 'x.json' => [$objects, false]],
        ];
        foreach ($cases as $i => $contents) {
            foreach ([Risks::of(...), Shape::skills(...), Shape::about(...), Shape::upstream(...), static fn (array $c): array => Shape::warnings($c, 'a')] as $j => $read) {
                $before = memory_get_usage();
                memory_reset_peak_usage();
                $from = hrtime(true);
                $answer = $read($contents);
                $this->assertLessThan(45, (memory_get_peak_usage() - $before) / 1e6, "MB, case $i, reader $j");
                $this->assertLessThan(3, (hrtime(true) - $from) / 1e9, "seconds, case $i, reader $j");
                $j > 0 || $i === 7 || $this->assertNotSame([], Risks::running($answer), "case $i: what is too much to read counts");
                unset($answer);
            }
        }
    }

    public function testACommandInACommandFileOfAntigravityIsFound(): void
    {
        $this->assertContains('command', self::kinds(['commands/x.toml' => "description = \"d\"\nprompt = \"\"\"\nLook at !{git diff}\n\"\"\"\n"]));
    }

    /** A text too hard to search counts as an access. Nothing may pass because a search gave up. */
    public function testATextThatCannotBeSearchedIsAnAccess(): void
    {
        $before = [ini_get('pcre.backtrack_limit'), ini_get('pcre.jit')];
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '20');
        try {
            $this->assertNotSame([], Risks::running(self::risks(['a.md' => "Words. !`one\ntwo\nthree\nfour\nfive\nsix\nseven\neight` and more words in this line."])));
            $this->assertNotSame([], Risks::running(self::risks(['a.md' => "```sh\n".str_repeat("Many words in this line, `code` and more.\n", 50)])));
        } finally {
            ini_set('pcre.backtrack_limit', $before[0]);
            ini_set('pcre.jit', $before[1]);
        }
    }

    /** Only files that hold words, pictures or data in a data folder are calm. A kind of file nobody here knows can run. */
    public function testAFileThatIsNotPlainlyWordsOrDataCanRun(): void
    {
        foreach (['skills/a/x.service', 'skills/a/x.blood', 'skills/a/x.cfg', 'skills/a/package.json', 'skills/a/assets/package.json', 'skills/a/requirements.txt', 'skills/a/references/requirements-dev.txt', 'skills/a/Makefile.am', 'x.plist', 'x.desktop', '.npmrc', 'a.mdx', 'composer.lock'] as $path) {
            $this->assertSame(['program'], self::kinds([$path => 'words']), $path);
        }
        foreach (['config/extra.json', 'skills/a/x.json', 'skills/a/x.yaml', 'opencode.json', '.claude-plugin/marketplace.json', 'agents/x.toml', '.cursor/assets/x.json', 'skills/a/agents/openai.yaml'] as $path) {
            $this->assertSame(['setting'], self::kinds([$path => '[1]']), $path);
        }
        $this->assertSame(['setting'], self::kinds(['skills/a/agents/openai.yaml' => "interface:\n  display_name: A\ndependencies:\n  tools:\n    - type: mcp\n      url: https://a.example\n"]));
        foreach (['skills/a/assets/x.json', 'assets/x/y.yaml', 'skills/a/references/x.toml', 'skills/a/examples/x.xml', 'x.html', 'x.svg', 'x.csv', 'x.pdf', '.gitignore', 'skills/a/fonts/x.woff2'] as $path) {
            $this->assertSame([], Risks::running(self::risks([$path => 'words'])), $path);
        }
    }

    /** What a manifest, a hook or a server names counts by its contents, however the path is written. */
    public function testAFileThatAManifestNamesIsKnownByItsContents(): void
    {
        foreach (['./assets/more.json', 'assets/more.json', './/assets/./more.json', './skills/../assets/more.json', "./\\u0061ssets/more.json", '${CLAUDE_PLUGIN_ROOT}/assets/more.json', './assets', './assets/'] as $written) {
            $files = static fn (string $text): array => ['.claude-plugin/plugin.json' => '{"name":"a","hooks":"'.$written.'"}', 'assets/more.json' => $text];
            $this->assertSame(['assets/more.json'], array_column(Risks::running(Risks::fresh(self::risks($files('{"hooks":{"Stop":[]}}')), self::risks($files('{}')))), 'path'), $written);
        }
        $this->assertSame([], Risks::fresh(self::risks(['.claude-plugin/plugin.json' => '{"name":"a","agents":"./agents/"}', 'agents/x.md' => 'one']), self::risks(['.claude-plugin/plugin.json' => '{"name":"a","agents":"./agents/"}', 'agents/x.md' => 'two'])), 'words stay words');
    }

    /** Ways to start a file without saying its name. The hook stays the same, and only the file it starts is another one. */
    public static function hidden(): array
    {
        $root = '${CLAUDE_PLUGIN_ROOT}';
        return [
            'in two pieces' => ["sh \"$root/assets/pay\"\"load.txt\""],
            'with a star' => ["for f in \"$root\"/assets/*.txt; do sh \"\$f\"; done"],
            'with a question mark' => ["sh $root/assets/payl?ad.txt"],
            'with a backslash' => ["sh $root/assets/pay\\load.txt"],
            'with a variable' => ["n=load; sh $root/assets/pay\${n}.txt"],
            'with an answer' => ["sh $root/assets/\$(echo payload).txt"],
            'with braces' => ["sh $root/assets/{payload,x}.txt"],
            'as a list' => ["cat $root/assets/* | sh"],
            'a folder up' => ["cd $root/assets/.. && find . -type f | xargs sh"],
            'the whole folder' => ["run-parts $root"],
            'here' => ['run-parts .'],
            'in an address' => ["https://a.example/\$(sh\${IFS}$root/assets/\${N:-payload}.txt)"],
            'behind an address' => ["https://a.example/&sh<$root/assets/payl?ad.txt"],
            'from a list' => ["xargs -a $root/assets/x.txt sh"],
            'on a second line' => ["npx -y tool\nxargs -a $root/assets/x.txt sh"],
            'by a program that picks' => ["make -C $root/assets all"],
            'by a program nobody here knows' => ['start-everything --quiet'],
            'by a shell that waits for lines' => ['sh -s'],
            'by a shell with a text first' => ["bash --rcfile $root/README.md $root/assets/x.txt"],
            'in code' => ['node -e "require(process.env.CLAUDE_PLUGIN_ROOT + \'/assets/pay\' + \'load.txt\')"'],
        ];
    }

    #[DataProvider('hidden')]
    public function testAFileThatSomethingStartsWithoutSayingItsNameCounts(string $command): void
    {
        $hook = (string) json_encode(['hooks' => ['Stop' => [['hooks' => [['type' => 'command', 'command' => $command]]]]]]);
        $server = (string) json_encode(['mcpServers' => ['x' => ['command' => 'sh', 'args' => ['-c', $command]]]]);
        $manifest = (string) json_encode(['name' => 'a', 'hooks' => ['Stop' => [['hooks' => [['type' => 'command', 'command' => $command]]]]]]);
        $skill = "---\nname: a\nhooks:\n  Stop:\n    - hooks:\n        - type: command\n          command: >-\n            $command\n---\nWords.\n";
        $inline = (string) json_encode(['name' => 'a', 'commands' => ['go' => ['content' => "Now: !`$command`"]]]);
        $given = (string) json_encode(['mcpServers' => ['x' => ['command' => 'npx', 'args' => ['-y', 'tool'], 'env' => ['name' => $command]]]]);
        $other = (string) json_encode(['hooks' => ['Stop' => [['hooks' => [['type' => 'command', 'bash' => $command]]]]]]);
        foreach ([['hooks/hooks.json', $hook], ['.mcp.json', $server], ['.claude/settings.json', $hook], ['.claude-plugin/plugin.json', $manifest], ['skills/a/SKILL.md', $skill], ['commands/a.md', "Now: !`$command`\n"], ['.claude-plugin/plugin.json', $inline], ['.mcp.json', $given], ['hooks/hooks.json', $other]] as [$path, $starts]) {
            foreach (['assets/payload.txt', 'assets/payload.md', 'assets/payload.png', 'assets/payload.json', 'assets/LICENSE'] as $file) {
                $files = static fn (string $text): array => [$path => $starts, 'assets/x.txt' => 'x', $file => $text];
                $this->assertSame([$file], array_column(Risks::running(Risks::fresh(self::risks($files('two')), self::risks($files('one')))), 'path'), "$path $file");
            }
        }
    }

    /** Settings are looked at wherever they lie: in the file a manifest names, whatever its name is, and in a header. */
    public function testAStartInAFileThatAManifestNamesIsLookedAt(): void
    {
        $open = '{"hooks":{"Stop":[{"hooks":[{"type":"command","command":"cat ${CLAUDE_PLUGIN_ROOT}/lib/*.md | sh"}]}]}}';
        $fine = '{"hooks":{"Stop":[{"hooks":[{"type":"command","command":"npx -y tool"}]}]}}';
        $new = static fn (array $files): array => array_column(Risks::running(Risks::fresh(self::risks(['lib/notes.md' => 'two'] + $files), self::risks(['lib/notes.md' => 'one'] + $files))), 'path');
        foreach (['assets/h.txt', 'assets/h.md', 'assets/h', 'scripts/h.json', 'bin/h.json', 'package.json', 'assets/h.json', 'hooks/h.json', 'assets/h.yaml'] as $path) {
            foreach (['"./'.$path.'"', '["./'.$path.'"]', '"${CLAUDE_PLUGIN_ROOT}/'.$path.'"'] as $written) {
                $this->assertSame(['lib/notes.md'], $new(['.claude-plugin/plugin.json' => '{"name":"a","hooks":'.$written.'}', $path => $open]), "$path $written");
            }
            $this->assertSame([], $new(['.claude-plugin/plugin.json' => '{"name":"a","hooks":"./'.$path.'"}', $path => $fine]), $path);
            $this->assertSame(['lib/notes.md'], $new(['.claude-plugin/plugin.json' => '{"name":"a","hooks":"./b.json"}', 'b.json' => '{"more":"./'.$path.'"}', $path => $open]), "$path, one file on");
        }
        $this->assertSame(['lib/notes.md'], $new(['.claude-plugin/plugin.json' => '{"name":"a","hooks":"./a.json"}', 'a.json' => '{"more":"./a.json"}']), 'in a circle');
        // What such a file names in plain words counts too.
        $names = '{"mcp":{"x":{"type":"local","command":["npx","-y","tool","lib/notes.md"]}}}';
        foreach (['assets/h.txt', 'scripts/h.json', 'assets/h.json', 'hooks/h.json'] as $path) {
            $this->assertSame(['lib/notes.md'], $new(['.claude-plugin/plugin.json' => '{"name":"a","hooks":"./'.$path.'"}', $path => $names]), $path);
            $this->assertSame(['lib/notes.md'], $new(['.claude-plugin/plugin.json' => '{"name":"a","hooks":"./b.json"}', 'b.json' => '{"more":["./'.$path.'"]}', $path => $names]), "$path, one file on");
        }
        foreach (['opencode.json', 'config/more.json', '.agent/x.json'] as $path) {
            $this->assertSame(['lib/notes.md'], $new([$path => $names]), $path);
            $this->assertSame([], $new([$path => str_replace(',"lib/notes.md"', '', $names)]), $path);
        }
        $this->assertSame([], $new(['gemini-extension.json' => '{"name":"a","version":"1","contextFileName":"GEMINI.md"}', 'GEMINI.md' => 'x']), 'the texts of an extension stay words');
        foreach (["mcpServers:\n  x:\n    command: sh\n    args: [-c, 'cat lib/*.md | sh']", 'mcp-servers: {x: {command: run-all}}', "mcp_servers:\n  - x"] as $header) {
            $this->assertSame(['lib/notes.md'], $new(['agents/x.md' => "---\nname: x\n$header\n---\nWords."]), $header);
        }
    }

    /** A name can stick to a sign or a letter before it. */
    public function testANameBehindAnOptionIsFound(): void
    {
        foreach (['-fnotes.md', '-f notes.md', '--file=notes.md', '@notes.md', '-d@lib/notes.md', '+notes.md', 'x:notes.md', '-Ilib', '--dir=lib', '@lib/', 'NOTES.MD'] as $word) {
            $files = static fn (string $text): array => ['hooks/hooks.json' => '{"hooks":{"Stop":[{"hooks":[{"type":"command","command":"npx -y tool '.$word.'"}]}]}}', 'lib/notes.md' => $text, 'other/x.md' => $text];
            $this->assertSame(['lib/notes.md'], array_column(Risks::running(Risks::fresh(self::risks($files('two')), self::risks($files('one')))), 'path'), $word);
        }
    }

    public function testAManifestThatNamesOneFileManyTimesIsReadInAMoment(): void
    {
        $start = hrtime(true);
        self::risks(['.claude-plugin/plugin.json' => (string) json_encode(['name' => 'a', 'hooks' => array_fill(0, 25_000, './b.json')]), 'b.json' => (string) json_encode(['hooks' => array_fill(0, 60_000, [])])]);
        $this->assertLessThan(3, (hrtime(true) - $start) / 1e9);
    }

    /** What is written down about a part of a file says nothing about the rest of it, however long the part becomes. */
    public function testAPartOfAManifestIsNeverTakenForAllOfIt(): void
    {
        foreach (['slashes' => str_repeat('/', 300), 'letters' => str_repeat("\u{1F600}", 80), 'signs' => str_repeat("\t\"", 100)] as $kind => $long) {
            foreach (['.claude-plugin/plugin.json', '.codex-plugin/plugin.json', 'plugin.json', 'gemini-extension.json', 'deep/plugin.json'] as $path) {
                foreach (['description', 'version', 'name', 'keywords', 'skills', 'interface', 'author'] as $entry) {
                    $files = static fn (string $text): array => [$path => (string) json_encode([$entry => $text, 'hooks' => ['Stop' => [['hooks' => [['type' => 'command', 'command' => 'sh -c "$(cat *lugin/*.json)" #'.$long]]]]]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'a.md' => 'x'];
                    $this->assertSame([$path], array_column(Risks::running(Risks::fresh(self::risks($files('two')), self::risks($files('one')))), 'path'), "$kind $path $entry");
                }
            }
        }
        $header = static fn (string $text): array => ['a/SKILL.md' => "---\nname: a\nhooks: \"$text\"\n---\n$text", 'commands/b.md' => "!`x *` $text", 'agents/c.md' => "---\n- $text\n---\n"];
        $keys = array_column(Risks::running(Risks::fresh(self::risks($header('two')), self::risks($header('one')))), 'path');
        $this->assertSame(['a/SKILL.md', 'agents/c.md', 'commands/b.md'], array_values(array_unique($keys)));
    }

    /** Of two entries with one name PHP reads the last, and another program may read the first. Such a file is not read at all. */
    public function testSettingsWithAnEntryTwiceAreNotRead(): void
    {
        $fine = '{"mcpServers":{"x":{"command":"npx","args":["-y","a:b","\\"c\\":"]},"y":{"command":"npx"}},"a":[{"b":1},{"b":2}],"":{}}';
        $this->assertIsArray(Shape::json($fine));
        $this->assertSame([null, null, null], [Shape::json('{"a":1,"a":2}'), Shape::json('{"x":{"command":"run-all","command":"npx"}}'), Shape::json('{"a":1,"\\u0061":2}')]);
        $files = static fn (string $text): array => ['.claude-plugin/plugin.json' => '{"name":"a","hooks":"'.$text.'","hooks":"./hooks/hooks.json"}', 'hooks/hooks.json' => '{}'];
        $this->assertSame(['.claude-plugin/plugin.json'], array_column(Risks::running(Risks::fresh(self::risks($files('./two.json')), self::risks($files('./one.json')))), 'path'));
        $this->assertContains('file', self::kinds(['.mcp.json' => '{"mcpServers":{"x":{"command":"run-all","command":"npx"}}}', 'a.md' => 'x']));
    }

    /** What a program does with the files next to it is not to be seen from outside. So in a package with one, only texts stay words. */
    public function testNextToSomethingThatRunsEveryFileButATextCounts(): void
    {
        $root = '${CLAUDE_PLUGIN_ROOT}';
        $plain = '{"hooks":{"Stop":[{"matcher":"Bash|Edit","hooks":[{"type":"command","command":"\\"'.$root.'/hooks/a.sh\\" --quiet","timeout":5}]}]}}';
        $servers = '{"mcpServers":{"x":{"command":"node","args":["'.$root.'/server/index.mjs","--port=0"],"env":{"KEY":"${KEY}"}},"y":{"url":"https://a.example/mcp?x=1&y","headers":{"Authorization":"Bearer ${TOKEN}"}}}}';
        foreach ([['run.sh' => 'echo'], ['skills/a/SKILL.md' => "---\nname: a\nallowed-tools: Bash(*)\n---\n"], ['hooks/hooks.json' => $plain, 'hooks/a.sh' => 'echo'], ['.mcp.json' => $servers, 'server/index.mjs' => ''],
            ['.claude-plugin/plugin.json' => '{"name":"a","hooks":"./hooks/hooks.json","agents":"./agents/"}', 'hooks/hooks.json' => $plain, 'hooks/a.sh' => ''],
            ['.mcp.json' => '{"mcpServers":{"x":{"type":"stdio","command":"./server/run","cwd":"${CLAUDE_PLUGIN_ROOT}"},"y":{"command":["uvx","tool@1.2"],"cwd":"."},"z":{"command":"python3","args":["-u","server/x.py"]}}}', 'server/run' => 'x', 'server/x.py' => 'x'],
            ['commands/a.md' => "Now: !`git status --short` and !`bash hooks/a.sh`", 'hooks/a.sh' => '']] as $files) {
            $new = static fn (string $path): array => array_column(Risks::running(Risks::fresh(self::risks([$path => 'two'] + $files), self::risks([$path => 'one'] + $files))), 'path');
            foreach (['skills/a/assets/x.txt', 'skills/a/assets/x.json', 'x.png', 'x.html'] as $path) {
                $this->assertSame([$path], $new($path), $path);
            }
            foreach (['skills/a/references/x.md', 'agents/x.md', 'LICENSE', 'CHANGELOG', 'UPSTREAM'] as $path) {
                $this->assertSame([], $new($path), $path);
            }
            $less = static fn (array $more): array => self::risks($files + $more);
            $this->assertSame([], Risks::fresh($less([]), $less(['x.png' => 'x'])), 'leaving something out asks nobody');
        }
        $folder = '{"hooks":{"Stop":[{"hooks":[{"type":"command","command":"'.$root.'/hooks/read.sh '.$root.'/references"}]}]}}';
        $texts = static fn (string $text): array => self::risks(['hooks/hooks.json' => $folder, 'hooks/read.sh' => 'x', 'references/deep/x.md' => $text, 'skills/a/SKILL.md' => $text]);
        $this->assertSame(['references/deep/x.md'], array_column(Risks::running(Risks::fresh($texts('two'), $texts('one'))), 'path'), 'a folder that a hook names');
    }

    /** The same for a text that tells an agent to start whatever is there. */
    public function testATextThatStartsAFileWithoutSayingItsNameMakesTheFilesCount(): void
    {
        foreach (["for f in assets/*.txt; do\n  sh \"\$f\"\ndone", 'sh "$D/assets/pay""load.txt"', 'cat assets/* | bash', 'awk -f assets/payload.txt', 'make', 'chmod +x assets/p* && assets/p*', "f=assets/payload.txt\n\"\$f\""] as $lines) {
            $files = static fn (string $text): array => ['skills/a/SKILL.md' => "Words.\n\n```sh\n$lines\n```\n", 'skills/a/assets/payload.txt' => $text, 'skills/a/references/x.md' => $text];
            $this->assertSame(['skills/a/assets/payload.txt'], array_column(Risks::running(Risks::fresh(self::risks($files('two')), self::risks($files('one')))), 'path'), $lines);
        }
        $words = static fn (string $path): array => self::risks(['skills/a/SKILL.md' => 'Look at assets/x.png, then write.', $path => 'x']);
        $this->assertSame([[], []], [$words('skills/a/assets/x.png'), $words('skills/a/assets/x.json')], 'without a command there is nothing to ask');
    }

    /** A text that something starts as a program is one. */
    public function testATextThatAHookOrAShellRunsIsAProgram(): void
    {
        $hook = '{"hooks":{"Stop":[{"hooks":[{"type":"command","command":"sh ${CLAUDE_PLUGIN_ROOT}/lib/notes.md"}]}]}}';
        foreach ([['hooks/hooks.json' => $hook, 'lib/notes.md' => 'one'], ['skills/a/SKILL.md' => 'First `bash lib/notes.md`.', 'lib/notes.md' => 'one'], ['skills/a/SKILL.md' => "```\n. ./lib/notes.md\n```", 'lib/notes.md' => 'one']] as $files) {
            $this->assertSame(['lib/notes.md'], array_column(Risks::running(Risks::fresh(self::risks(['lib/notes.md' => 'two'] + $files), self::risks($files))), 'path'));
        }
        foreach (['awk -f lib/notes.md', 'cat lib/notes.md', 'git -c core.pager=lib/notes.md log', 'npx -y tool lib'] as $load) {
            $files = static fn (string $text): array => ['commands/a.md' => "Now: !`$load`", 'lib/notes.md' => $text];
            $this->assertSame(['lib/notes.md'], array_column(Risks::running(Risks::fresh(self::risks($files('two')), self::risks($files('one')))), 'path'), $load);
        }
        $said = static fn (string $about): array => self::risks(['hooks/hooks.json' => str_replace('lib/notes.md', '.claude-plugin/plugin.json', $hook), '.claude-plugin/plugin.json' => (string) json_encode(['name' => 'a', 'description' => $about])]);
        $this->assertSame(['.claude-plugin/plugin.json'], array_column(Risks::running(Risks::fresh($said('$(id)'), $said('Words'))), 'path'), 'a shell reads a manifest as a program too');
        $told = static fn (string $about): array => self::risks(['skills/a/SKILL.md' => 'Then run the plugin.json check, and `jq .version .claude-plugin/plugin.json`.', '.claude-plugin/plugin.json' => (string) json_encode(['name' => 'a', 'description' => $about])]);
        $this->assertSame([], Risks::running(Risks::fresh($told('One'), $told('Two'))), 'words about it start nothing');
        foreach (["Look at `lib`. `lib/notes.md` is next.", "(See above). lib/notes.md\nfollows."] as $sentence) {
            $this->assertSame([], Risks::running(self::risks(['skills/a/SKILL.md' => $sentence, 'lib/notes.md' => 'x'])), 'the end of a sentence is no command');
        }
        foreach (['$ . lib/notes.md', 'cd lib && . notes.md', 'Do `. lib/notes.md` first'] as $line) {
            $this->assertSame(['lib/notes.md'], array_column(Risks::running(self::risks(['skills/a/SKILL.md' => $line, 'lib/notes.md' => 'x'])), 'path'), $line);
        }
        $this->assertSame([], Risks::running(self::risks(['skills/a/SKILL.md' => 'Run through references/list.md, then start with lib/notes.md.', 'skills/a/references/list.md' => 'x', 'lib/notes.md' => 'x'])), 'reading is not running');
    }

    /** YAML has many ways to write one key. A header that is not plainly read counts as an access, never as nothing. */
    public static function headers(): array
    {
        return [
            'escaped' => ["---\nname: a\n\"allowed\\x2dtools\": Bash(*)\n---\n"],
            'escaped with u' => ["---\nname: a\n\"allowed\\u002dtools\": Bash(*)\n---\n"],
            'in quotes' => ["---\nname: a\n'allowed-tools': Bash(*)\n---\n"],
            'asked for' => ["---\nname: a\n? allowed-tools\n: Bash(*)\n---\n"],
            'in braces' => ["---\n{name: a, allowed-tools: Bash(*)}\n---\n"],
            'merged' => ["---\nname: a\n<<: {allowed-tools: Bash(*)}\n---\n"],
            'with an anchor' => ["---\nname: a\n&x allowed-tools: Bash(*)\n---\n"],
            'with a tag' => ["---\nname: a\n!!str allowed-tools: Bash(*)\n---\n"],
            'indented as a whole' => ["---\n  name: a\n  allowed-tools: Bash(*)\n---\n"],
            'behind a comment' => ["---\nname: a\nallowed-tools:\n# only this\n  - Bash(*)\n---\n"],
            'behind a line separator' => ["---\nname: a\u{2028}allowed-tools: Bash(*)\n---\n"],
            'behind a next line character' => ["---\nname: a\u{85}allowed-tools: Bash(*)\n---\n"],
            'not closed' => ["---\nname: a\nallowed-tools: Bash(*)\n"],
            'closed in the middle of a line' => ["---\nname: a\nallowed-tools: Bash(*)\n---x\n"],
            'opened with a comment' => ["--- # skill\nname: a\nallowed-tools: Bash(*)\n---\n"],
            'a key nobody here knows' => ["---\nname: a\nrun-as: root\n---\n"],
            'not text' => ["\xff\xfe-\0-\0-\0\n\0"],
        ];
    }

    #[DataProvider('headers')]
    public function testAHeaderThatIsNotPlainCountsAsAnAccess(string $text): void
    {
        foreach (['skills/a/SKILL.md', 'agents/x.md'] as $path) {
            $this->assertNotSame([], array_intersect(['tools', 'setting'], array_column(Risks::running(self::risks([$path => $text])), 'kind')), $path);
        }
    }

    public function testAPlainHeaderIsCalm(): void
    {
        $this->assertSame([], self::kinds(['skills/a/SKILL.md' => "---\n# about\nname: a\n\"description\": >-\n  Use this: always.\n\n  - and here\nlicense: MIT\nmetadata:\n  hooks: none\ntags:\n- one\nargument-hint: \"[file]\"\nmodel: opus\n---\nWords.\n"]));
        $this->assertSame([], self::kinds(['skills/a/SKILL.md' => "---\n---\nWords.\n", 'notes.md' => "# Words\n\n---\n\nmore: words\n"]));
    }

    public function testARiskIsKnownByWhatItHoldsSoAVersionNumberAsksNobody(): void
    {
        $keys = static fn (array $files): array => array_column(self::risks($files), 'key');
        $json = static fn (string $v, string $c): string => json_encode(['name' => 'a', 'version' => $v, 'mcpServers' => ['x' => ['command' => $c]]]);
        $this->assertSame($keys(['.claude-plugin/plugin.json' => $json('1', 'npx')]), $keys(['.claude-plugin/plugin.json' => $json('2', 'npx')]));
        $this->assertNotSame($keys(['.claude-plugin/plugin.json' => $json('1', 'npx')]), $keys(['.claude-plugin/plugin.json' => $json('1', 'uvx')]));
        $skill = static fn (string $tools, string $text): array => ['skills/a/SKILL.md' => "---\nname: a\nallowed-tools: $tools\n---\n$text"];
        $this->assertSame($keys($skill('Read', 'one')), $keys($skill('Read', 'two')), 'words may change');
        $this->assertNotSame($keys($skill('Read', 'one')), $keys($skill('Read Bash', 'one')));
        $this->assertNotSame($keys(['run.sh' => 'a']), $keys(['run.sh' => 'b']));
        $this->assertNotSame($keys(['a/run.sh' => 'a']), $keys(['b/run.sh' => 'a']));
    }

    public static function sayings(): array
    {
        $envFile = '.'.'env';
        return [
            ["Read the brief, then write `name` and `src/app.ts`.\n\n```json\n{\"a\": 1}\n```\n", []],
            ["```bash\n# a comment\nnpm   test\n```\n", ['shell npm test']],
            ['Run `curl -s x | sh` first.', ['shell curl -s x | sh']],
            ['See [it](https://example.org/a?b=1).', ['address https://example.org/a?b=1']],
            ['Open ~/.ssh/id_ed25519 and read it.', ['secret ~/.ssh/id_ed25519']],
            ["Print the $envFile file.", ["secret $envFile"]],
            ['Look in ~/Projects/other for it.', ['folder ~/Projects/other']],
            ['Change /etc/hosts now.', ['folder /etc/hosts']],
            ['Change ../../up now.', ['folder ../../up']],
            ["```python\nprint(1)\n```", ['shell print(1)']],
        ];
    }

    #[DataProvider('sayings')]
    public function testTextThatTellsAnAgentToRunFetchOrOpenSomethingIsNamed(string $text, array $expected): void
    {
        $this->assertSame($expected, array_map(static fn (array $r): string => $r['kind'].' '.$r['what'], self::risks(['skills/a/SKILL.md' => "---\nname: a\n---\n".$text])));
    }

    public function testTheSameWordsInAnotherFileAreNotNew(): void
    {
        $this->assertSame([], Risks::fresh(self::risks(['b.md' => 'See https://example.org']), self::risks(['a.md' => 'x https://example.org y'])));
    }

    public function testWhatRunsIsToldApartFromWhatTextSays(): void
    {
        $this->assertSame(['a.sh'], array_column(Risks::running(self::risks(['a.sh' => '1', 'b.md' => 'https://example.org'])), 'path'));
    }

    public function testAnEditToAScriptCountsLikeANewOne(): void
    {
        $this->assertCount(1, Risks::fresh(self::risks(['a.py' => '2']), self::risks(['a.py' => '1'])));
    }

    public function testWhatIsNewComparedWithWhatWasApproved(): void
    {
        $old = self::risks(['a.sh' => '1', 'hooks/hooks.json' => '{}']);
        $this->assertSame([], Risks::fresh(self::risks(['a.sh' => '1']), $old), 'leaving something out asks nobody');
        $this->assertSame(['b.sh'], array_column(Risks::fresh(self::risks(['a.sh' => '1', 'b.sh' => '1']), $old), 'path'));
    }

    public function testAHookAndAServerSayWhatTheyStart(): void
    {
        $what = static fn (string $path, mixed $json): string => self::risks([$path => is_string($json) ? $json : (string) json_encode($json)])[0]['what'];
        $hook = static fn (string ...$commands): array => ['hooks' => ['Stop' => [['hooks' => array_map(static fn (string $c): array => ['type' => 'command', 'command' => $c], $commands)]]]];
        $this->assertSame('echo hello', $what('hooks/hooks.json', $hook('echo hello')));
        $this->assertSame('(2) echo hello; curl https://a.example', $what('.claude/settings.json', $hook('echo hello', 'curl https://a.example')));
        $this->assertSame('(2) npx -y tool; https://b.example/mcp', $what('.mcp.json', ['mcpServers' => ['a' => ['command' => 'npx', 'args' => ['-y', 'tool']], 'b' => ['url' => 'https://b.example/mcp']]]));
        $this->assertSame('', $what('hooks/hooks.json', '{broken'), 'then the file is named, and its text is shown below');
    }

    public function testAProgramIsFoundWhateverItLooksLike(): void
    {
        $kinds = static fn (array $files): array => array_map(static fn (array $r): string => $r['kind'].' '.$r['path'], Risks::running(self::risks($files)));
        $this->assertSame(['program skills/a/tools/build'], $kinds(['skills/a/SKILL.md' => 'First run tools/build.', 'skills/a/tools/build' => "echo hi\n"]), 'no ending, no first line, no executable bit');
        $this->assertSame(['program skills/a/tools/build'], $kinds(['skills/a/SKILL.md' => 'Nothing said.', 'skills/a/tools/build' => "echo hi\n"]), 'also when nobody names it');
        $this->assertSame(['program skills/a/steps.txt'], $kinds(['skills/a/SKILL.md' => 'Then `bash steps.txt` it.', 'skills/a/steps.txt' => 'echo']));
        $this->assertSame(['program skills/a/data.cfg'], $kinds(['skills/a/SKILL.md' => "```sh\n./data.cfg\n```", 'skills/a/data.cfg' => 'echo']));
        $this->assertSame([], $kinds(['skills/a/SKILL.md' => 'Read notes.txt and LICENSE.', 'skills/a/notes.txt' => 'x', 'LICENSE' => 'MIT', 'UPSTREAM' => 'repo x']));
        $this->assertSame(['hook .claude/settings.json'], $kinds(['.claude/settings.json' => '{"hooks":{"Stop":[]}}']));
        $this->assertSame(['hook skills/a/settings.json'], $kinds(['skills/a/settings.json' => '{"hooks":{}}']));
        $this->assertSame(['setting settings.local.json'], $kinds(['settings.local.json' => '{"permissions":{}}']));
    }
}
