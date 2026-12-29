<?php

namespace Kanboard\Plugin\Quartermaster\Test;

require_once __DIR__.'/QuartermasterTestCase.php';

use Kanboard\Plugin\Quartermaster\Net\GitHub;
use ZipArchive;

/** Packages from public repositories and from zip files, without a network. */
final class GitHubTest extends QuartermasterTestCase
{
    /** What GitHub would say: address => answer. */
    private array $answers = [];
    /** @var list<string> */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->container['quartermasterHttp'] = $this->container->protect(function (string $url, ?string $to): array {
            $this->asked[] = $url;
            $answer = $this->answers[$url] ?? null;
            if ($answer === null) {
                return [404, ''];
            }
            if ($to !== null) {
                file_put_contents($to, $answer);
                return [200, ''];
            }
            return [200, (string) json_encode($answer)];
        });
    }

    private static function block(string $name, string $type, string $body = '', int $mode = 0644, string $link = ''): string
    {
        $head = str_pad($name, 100, "\0").sprintf("%07o\0%07o\0%07o\0%011o\0%011o\0", $mode, 0, 0, strlen($body), 0).'        '.$type.str_pad($link, 100, "\0")."ustar\x0000".str_repeat("\0", 247);
        $head = substr_replace($head, sprintf("%06o\0 ", array_sum(unpack('C*', $head))), 148, 8);
        return $head.($body === '' ? '' : str_pad($body, (int) (ceil(strlen($body) / 512) * 512), "\0"));
    }

    private static function pax(string $key, string $value): string
    {
        $rest = " $key=$value\n";
        $n = strlen($rest) + 2;
        $n = strlen($n.$rest) === $n ? $n : strlen($n.$rest);
        return $n.$rest;
    }

    /** An archive as GitHub makes them. $more is put behind the files. */
    private static function tar(array $files, string $commit, string $more = ''): string
    {
        $tar = self::block('pax_global_header', 'g', self::pax('comment', $commit)).self::block('skills-'.$commit.'/', '5');
        foreach ($files as $path => $f) {
            [$bytes, $x] = is_array($f) ? $f : [$f, false];
            $full = 'skills-'.$commit.'/'.$path;
            $tar .= strlen($full) > 100 ? self::block('PaxHeader', 'x', self::pax('path', $full)).self::block(substr($full, 0, 100), '0', $bytes, $x ? 0755 : 0644) : self::block($full, '0', $bytes, $x ? 0755 : 0644);
        }
        return (string) gzencode($tar.$more.str_repeat("\0", 1024));
    }

    private function serve(array $files, string $letter, string $more = '', string $ref = 'main'): string
    {
        $commit = str_repeat($letter, 40);
        $api = 'https://api.github.com/repos/ada/skills';
        $this->answers[$api] = ['id' => 77, 'full_name' => 'ada/skills', 'default_branch' => 'main', 'private' => false, 'license' => ['spdx_id' => 'MIT']];
        $this->answers[$api.'/git/ref/heads/'.$ref] = ['object' => ['type' => 'commit', 'sha' => $commit]];
        $this->answers[$api.'/git/commits/'.$commit] = ['sha' => $commit];
        $this->answers['https://codeload.github.com/ada/skills/tar.gz/'.$commit] = self::tar($files, $commit, $more);
        return $commit;
    }

    private const MARKET = ['.claude-plugin/marketplace.json' => '{"plugins":[{"name":"apples","source":"./plugins/apples"},{"name":"pears","source":"./plugins/pears"},{"name":"far","source":{"source":"github","repo":"x/y"}}]}',
        'plugins/apples/skills/prune/SKILL.md' => "---\nname: prune\ndescription: d\n---\nCut.\n", 'plugins/pears/skills/pick/SKILL.md' => "---\nname: pick\ndescription: d\n---\nPick.\n", 'README.md' => 'x'];

    public function testAnAddressIsOnlyEverAnOwnerANameABranchAndAFolder(): void
    {
        foreach (['https://github.com/ada/skills', 'github.com/ada/skills.git', 'ada/skills', 'git@github.com:ada/skills.git', 'https://www.github.com/ada/skills/?tab=readme'] as $a) {
            $this->assertSame(['owner' => 'ada', 'name' => 'skills', 'ref' => '', 'path' => ''], GitHub::address($a), $a);
        }
        $this->assertSame(['owner' => 'ada', 'name' => 'skills', 'ref' => 'main', 'path' => 'a/prune'], GitHub::address('https://github.com/ada/skills/blob/main/a/prune/SKILL.md'));
        foreach (['https://github.com.evil.org/ada/skills', 'https://evil.org/ada/skills', 'http://169.254.169.254/latest', 'github.com/ada', 'file:///etc/passwd', '../x', 'ada/..', ''] as $a) {
            $this->refused(fn () => GitHub::address($a), 'public repository on GitHub');
        }
    }

    public function testALookSavesNothingAndAPullReleasesNothing(): void
    {
        $commit = $this->serve(self::MARKET, 'a');
        $look = $this->qm->sources->look('ada/skills');
        $this->assertSame([['apples', 'new', 'plugins/apples'], ['pears', 'new', 'plugins/pears']], array_map(static fn (array $p): array => [$p['name'], $p['state'], $p['path']], $look['packages']));
        $this->assertSame([$commit, 'MIT', []], [$look['commit'], $look['licence'], $this->s->packages()['packages']]);
        $done = $this->qm->sources->import('ada/skills', $look['commit'], ['plugins/apples']);
        $this->assertSame([['apples', 'new', 1]], array_map(static fn (array $p): array => [$p['name'], $p['state'], $p['version']], $done['packages']));
        $id = $done['packages'][0]['package_id'];
        $view = $this->s->package($id);
        $this->assertSame(['git', 0, $commit, 77, 'github.com/ada/skills, folder plugins/apples, branch main'], [$view['owner'], $view['released'], $view['source']['commit'], $view['source']['repo_id'], $view['source']['label']]);

        $next = $this->serve(['plugins/apples/run.sh' => ['echo', true], 'plugins/apples/skills/prune/SKILL.md' => "---\nname: prune\ndescription: d\n---\nCut now.\n"] + self::MARKET, 'b');
        $seen = $this->qm->sources->checkPackage($id);
        $this->assertSame(['changed', ['run.sh', 'skills/prune/SKILL.md'], ['program']], [$seen['state'], array_column($seen['files'], 'path'), array_column($seen['new_risks'], 'kind')]);
        $this->assertSame(1, $this->s->package($id)['head'], 'a look');
        $this->now += 60;
        $this->assertSame(['seen' => 1, 'new' => 1, 'trouble' => 0], $this->qm->sources->checkAll(time() + 60));
        $view = $this->s->package($id);
        $this->assertSame([2, 0, $next, $this->now], [$view['head'], $view['released'], $view['source']['commit'], $view['checked_at']]);
        $this->assertSame('same', $this->qm->sources->checkPackage($id, true)['state']);
        $this->as($this->tom);
        $this->denied(fn () => $this->qm->sources->import('ada/skills', $next, ['plugins/pears']));
    }

    public function testLinksAndPathsThatLeaveAreRefused(): void
    {
        $this->serve(self::MARKET, 'c', self::block('skills-'.str_repeat('c', 40).'/plugins/apples/skills/prune/notes.md', '2', '', 0777, '/etc/passwd'));
        $look = $this->qm->sources->look('ada/skills')['packages'];
        $this->assertSame([['refused', 'It holds a link, so it is refused: plugins/apples/skills/prune/notes.md'], ['new', '']], array_map(static fn (array $p): array => [$p['state'], $p['problem']], $look));
        $this->assertSame('refused', $this->qm->sources->import('ada/skills', str_repeat('c', 40), ['plugins/apples'])['packages'][0]['state']);
        foreach (['skills/../../evil.sh', '/etc/evil', 'skills\\..\\evil', 'x/./y'] as $path) {
            $this->serve(self::MARKET, 'd', self::block($path, '0', 'x'));
            $this->refused(fn () => $this->qm->sources->look('ada/skills'), 'outside its own folder');
        }
        $this->serve(self::MARKET, 'e');
        $this->answers['https://codeload.github.com/ada/skills/tar.gz/'.str_repeat('e', 40)] = self::tar(self::MARKET, str_repeat('f', 40));
        $this->refused(fn () => $this->qm->sources->look('ada/skills'), 'another commit');
        $this->answers['https://codeload.github.com/ada/skills/tar.gz/'.str_repeat('e', 40)] = substr(self::tar(self::MARKET, str_repeat('e', 40)), 0, 300);
        $this->refused(fn () => $this->qm->sources->look('ada/skills'), 'damaged');
    }

    public function testABranchIsAskedForAsABranchAndAnotherRepositoryUnderTheSameNameIsNoticed(): void
    {
        $this->serve(self::MARKET, 'a');
        $id = $this->qm->sources->import('ada/skills', str_repeat('a', 40), ['plugins/apples'])['packages'][0]['package_id'];
        $this->assertContains('https://api.github.com/repos/ada/skills/git/ref/heads/main', $this->askedFor(fn () => $this->qm->sources->look('ada/skills')));
        $tag = 'https://api.github.com/repos/ada/skills/git/';
        $this->answers[$tag.'ref/tags/v1'] = ['object' => ['type' => 'tag', 'sha' => 't1']];
        $this->answers[$tag.'tags/t1'] = ['object' => ['type' => 'commit', 'sha' => str_repeat('a', 40)]];
        $this->assertSame(str_repeat('a', 40), $this->qm->sources->look('ada/skills', 'v1')['commit']);
        $this->refused(fn () => $this->qm->sources->look('ada/skills', 'nope'), 'no branch or tag');
        $this->as($this->tom);
        $this->denied(fn () => $this->qm->sources->look('ada/skills', 'v1'));
        $this->as($this->mia);
        $this->assertSame(str_repeat('a', 40), $this->qm->sources->look('ada/skills', 'v1')['commit'], 'whoever may add packages somewhere');
        $this->as($this->root);
        $this->serve(self::MARKET, 'b');
        $this->answers['https://api.github.com/repos/ada/skills']['id'] = 78;
        $this->refused(fn () => $this->qm->sources->checkPackage($id, true), 'Another repository has this address');
        $this->assertStringContainsString('Another repository', $this->s->package($id)['trouble']);
        $this->answers['https://api.github.com/repos/ada/skills']['private'] = true;
        $this->refused(fn () => $this->qm->sources->look('ada/skills'), 'Only public');
        $this->refused(fn () => $this->qm->sources->look('ada/other'), 'no public repository');
    }

    private function askedFor(callable $work): array
    {
        $this->asked = [];
        $work();
        return $this->asked;
    }

    public function testOneSkillLongNamesAndOneFolder(): void
    {
        $long = 'kit/graft/'.str_repeat('a-long-folder-name/', 6).'x.md';
        $this->serve(['kit/prune/SKILL.md' => "---\nname: prune\ndescription: d\n---\n", 'kit/graft/SKILL.md' => "---\nname: graft\ndescription: d\n---\n", $long => 'deep', 'other/x' => 'y'], 'a');
        $look = $this->qm->sources->look('https://github.com/ada/skills/tree/main/kit');
        $this->assertSame([['kit', ['graft', 'prune']]], array_map(static fn (array $p): array => [$p['name'], array_column($p['skills'], 'name')], $look['packages']));
        $this->assertContains('skills/'.substr($long, 4), array_column($look['packages'][0]['files'], 'path'));
        $this->assertStringContainsString('no such folder', $this->qm->sources->look('ada/skills', '', 'nothing')['packages'][0]['problem']);
    }

    /** @param array<string, string> $files */
    private static function zip(array $files, ?string $link = null): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'qmz');
        $zip = new ZipArchive();
        $zip->open($file, ZipArchive::OVERWRITE);
        foreach ($files as $path => $text) {
            $zip->addFromString($path, $text);
            $zip->setExternalAttributesName($path, ZipArchive::OPSYS_UNIX, (str_ends_with($path, '.sh') ? 0100755 : 0100644) << 16);
        }
        if ($link !== null) {
            $zip->addFromString($link, '/etc/passwd');
            $zip->setExternalAttributesName($link, ZipArchive::OPSYS_UNIX, 0120777 << 16);
        }
        $zip->close();
        $bytes = (string) file_get_contents($file);
        unlink($file);
        return base64_encode($bytes);
    }

    public function testAZipBecomesAPackage(): void
    {
        if (!class_exists(ZipArchive::class)) {
            $this->markTestSkipped('no zip here');
        }
        $made = $this->s->createFromArchive('apples', self::zip(['prune/SKILL.md' => self::skill(), 'prune/run.sh' => 'echo', '__MACOSX/prune/._SKILL.md' => 'x', 'prune/.DS_Store' => 'x']));
        $files = $this->s->version($made['package']['id'], 1)['files'];
        $this->assertSame([['skills/prune/SKILL.md', false], ['skills/prune/run.sh', true]], array_map(static fn (array $f): array => [$f['path'], $f['executable']], $files));
        $this->refused(fn () => $this->s->createFromArchive('b', self::zip(['SKILL.md' => self::skill()], 'notes.md')), 'holds a link');
        $this->refused(fn () => $this->s->createFromArchive('b', self::zip(['../evil/SKILL.md' => 'x'])), 'outside its own folder');
        $this->refused(fn () => $this->s->createFromArchive('b', base64_encode('no zip')), 'not a zip file');
        $this->refused(fn () => $this->s->createFromArchive('b', '***'), 'base64');
        $this->refused(fn () => $this->s->createFromArchive('b', self::zip(['SKILL.md' => str_repeat('a', 2_100_000)])), 'up to 2 MB');
    }
}
