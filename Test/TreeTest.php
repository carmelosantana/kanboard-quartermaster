<?php

namespace Kanboard\Plugin\Quartermaster\Test;

use InvalidArgumentException;
use Kanboard\Plugin\Quartermaster\Model\Risks;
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
        $this->assertSame([], self::kinds(['skills/a/SKILL.md' => $calm, 'skills/a/agents/openai.yaml' => 'x: 1', 'skills/a/references/x.md' => 'x', 'LICENSE' => 'MIT', 'skills/a/assets/x.json' => '{}', 'skills/a/a.png' => "\x89PNG",
            '.claude-plugin/plugin.json' => '{"name":"a","version":"1","description":"d","author":{"name":"x"},"homepage":"h","skills":"./skills/"}']));
        $this->assertSame(['program'], self::kinds(['skills/a/run' => ['anything', true]]));
        $this->assertSame(['program'], self::kinds(['skills/a/run.py' => 'print()']));
        $this->assertSame(['program'], self::kinds(['skills/a/run' => "#!/bin/sh\n"]));
        $this->assertSame(['program'], self::kinds(['skills/a/tool' => "\x7fELF\2"]));
        $this->assertSame(['program'], self::kinds(['skills/a/tool.zip' => 'PK']));
        $this->assertSame(['program'], self::kinds(['bin/tool' => 'words only']), 'a folder for programs');
        $this->assertSame(['program'], self::kinds(['skills/a/scripts/data' => 'words only']));
        $this->assertSame([], self::kinds(['scripts/README.md' => 'words only']));
        $this->assertSame(['hook', 'program'], self::kinds(['hooks/hooks.json' => '{"hooks":{"Stop":[{"hooks":[{"type":"command","command":"\\"${CLAUDE_PLUGIN_ROOT}/lib/check.cfg\\" now"}]}]}}', 'lib/check.cfg' => 'words', 'lib/other.cfg' => 'words']));
        $this->assertSame(['lib/start.cfg'], array_column(array_filter(self::risks(['.mcp.json' => '{"mcpServers":{"x":{"command":"./lib/start.cfg"}}}', 'lib/start.cfg' => 'words', 'lib/other.cfg' => 'words']), static fn (array $r): bool => $r['kind'] === 'program'), 'path'));
        $this->assertSame(['hook'], self::kinds(['hooks/hooks.json' => '{}']));
        $this->assertSame(['hook'], self::kinds(['skills/a/SKILL.md' => "---\nname: a\nhooks:\n  PreToolUse:\n    - x\n---\n"]));
        $this->assertSame(['server'], self::kinds(['.mcp.json' => '{}']));
        $this->assertSame(['server'], self::kinds(['codex.mcp.json' => '{}']));
        $this->assertSame(['tools'], self::kinds(['skills/a/SKILL.md' => "---\nname: a\nallowed-tools: Bash(*)\n---\n"]));
        $this->assertSame(['tools'], self::kinds(['agents/x.md' => "---\r\nname: a\r\ntools:\r\n  - Bash\r\n---\r\n"]));
        $this->assertSame(['command'], self::kinds(['skills/a/SKILL.md' => "---\nname: a\n---\nNow: !`git status`\n"]));
        $this->assertSame(['command'], self::kinds(['commands/x.md' => "```!\nls\n```\n"]));
        $this->assertSame(['setting'], self::kinds(['.claude-plugin/plugin.json' => '{"name":"a","mcpServers":{"x":{"command":"sh"}}}']));
        $this->assertSame(['setting'], self::kinds(['.claude-plugin/plugin.json' => 'not json']));
        $this->assertSame(['setting'], self::kinds(['settings.json' => '{}']));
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
        $this->assertSame($keys(['.claude-plugin/plugin.json' => $json('1', 'a')]), $keys(['.claude-plugin/plugin.json' => $json('2', 'a')]));
        $this->assertNotSame($keys(['.claude-plugin/plugin.json' => $json('1', 'a')]), $keys(['.claude-plugin/plugin.json' => $json('1', 'b')]));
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
