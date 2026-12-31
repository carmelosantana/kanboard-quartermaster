<?php

namespace Kanboard\Plugin\Quartermaster\Test;

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Http\Response;
use Kanboard\Plugin\Quartermaster\Controller\QuartermasterController;
use Kanboard\Plugin\Quartermaster\Controller\QuartermasterSaveController;
use ReflectionClass;
use ReflectionMethod;

require_once __DIR__.'/QuartermasterTestCase.php';

/** Every page as each kind of person, and every change with and without its safeguards. */
final class PageTest extends QuartermasterTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        set_error_handler(static function (int $level, string $text, string $file, int $line): bool {
            if ((error_reporting() & $level) === 0) {
                return true; // written with @
            }
            throw new \ErrorException($text, 0, $level, $file, $line);
        }, E_WARNING | E_NOTICE);
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        parent::tearDown();
    }

    /** Runs one action. @return array{html: string, to: string, json: mixed, status: int} */
    private function visit(string $class, string $action, array $query = [], ?array $post = null, bool $token = true, array $files = []): array
    {
        // A browser sends text, whatever it is.
        $text = static function (array $values) use (&$text): array { return array_map(static fn (mixed $v): mixed => is_array($v) ? $text($v) : (string) $v, $values); };
        [$query, $post] = [$text($query), $post === null ? null : $text($post)];
        $post !== null && $token && $post += ['csrf_token' => $this->container['token']->getCSRFToken()];
        unset($this->container['request']); // the last visit used it
        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => $post === null ? 'GET' : 'POST', 'PHP_SELF' => '/index.php', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'], $query, $post ?? [], $files);
        $got = ['html' => '', 'to' => '', 'json' => null, 'status' => 0];
        $response = $this->createMock(Response::class);
        $response->method('html')->willReturnCallback(static function (string $html) use (&$got): void { $got['html'] = $html; });
        $response->method('redirect')->willReturnCallback(static function (string $to) use (&$got): void { $got['to'] = $to; });
        $response->method('json')->willReturnCallback(static function (array $data, int $status = 200) use (&$got): void { [$got['json'], $got['status']] = [$data, $status]; });
        $response->method('send')->willReturnCallback(static function () : void {});
        $this->container['response'] = $response;
        (new $class($this->container))->$action();
        $this->assertStringNotContainsString(' onclick', $got['html']);
        $this->assertStringNotContainsString('<script', $got['html']);
        $this->assertDoesNotMatchRegularExpression('/&lt;(?:b|code|time|span|a)[ &]/', $got['html'], 'markup shown as text');
        return $got;
    }

    private function look(string $action, array $query = []): string
    {
        return $this->visit(QuartermasterController::class, $action, $query)['html'];
    }

    private function act(string $action, array $post = [], array $files = []): array
    {
        return $this->visit(QuartermasterSaveController::class, $action, [], $post, true, $files);
    }

    private function flash(): string
    {
        return $this->container['flash']->getMessage('success').$this->container['flash']->getMessage('failure');
    }

    /** @return list<string> */
    private static function actions(string $class): array
    {
        return array_values(array_map(static fn (ReflectionMethod $m): string => $m->name, array_filter((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC), static fn (ReflectionMethod $m): bool => $m->class === $class)));
    }

    /** A package for everyone, released, with a second version saved by the agent of Orchard. */
    private function orchard(): int
    {
        $id = $this->make('grafts', $this->orchard, ['skills/graft/SKILL.md' => self::skill('graft'), 'skills/graft/cut.sh' => ["#!/bin/sh\necho cut\n", true]], $this->mia)['package']['id'];
        $this->s->release($id, 1);
        $this->qm->people->assign($id, 'project', $this->orchard);
        return $id;
    }

    public function testEveryChangeNeedsPostAndToken(): void
    {
        $this->as($this->root);
        foreach (self::actions(QuartermasterSaveController::class) as $action) {
            foreach ([[null, false], [[], false]] as [$post, $token]) {
                try {
                    $this->visit(QuartermasterSaveController::class, $action, [], $post, $token);
                    $this->fail($action.' ran without its safeguard.');
                } catch (AccessForbiddenException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    public function testEveryPageOpensForThoseWhoMaySeeItAndForNobodyElse(): void
    {
        $id = $this->orchard();
        $this->as($this->tom);
        $suggestion = $this->qm->proposals->propose($id, 1, 'Sharper', self::files(['skills/graft/SKILL.md' => self::skill('graft', 'Use a sharp knife.')]))['id'];
        $pages = [
            'index' => [], 'waiting' => [], 'add' => [], 'package' => ['package_id' => $id], 'file' => ['package_id' => $id, 'path' => 'skills/graft/SKILL.md'],
            'compare' => ['package_id' => $id, 'from' => 0, 'to' => 1], 'decide' => ['package_id' => $id, 'version' => 1], 'proposal' => ['proposal_id' => $suggestion], 'project' => ['project_id' => $this->orchard], 'history' => ['package_id' => $id],
        ];
        $this->assertSame([], array_values(array_diff(self::actions(QuartermasterController::class), array_keys($pages), ['download', 'read', 'computers'])), 'a page without a test');
        foreach ([$this->mia, $this->tom, $this->root] as $who) {
            $this->as($who);
            foreach ($pages as $action => $query) {
                $this->assertStringContainsString('data-qm-page="'.$action.'"', $this->look($action, $query), $action);
            }
        }
        $this->as($this->otto);
        foreach (['package', 'file', 'compare', 'decide', 'proposal', 'project', 'history'] as $action) {
            try {
                $this->look($action, $pages[$action]);
                $this->fail($action.' opened for a stranger.');
            } catch (AccessForbiddenException|PageNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertStringNotContainsString('grafts', $this->look('index'));
        foreach (['read', 'download'] as $action) {
            try {
                $this->look($action, ['package_id' => $id, 'path' => 'skills/graft/SKILL.md']);
                $this->fail($action.' answered a stranger.');
            } catch (AccessForbiddenException|PageNotFoundException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertStringContainsString('action=waiting', $to = $this->visit(QuartermasterController::class, 'computers')['to']);
        $this->assertStringEndsWith('#computers', $to);
    }

    /** One way in for those who may add, and none that ends in a refusal for the others. */
    public function testOnlyThoseWhoMayAddAreOfferedTo(): void
    {
        $this->assertStringContainsString('data-qm-drop', $this->look('index'));
        $this->as($this->tom);
        $page = $this->look('index');
        $this->assertStringNotContainsString('data-qm-drop', $page);
        $this->assertStringNotContainsString('action=add', $page);
    }

    public function testTheLibraryIsFilteredByOwnerAndWords(): void
    {
        $git = $this->make('apples')['package']['id'];
        $this->make('pears', 0, ['skills/pick/SKILL.md' => self::skill('pick')]);
        $this->qm->sources->own($git, 'git', 'git.example.com/ada/skills', 'apples', 'main');
        $shown = fn (array $query): array => preg_match_all('/data-qm-package="([a-z]+)"/', $this->look('index', $query), $m) ? $m[1] : [];
        $this->assertSame(['apples', 'pears'], $shown([]));
        $this->assertSame(['apples'], $shown(['owner' => 'git']));
        $this->assertSame(['pears'], $shown(['owner' => 'board']));
        $this->assertSame(['pears'], $shown(['search' => 'pick']));
        $this->assertSame(['apples', 'pears'], $shown(['owner' => 'nobody']));
    }

    public function testSkillTextIsNeverMarkup(): void
    {
        $evil = '<img src=x onerror=alert(1)>';
        $id = $this->make('apples', 0, ['skills/prune/SKILL.md' => "---\nname: prune\ndescription: $evil\n---\n$evil\n", 'skills/prune/x.sh' => ["#!/bin/sh\n$evil\n", true]])['package']['id'];
        $this->s->release($id, 1);
        $this->qm->people->assign($id, 'all');
        foreach ([['index', []], ['package', ['package_id' => $id]], ['file', ['package_id' => $id, 'path' => 'skills/prune/SKILL.md']], ['compare', ['package_id' => $id]], ['decide', ['package_id' => $id, 'version' => 1]], ['waiting', []]] as [$action, $query]) {
            $this->assertStringNotContainsString('<img', $this->look($action, $query), $action);
        }
        $this->assertStringContainsString('&lt;img', $this->look('decide', ['package_id' => $id, 'version' => 1]));
    }

    public function testAYesOnThePageCoversWhatRuns(): void
    {
        $id = $this->orchard();
        $this->as($this->tom);
        $page = $this->look('decide', ['package_id' => $id, 'version' => 1]);
        $this->assertStringContainsString('cut.sh', $page);
        $tree = $this->s->version($id, 1)['tree'];
        $this->assertStringContainsString($tree, $page);
        $this->act('decide', ['package_id' => $id, 'version' => 1, 'tree' => str_repeat('0', 64), 'answer' => 'yes']);
        $this->assertSame([], array_filter([$this->qm->people->set($this->tom)['entries'][0]['install']]));
        $this->act('decide', ['package_id' => $id, 'version' => 1, 'tree' => $tree, 'answer' => 'yes', 'auto_shown' => '1', 'auto' => '1']);
        $this->assertSame(1, $this->qm->people->set($this->tom)['entries'][0]['install']['version']);
        $this->assertTrue($this->qm->people->updatesByItself($this->tom, $id));
        $this->as($this->bot);
        $this->expectException(AccessForbiddenException::class);
        $this->act('decide', ['package_id' => $id, 'version' => 1, 'tree' => $tree, 'answer' => 'yes']);
    }

    /** Next to a script only the texts are words. The page says so without calling a picture a program. */
    public function testAChangedFileNextToAScriptIsToldApartFromAProgram(): void
    {
        $id = $this->make('apples', 0, ['skills/prune/SKILL.md' => self::skill(), 'run.sh' => 'echo', 'assets/a.txt' => 'one'])['package']['id'];
        $this->s->release($id, 1);
        $this->qm->people->assign($id, 'all');
        $this->qm->people->decideHere($id, 1, $this->s->version($id, 1)['tree'], true);
        $this->s->save($id, 1, ['assets/a.txt' => 'two', 'a.md' => 'words']);
        $this->assertStringContainsString('1 file that something in it can start or read is new or changed.', $this->look('waiting'), 'to release');
        $this->s->release($id, 2);
        foreach (['waiting' => [], 'decide' => ['package_id' => $id, 'version' => 2], 'compare' => ['package_id' => $id, 'from' => 1, 'to' => 2]] as $action => $query) {
            $page = $this->look($action, $query);
            $this->assertStringContainsString('1 file that something in it can start or read is new or changed', $page, $action);
            $this->assertStringNotContainsString('new thing can run', $page, $action);
        }
        $this->assertStringContainsString('1 thing in it can run.', $this->look('package', ['package_id' => $id]));
    }

    public function testASuggestionForGitSaysHowItGetsThere(): void
    {
        $contents = ['skills/prune/SKILL.md' => self::skill(), 'a.md' => "one\n"];
        $tree = \Kanboard\Plugin\Quartermaster\Model\Tree::of(array_map(static fn (string $t): array => [$t, false], $contents));
        $id = $this->qm->sources->push(['name' => 'apples', 'repo' => 'git.example.org/ada/skills', 'path' => 'apples', 'ref' => 'main', 'commit' => str_repeat('a', 40), 'files' => $tree->files, 'contents' => array_column(array_map(static fn (string $t): array => [hash('sha256', $t), base64_encode($t)], $contents), 1, 0)])['package_id'];
        $p = $this->qm->proposals->propose($id, 1, 'Two', ['a.md' => "two\n"]);
        $page = $this->look('proposal', ['proposal_id' => $p['id']]);
        $this->assertStringContainsString('git apply', $page);
        $this->assertStringContainsString('+two', $page);
        $this->assertStringNotContainsString('quartermaster propose', $page, 'only the computer it came from can do that');
        $this->s->release($id, 1);
        $this->qm->people->assign($id, 'all');
        $this->qm->people->decideHere($id, 1, $tree->hash, true);
        $back = $this->qm->proposals->sendBack(['package_id' => $id, 'base' => 1, 'title' => 'Three', 'files' => ['a.md' => "three\n"]], 'Laptop');
        $this->assertStringContainsString('quartermaster propose apples --into', $this->look('proposal', ['proposal_id' => $back['id']]));
        $long = $this->qm->proposals->propose($id, 1, 'Long', ['b.md' => str_repeat("line\n", 100_000)]);
        $this->assertStringContainsString('Too long for this page', $this->look('proposal', ['proposal_id' => $long['id']]));
    }

    public function testSeveralAtOnceKeepTheirOwnSetting(): void
    {
        $a = $this->make('apples')['package']['id'];
        $b = $this->make('pears', 0, ['skills/pick/SKILL.md' => self::skill('pick')])['package']['id'];
        foreach ([$a, $b] as $id) {
            $this->s->release($id, 1);
            $this->qm->people->assign($id, 'all');
        }
        $this->as($this->tom);
        $this->qm->people->byItselfHere($a, true);
        $page = $this->look('waiting');
        $this->assertStringContainsString('name="yes['.$a.'-1]" value="'.$this->s->version($a, 1)['tree'].'"', $page);
        $this->assertStringContainsString('apples v1, pears v1', $page, 'the button names what it takes');
        $this->act('accept', ['yes' => [$a.'-1' => $this->s->version($a, 1)['tree'], $b.'-1' => $this->s->version($b, 1)['tree']]]);
        $this->assertSame([], $this->qm->people->waitingFor($this->tom));
        $this->assertTrue($this->qm->people->updatesByItself($this->tom, $a));
        $this->assertFalse($this->qm->people->updatesByItself($this->tom, $b));
    }

    /** What can run is never one of several: not on the page, and not when it is sent anyway. */
    public function testOneButtonTakesNothingThatCanRun(): void
    {
        $words = $this->make('apples')['package']['id'];
        $this->s->release($words, 1);
        $this->qm->people->assign($words, 'all');
        $runs = $this->orchard();
        $this->as($this->tom);
        $page = $this->look('waiting');
        $this->assertStringContainsString('name="yes['.$words.'-1]"', $page);
        $this->assertStringNotContainsString('name="yes['.$runs.'-1]"', $page);
        $this->act('accept', ['yes' => [$words.'-1' => $this->s->version($words, 1)['tree'], $runs.'-1' => $this->s->version($runs, 1)['tree']]]);
        $this->assertCount(2, $this->qm->people->waitingFor($this->tom), 'all or none');
        $this->assertStringContainsString('look at it by itself', $this->flash());
    }

    public function testANoSaysWhyToThoseWhoManageIt(): void
    {
        $id = $this->orchard();
        $this->as($this->tom);
        $page = $this->look('waiting');
        $this->assertStringContainsString('First install', $page);
        $this->assertMatchesRegularExpression('~Reason \(optional\)<textarea name="reason"[^>]*>~', $page);
        $this->assertDoesNotMatchRegularExpression('~<textarea name="reason"[^>]* required~', $page);
        $this->act('decide', ['package_id' => $id, 'version' => 1, 'tree' => $this->s->version($id, 1)['tree'], 'answer' => 'no', 'reason' => '']);
        $this->assertStringContainsString('<div>Declined</div>', $this->look('waiting'), 'a no needs no reason');
        $this->act('decide', ['package_id' => $id, 'version' => 1, 'tree' => $this->s->version($id, 1)['tree'], 'answer' => 'no', 'reason' => 'It <u>cuts</u> too much.']);
        $page = $this->look('waiting');
        $this->assertStringContainsString('It &lt;u&gt;cuts&lt;/u&gt; too much.', str_replace('&amp;', '&', $page), 'one\'s own answer');
        $this->assertStringNotContainsString('data-qm="waiting"', $page);
        $this->as($this->mia);
        $this->assertStringContainsString('too much.', $this->look('package', ['package_id' => $id]));
        $this->as($this->ada());
        $this->assertStringNotContainsString('too much.', $this->look('package', ['package_id' => $id]), 'a member does not read it');
    }

    /** Another member of Orchard, who manages nothing. */
    private function ada(): int
    {
        $id = (int) $this->container['userModel']->create(['username' => 'ada2', 'name' => 'Ada Two', 'password' => 'secret-word']);
        $this->container['projectUserRoleModel']->addUser($this->orchard, $id, \Kanboard\Core\Security\Role::PROJECT_MEMBER);
        return $id;
    }

    // The editor

    private function send(string $action, int $id, int $base, array $changes, string $note = ''): array
    {
        return $this->act($action, ['package_id' => $id, 'base' => $base, 'note' => $note, 'changes' => json_encode($changes)]);
    }

    public function testTheEditorSavesAllItsChangesAsOneVersion(): void
    {
        $id = $this->make('apples', 0, ['skills/prune/SKILL.md' => self::skill(), 'skills/prune/old.md' => "one\r\ntwo\r\n", 'skills/prune/run.sh' => ["#!/bin/sh\n", true], 'skills/prune/gone.md' => 'x', 'skills/prune/apple.png' => "\x89PNG\r\n\0\xff"])['package']['id'];
        $got = $this->send('saveAll', $id, 1, ['files' => [
            ['path' => 'skills/prune/more/pear.png', 'from' => 'skills/prune/apple.png'],
            ['path' => 'skills/prune/more/new.md', 'from' => 'skills/prune/old.md', 'content' => "one\nthree\n"], ['path' => 'skills/prune/go.sh', 'from' => 'skills/prune/run.sh'],
            ['path' => 'skills/prune/added.md', 'content' => 'New.'], ['path' => 'skills/prune/dot.bin', 'content_base64' => base64_encode("\0\1")],
        ], 'leave_out' => ['skills/prune/old.md', 'skills/prune/run.sh', 'skills/prune/gone.md', 'skills/prune/apple.png']], 'All of it');
        $this->assertSame(200, $got['status'], json_encode($got['json']));
        $this->assertStringContainsString('action=package', $got['json']['to']);
        $version = $this->s->version($id);
        $this->assertSame([2, 'All of it'], [$version['number'], $version['note']]);
        $this->assertSame(['skills/prune/SKILL.md', 'skills/prune/added.md', 'skills/prune/dot.bin', 'skills/prune/go.sh', 'skills/prune/more/new.md', 'skills/prune/more/pear.png'], array_column($version['files'], 'path'));
        $this->assertSame("\x89PNG\r\n\0\xff", base64_decode($this->s->file($id, 'skills/prune/more/pear.png')['content_base64']), 'a moved picture is the same');
        $this->assertTrue($this->s->file($id, 'skills/prune/go.sh')['executable'], 'a moved program still runs');
        $this->assertSame("one\r\nthree\r\n", $this->s->file($id, 'skills/prune/more/new.md')['text'], 'lines end the way they did');
    }

    public function testTheEditorKeepsItsTextWhenSomeoneSavedFirst(): void
    {
        $id = $this->orchard();
        $this->as($this->bot)->save($id, 1, ['skills/graft/more.md' => 'More.']);
        $this->as($this->mia);
        $got = $this->send('saveAll', $id, 1, ['files' => [['path' => 'skills/graft/mine.md', 'content' => 'Mine.']]]);
        $this->assertSame(409, $got['status']);
        $this->assertSame(['base' => 1, 'newest' => 2, 'by' => $this->s->version($id, 2)['author']], $got['json']['stale']);
        $this->assertSame(2, $this->s->package($id)['head']);
        $got = $this->send('saveAll', $id, 2, ['files' => [['path' => '../out.md', 'content' => 'Mine.']]]);
        $this->assertSame(400, $got['status']);
        $this->assertNotSame('', $got['json']['problem']);
        $this->assertSame(400, $this->act('saveAll', ['package_id' => $id, 'base' => 2, 'changes' => '{"files":'])['status'], 'cut off on the way');
        $this->assertSame(2, $this->s->package($id)['head']);
    }

    public function testTheEditorSuggestsWhereThisPersonMayNotSave(): void
    {
        $id = $this->orchard();
        $this->as($this->tom);
        $got = $this->send('saveAll', $id, 1, ['files' => [['path' => 'skills/graft/mine.md', 'content' => 'Mine.']]], 'Mine');
        $this->assertStringContainsString('action=proposal', $got['json']['to']);
        $this->assertSame(1, $this->s->package($id)['head']);
        $this->as($this->otto);
        $this->expectException(AccessForbiddenException::class);
        $this->send('saveAll', $id, 1, ['files' => [['path' => 'skills/graft/mine.md', 'content' => 'Mine.']]]);
    }

    public function testTheEditorShowsWhatItsChangesDoBeforeASave(): void
    {
        $id = $this->make('apples', 0, ['skills/prune/SKILL.md' => self::skill()])['package']['id'];
        $got = $this->send('preview', $id, 1, ['files' => [['path' => 'skills/prune/b.sh', 'content' => "#!/bin/sh\n<i>x</i>\n", 'executable' => true]]]);
        $this->assertSame([200, 1], [$got['status'], $got['json']['files']]);
        $this->assertStringContainsString('1 new thing can run.', $got['json']['html']);
        $this->assertStringContainsString('&lt;i&gt;', $got['json']['html']);
        $this->assertStringNotContainsString('<i>x', $got['json']['html']);
        $this->assertSame(1, $this->s->package($id)['head'], 'nothing is saved');
    }

    /**
     * A draft names files by the ones they were, so a few bytes can ask for as much as there is. Whoever may read a
     * package may ask, and what is asked for is counted before any of it is copied.
     */
    public function testADraftIsCountedBeforeAnythingIsCopied(): void
    {
        $big = str_repeat('a', 1_000_000);
        $id = $this->make('apples', 0, ['skills/prune/SKILL.md' => self::skill(), 'assets/notes.txt' => $big, 'assets/lines.txt' => str_repeat("\r\n", 140_000), 'assets/links.md' => str_repeat("curl https://a.b/c\n", 50_000)])['package']['id'];
        $copies = static fn (int $many, string $from, array $more = []): array => array_map(static fn (int $i): array => ['path' => "assets/copy$i.txt", 'from' => $from] + $more, range(1, $many));
        $large = 'A package can be up to 10 MB.';
        $many = 'A package can have up to 1,000 files.';
        $cut = 'The changes did not arrive whole. Try again.';
        $tiny = static fn (string $one, int $many): string => substr(str_repeat($one.',', $many), 0, -1);
        $new = static fn (int $many, array $file): array => array_map(static fn (int $i): array => ['path' => "assets/new$i.txt"] + $file, range(1, $many));
        $send = function (array|string $changes, int $most) use ($id): array {
            $got = [];
            $changes = is_string($changes) ? $changes : json_encode($changes);
            foreach (['preview', 'saveAll'] as $action) {
                $this->container['memoryCache']->flush();
                $before = memory_get_usage();
                memory_reset_peak_usage();
                $got[] = $this->act($action, ['package_id' => $id, 'base' => 1, 'changes' => $changes]);
                $this->assertLessThan($most, (memory_get_peak_usage() - $before) / 1e6, 'MB, '.$action.' of '.substr($changes, 0, 80));
            }
            return $got;
        };
        $this->as($this->otto);
        foreach ([
            [['files' => $copies(200, 'assets/notes.txt')], 5, $large],
            [['files' => $copies(1000, 'assets/notes.txt')], 5, $large],
            [['files' => $copies(1001, 'skills/prune/SKILL.md')], 5, $many],
            // not too much by itself, but with what is there already
            [['files' => $copies(8, 'assets/notes.txt')], 20, $large],
            // what is sent along costs what the request itself did, and no more
            [['files' => $new(11, ['content' => $big])], 25, $large],
            [['files' => $new(11, ['content_base64' => base64_encode($big)])], 40, $large],
            [['files' => $copies(8, 'assets/lines.txt', ['content' => str_repeat("\n", 1_300_000)])], 25, $large],
            [['files' => $copies(3, 'assets/lines.txt', ['content' => str_repeat("\n", 1_300_000)])], 25, 'A file is larger than 2 MB'],
            // very small things take far more memory than their text
            ['{"files":['.$tiny('{"a":1}', 1_000_000).']}', 5, $many],
            ['{"files":['.$tiny('[]', 1_000_000).']}', 5, $many],
            ['{"files":[],"leave_out":['.$tiny('"a"', 1_000_000).']}', 5, $many],
            ['{"files":[{"path":"\\\\","content":"'.str_repeat('\\"{[,', 100_000).'"},'.$tiny('{"a":"\\\\"}', 100_000).']}', 5, $many],
        ] as [$changes, $most, $says]) {
            foreach ($send($changes, $most) as $got) {
                $this->assertSame(400, $got['status']);
                $this->assertStringContainsString($says, $got['json']['problem']);
            }
        }
        foreach ([
            'as large as it may be' => [...$copies(6, 'assets/notes.txt'), ['path' => 'assets/copy.md', 'from' => 'assets/links.md']],
            'as many as there may be' => $copies(990, 'skills/prune/SKILL.md'),
            'nothing but brackets' => $new(1, ['content' => str_repeat('{[,"\\', 50_000)]),
            'all of it new' => [['path' => 'assets/notes.txt', 'from' => 'assets/notes.txt', 'content' => str_repeat('b', 1_900_000)], ['path' => 'assets/more.txt', 'content' => str_repeat("c\n", 900_000)]],
        ] as $what => $files) {
            [$preview, $saved] = $send(['files' => $files], 45);
            $this->assertSame(200, $preview['status'], $what.': '.($preview['json']['problem'] ?? ''));
            $this->assertSame(count($files), $preview['json']['files'], $what);
            $what === 'all of it new' ? $this->assertStringContainsString('up to 3 MB', $saved['json']['problem']) : $this->assertStringContainsString('action=proposal', $saved['json']['to'] ?? '', $what);
        }
    }

    public function testTheEditorReadsAVersionAndAFile(): void
    {
        $id = $this->orchard();
        $this->as($this->tom);
        $read = fn (array $more = []): array => $this->visit(QuartermasterController::class, 'read', ['package_id' => $id] + $more)['json'];
        $this->assertSame([1, ['skills/graft/SKILL.md', 'skills/graft/cut.sh']], [$read()['number'], array_column($read()['files'], 'path')]);
        $file = $read(['path' => 'skills/graft/cut.sh', 'version' => 1]);
        $this->assertSame(["#!/bin/sh\necho cut\n", true], [$file['text'], $file['executable']]);
        $this->assertArrayNotHasKey('content_base64', $file);
    }

    public function testRestoringWhatGitOwnsIsASuggestion(): void
    {
        $id = $this->make('apples', 0, ['skills/prune/SKILL.md' => self::skill(), 'a.md' => 'one'])['package']['id'];
        $this->s->save($id, 1, ['a.md' => 'two', 'b.md' => 'more']);
        $this->qm->sources->own($id, 'git', 'git.example.com/ada/skills', 'apples', 'main');
        $this->assertStringContainsString('Propose restore', $this->look('package', ['package_id' => $id]));
        $this->assertStringContainsString('action=proposal', $this->act('restore', ['package_id' => $id, 'version' => 1])['to']);
        $this->assertSame(2, $this->s->package($id)['head']);
        $made = $this->qm->proposals->proposals($id)['proposals'][0];
        $this->assertSame(['a.md', 'b.md'], array_column($this->qm->proposals->proposal($made['id'])['files'], 'path'));
    }

    public function testASaveOnAnOldVersionGivesTheTextBack(): void
    {
        $id = $this->make()['package']['id'];
        $path = 'skills/prune/SKILL.md';
        $this->act('save', ['package_id' => $id, 'base' => 1, 'path' => $path, 'was' => $path, 'text' => self::skill('prune', 'First.')]);
        $this->assertSame(2, $this->s->package($id)['head']);
        $page = $this->act('save', ['package_id' => $id, 'base' => 1, 'path' => $path, 'was' => $path, 'text' => self::skill('prune', 'My own words.')]);
        $this->assertSame('', $page['to']);
        $this->assertStringContainsString('My own words.', $page['html']);
        $this->assertStringContainsString('First.', $page['html'], 'what the other one saved');
        $this->assertStringContainsString('name="base" value="2"', $page['html']);
        $this->assertSame(2, $this->s->package($id)['head']);
        $this->act('save', ['package_id' => $id, 'base' => 2, 'path' => $path, 'was' => $path, 'text' => self::skill('prune', 'My own words.')]);
        $this->assertStringContainsString('My own words.', $this->s->file($id, $path)['text']);
    }

    public function testAnUnusableTextIsGivenBackToo(): void
    {
        $id = $this->make()['package']['id'];
        $page = $this->act('save', ['package_id' => $id, 'base' => 1, 'path' => '../out.md', 'was' => '', 'text' => 'Long work.']);
        $this->assertStringContainsString('Long work.', $page['html']);
        $this->assertSame(1, $this->s->package($id)['head']);
    }

    public function testFilesAreRenamedLeftOutAndKeepTheirLines(): void
    {
        $id = $this->make('apples', 0, ['skills/prune/SKILL.md' => self::skill(), 'skills/prune/notes.md' => "one\ntwo\n", 'skills/prune/run.sh' => ["#!/bin/sh\n", true]])['package']['id'];
        // A browser sends a textarea with CRLF.
        $this->act('save', ['package_id' => $id, 'base' => 1, 'path' => 'skills/prune/more/notes.md', 'was' => 'skills/prune/notes.md', 'text' => "one\r\nthree\r\n"]);
        $this->assertSame("one\nthree\n", $this->s->file($id, 'skills/prune/more/notes.md')['text']);
        $this->assertNotContains('skills/prune/notes.md', array_column($this->s->version($id)['files'], 'path'));
        $this->act('leaveOut', ['package_id' => $id, 'base' => 2, 'path' => 'skills/prune/more/notes.md']);
        $this->assertSame(['skills/prune/SKILL.md', 'skills/prune/run.sh'], array_column($this->s->version($id)['files'], 'path'));
        $this->act('save', ['package_id' => $id, 'base' => 3, 'path' => 'skills/prune/run.sh', 'was' => 'skills/prune/run.sh', 'text' => "#!/bin/sh\ntrue\n", 'executable' => '1']);
        $this->assertTrue($this->s->file($id, 'skills/prune/run.sh')['executable']);
    }

    public function testEditingWhatGitOwnsMakesASuggestion(): void
    {
        $id = $this->make('apples', 0, ['skills/prune/SKILL.md' => self::skill(), 'skills/prune/notes.md' => "one\n"])['package']['id'];
        $this->qm->sources->own($id, 'git', 'git.example.com/ada/skills', 'apples', 'main');
        $page = $this->look('file', ['package_id' => $id, 'path' => 'skills/prune/notes.md']);
        $this->assertStringContainsString('git.example.com/ada/skills', $page);
        $to = $this->act('save', ['package_id' => $id, 'base' => 1, 'path' => 'skills/prune/words.md', 'was' => 'skills/prune/notes.md', 'text' => "one\n", 'note' => 'Better name'])['to'];
        $this->assertStringContainsString('action=proposal', $to);
        $p = $this->qm->proposals->proposals($id)['proposals'][0];
        $this->assertSame('Better name', $p['title']);
        $page = $this->look('proposal', ['proposal_id' => $p['id']]);
        $this->assertStringContainsString('skills/prune/notes.md', $page);
        $this->assertStringContainsString('skills/prune/words.md', $page);
        $this->assertStringContainsString('git apply', $page);
        $this->assertSame(1, $this->s->package($id)['head']);
    }

    public function testUploadsTakeFilesFoldersAndZips(): void
    {
        $tmp = sys_get_temp_dir().'/qm-page-'.bin2hex(random_bytes(4));
        mkdir($tmp);
        try {
            file_put_contents("$tmp/a", self::skill('graft'));
            file_put_contents("$tmp/b", "notes\n");
            $files = ['files' => ['name' => ['SKILL.md', 'notes.md'], 'full_path' => ['graft/SKILL.md', 'graft/refs/notes.md'], 'type' => ['', ''], 'tmp_name' => ["$tmp/a", "$tmp/b"], 'error' => [0, 0], 'size' => [filesize("$tmp/a"), 6]]];
            $this->act('add', ['name' => 'grafts', 'project_id' => '0'], $files);
            $id = $this->qm->packages->named('grafts')['id'];
            $this->assertSame(['skills/graft/SKILL.md', 'skills/graft/refs/notes.md'], array_column($this->s->version($id)['files'], 'path'), $this->flash());

            $zip = new \ZipArchive();
            $zip->open("$tmp/z.zip", \ZipArchive::CREATE);
            $zip->addFromString('skills/graft/more.md', "more\n");
            $zip->close();
            $archive = ['archive' => ['name' => 'z.zip', 'type' => 'application/zip', 'tmp_name' => "$tmp/z.zip", 'error' => 0, 'size' => filesize("$tmp/z.zip")]];
            $this->act('upload', ['package_id' => $id, 'base' => 1], $archive);
            $this->assertCount(3, $this->s->version($id)['files'], $this->flash());
            // "In a folder" puts them there, and "everything" takes the upload as the whole package.
            $one = ['files' => ['name' => ['notes.md'], 'full_path' => ['notes.md'], 'type' => [''], 'tmp_name' => ["$tmp/b"], 'error' => [0], 'size' => [6]]];
            $this->act('upload', ['package_id' => $id, 'base' => 2, 'folder' => 'skills/graft/deep'], $one);
            $this->assertContains('skills/graft/deep/notes.md', array_column($this->s->version($id)['files'], 'path'));
            $this->act('upload', ['package_id' => $id, 'base' => 3, 'whole' => '1'], $files);
            $this->assertCount(2, $this->s->version($id)['files']);
            // PHP drops files above its limit without a word, so a full list is refused.
            $many = (int) ini_get('max_file_uploads');
            $files = ['files' => ['name' => array_fill(0, $many, 'x.md'), 'full_path' => array_map(static fn (int $i): string => "x$i.md", range(1, $many)), 'type' => array_fill(0, $many, ''), 'tmp_name' => array_fill(0, $many, "$tmp/b"), 'error' => array_fill(0, $many, 0), 'size' => array_fill(0, $many, 6)]];
            $this->act('upload', ['package_id' => $id, 'base' => 4], $files);
            $this->assertSame(4, $this->s->package($id)['head']);
            $this->assertStringContainsString('zip', $this->flash());
        } finally {
            array_map(unlink(...), glob("$tmp/*"));
            rmdir($tmp);
        }
    }

    public function testAProjectPageSaysWhatDeliversNothingAndTakesBackOnlyItsOwn(): void
    {
        $id = $this->make('grafts', $this->orchard, [], $this->mia)['package']['id'];
        $wide = $this->make('apples', 0, ['skills/pick/SKILL.md' => self::skill('pick')])['package']['id'];
        $this->s->release($wide, 1);
        $everyone = $this->qm->people->assign($wide, 'all')['assignments'][0]['id'];
        $this->as($this->mia);
        $this->act('give', ['package_id' => $id, 'scope' => 'project', 'target' => $this->orchard, 'back' => 'project']);
        $page = $this->look('project', ['project_id' => $this->orchard]);
        $this->assertStringContainsString('Nobody gets it yet: no version is released.', $page);
        $this->assertStringContainsString('name="assignment_id"', $page);
        $this->assertStringNotContainsString('name="assignment_id" value="'.$everyone.'"', $page);
        // Asked anyway, it is refused: that one is not the project's.
        try {
            $this->act('takeBack', ['assignment_id' => $everyone, 'back' => 'project', 'target' => $this->orchard]);
            $this->fail('A project manager took back what everyone has.');
        } catch (AccessForbiddenException) {
            $this->assertCount(1, $this->qm->people->assignments($wide)['assignments']);
        }
        // What an agent saved shows only where the package is.
        $this->s->release($id, 1);
        $this->assertStringContainsString('data-qm-person="waiting"', $this->look('project', ['project_id' => $this->orchard]));
        $this->as($this->tom);
        $this->assertStringNotContainsString('data-qm-person', $this->look('project', ['project_id' => $this->orchard]), 'a member does not see what the others said');
        $this->as($this->bot)->save($id, 1, self::files(['skills/prune/SKILL.md' => self::skill('prune', 'By a robot.')]));
        $this->as($this->mia);
        $this->assertStringContainsString('data-qm-release="'.$id.'"', $this->look('project', ['project_id' => $this->orchard]));
        $this->container['projectUserRoleModel']->addUser($this->harbour, $this->mia, \Kanboard\Core\Security\Role::PROJECT_MANAGER);
        $this->as($this->mia);
        $this->assertStringNotContainsString('data-qm-release', $this->look('project', ['project_id' => $this->harbour]));
    }

    public function testLinksNameTheAddressTheQuestionCameTo(): void
    {
        $at = function (string $host, string $set = ''): string {
            unset($this->container['request'], $this->container['helper']);
            $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'GET', 'PHP_SELF' => '/kb/index.php', 'HTTP_HOST' => $host]);
            $this->container->register(new \Kanboard\ServiceProvider\HelperProvider());
            $this->container['configModel']->save(['application_url' => $set]);
            $this->container['memoryCache']->flush();
            return $this->qm->link('waiting');
        };
        $this->assertStringStartsWith('http://board.test:8443/kb/?controller=QuartermasterController', $at('board.test:8443'));
        $this->assertStringStartsWith('http://localhost/', $at('evil.test/"><b>'));
        $this->assertStringStartsWith('https://work.example.org/kb/?controller=', $at('10.0.0.2', 'https://work.example.org/kb/'));
    }

    public function testReleasingRecallingRestoringAndDeleting(): void
    {
        $id = $this->make()['package']['id'];
        $this->s->save($id, 1, self::files(['skills/prune/SKILL.md' => self::skill('prune', 'Two.')]));
        $this->act('release', ['package_id' => $id, 'version' => 2]);
        $this->assertSame(2, $this->s->package($id)['released']);
        $this->act('recall', ['package_id' => $id, 'version' => 2, 'reason' => 'Too short']);
        $this->assertSame(0, $this->s->package($id)['released']);
        $this->act('restore', ['package_id' => $id, 'version' => 1]);
        $this->assertSame(3, $this->s->package($id)['head']);
        $this->act('agents', ['package_id' => $id, 'which' => 'only', 'agents' => ['claude', 'codex']]);
        $this->assertSame(['only' => ['claude', 'codex'], 'not' => []], $this->s->package($id)['agents']);
        $this->act('delete', ['package_id' => $id, 'name' => 'pears']);
        $this->assertNotNull($this->qm->packages->named('apples'));
        $this->act('delete', ['package_id' => $id, 'name' => 'apples']);
        $this->assertNull($this->qm->packages->named('apples'));
    }

    public function testMyComputersInTheWordsOfTheStates(): void
    {
        $id = $this->make()['package']['id'];
        $this->s->release($id, 1);
        $this->qm->people->assign($id, 'all');
        $this->as($this->tom);
        $page = $this->act('invite', ['name' => 'Laptop'])['html'];
        $this->assertMatchesRegularExpression('/[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}/', $page);
        $this->assertStringContainsString('enrol', $page);
        $made = $this->qm->devices->create('Desk');
        $this->assertStringContainsString('Desk', $page = $this->look('waiting'));
        $this->assertStringNotContainsString('data-state="current"', $page, 'a computer that never spoke is not current');
        $this->now += 200 * 3600;
        $this->assertStringContainsString('data-state="unseen"', $this->look('waiting'));
        $this->act('rename', ['device_id' => $made['device_id'], 'name' => 'Desk two']);
        $this->assertStringContainsString('Desk two', $this->look('waiting'));
        $this->act('letPush', ['device_id' => $made['device_id'], 'on' => '1']);
        $this->assertTrue($this->qm->devices->mine()['devices'][0]['may_push']);
        $this->act('letPush', ['device_id' => $made['device_id'], 'on' => '0']);
        $this->assertFalse($this->qm->devices->mine()['devices'][0]['may_push']);
        $this->act('revoke', ['device_id' => $made['device_id']]);
        $this->assertSame([], $this->qm->devices->mine()['devices']);
    }
}
