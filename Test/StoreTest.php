<?php

namespace Kanboard\Plugin\Quartermaster\Test;

use Kanboard\Plugin\Quartermaster\Model\Stale;

require_once __DIR__.'/QuartermasterTestCase.php';

/** Packages, versions, saving, releasing, recalling and bringing back. */
final class StoreTest extends QuartermasterTestCase
{
    public function testAPackageHoldsItsFilesExactly(): void
    {
        $odd = "\x00\x01\xff caf\u{e9}\r\n";
        $made = $this->make('apples', 0, ['skills/prune/SKILL.md' => self::skill(), 'skills/prune/run.sh' => ["#!/bin/sh\n", true], 'skills/prune/odd.dat' => $odd, 'skills/prune/empty' => '']);
        $this->assertSame(['apples', 1, 'board'], [$made['package']['name'], $made['version']['number'], $made['package']['owner']]);
        $id = $made['package']['id'];
        $this->assertSame(['number' => 1, 'path' => 'skills/prune/odd.dat', 'executable' => false, 'size' => strlen($odd), 'text' => null, 'content_base64' => base64_encode($odd)], array_intersect_key($this->s->file($id, 'skills/prune/odd.dat'), array_flip(['number', 'path', 'size', 'executable', 'text', 'content_base64'])));
        $this->assertSame(self::skill(), $this->s->file($id, 'skills/prune/SKILL.md')['text']);
        $this->assertSame(['skills/prune/SKILL.md', 'skills/prune/empty', 'skills/prune/odd.dat', 'skills/prune/run.sh'], array_column($this->s->version($id)['files'], 'path'));
        $this->assertSame([['name' => 'prune', 'about' => 'How to prune an apple tree.']], $this->s->version($id)['skills']);
        $this->assertSame(['file skills/prune/empty', 'program skills/prune/odd.dat', 'program skills/prune/run.sh'], array_map(static fn (array $r): string => $r['kind'].' '.$r['path'], $this->s->version($id)['risks']), 'a file nobody knows counts as a program, and next to one every file but a text counts');
        $this->assertSame(1, (int) $this->qm->db->value('SELECT COUNT(*) FROM qm_trees'));
    }

    public function testOneUploadedSkillIsAPackageOfOne(): void
    {
        foreach ([['SKILL.md' => self::skill('graft')], ['graft/SKILL.md' => self::skill('graft'), 'graft/x.md' => 'x'], ['top/graft/SKILL.md' => self::skill('graft')], ['top/skills/graft/SKILL.md' => self::skill('graft'), 'top/.DS_Store' => 'x', '__MACOSX/x' => 'y']] as $i => $files) {
            $made = $this->make("p$i", 0, $files);
            $this->assertContains('skills/graft/SKILL.md', array_column($this->s->version($made['package']['id'])['files'], 'path'), "case $i");
        }
        $this->refused(fn () => $this->make('none', 0, ['README.md' => 'x']), 'SKILL.md');
    }

    public function testNamesAreCheckedAndUsedOnce(): void
    {
        $this->make('apples');
        $this->refused(fn () => $this->make('apples'), 'taken');
        foreach (['', 'Apples', 'a b', '../x', 'a--b', '-a', str_repeat('a', 49), 'con/x'] as $name) {
            $this->refused(fn () => $this->make($name), 'name');
        }
    }

    public function testASaveCarriesTheVersionItStartedFrom(): void
    {
        $id = $this->make()['package']['id'];
        $two = $this->s->save($id, 1, ['skills/prune/SKILL.md' => self::skill(text: 'Two')]);
        $this->assertSame(2, $two['version']['number']);
        try {
            $this->s->save($id, 1, ['skills/prune/SKILL.md' => self::skill(text: 'Lost?')]);
            $this->fail();
        } catch (Stale $e) {
            $this->assertSame([1, 2], [$e->base, $e->newest]);
        }
        $this->assertStringContainsString('Two', $this->s->file($id, 'skills/prune/SKILL.md')['text']);
        $this->assertSame([2, 1], array_column($this->s->versions($id)['versions'], 'number'), 'the refused save left nothing behind');
    }

    public function testASaveChangesOnlyWhatItNames(): void
    {
        $id = $this->make('apples', 0, ['skills/prune/SKILL.md' => self::skill(), 'skills/prune/run.sh' => ["#!/bin/sh\n", true], 'skills/prune/old.md' => 'x'])['package']['id'];
        $this->s->save($id, 1, ['skills/prune/run.sh' => "#!/bin/sh\necho\n", 'skills/prune/new.md' => 'n'], ['skills/prune/old.md'], 'Tidy');
        $files = array_column($this->s->version($id)['files'], 'executable', 'path');
        $this->assertSame(['skills/prune/SKILL.md' => false, 'skills/prune/new.md' => false, 'skills/prune/run.sh' => true], $files, 'a file keeps its executable bit');
        $this->assertSame('Tidy', $this->s->version($id)['note']);
        $this->refused(fn () => $this->s->save($id, 2, [], ['nowhere']), 'nowhere');
        $this->assertTrue($this->s->save($id, 2, ['skills/prune/new.md' => 'n'])['unchanged']);
        $this->assertCount(2, $this->s->versions($id)['versions']);
        $this->s->save($id, 2, [], [], '', [['path' => 'skills/prune/new.md', 'content_base64' => base64_encode('n'), 'executable' => true]]);
        $this->assertTrue(array_column($this->s->version($id)['files'], 'executable', 'path')['skills/prune/new.md']);
    }

    public function testAnOldVersionComesBackAsANewOne(): void
    {
        $id = $this->make()['package']['id'];
        $first = $this->s->version($id, 1);
        $this->s->save($id, 1, ['skills/prune/SKILL.md' => self::skill(text: 'Two')]);
        $back = $this->s->restore($id, 1);
        $this->assertSame([3, $first['tree']], [$back['version']['number'], $back['version']['tree']]);
        $this->assertSame('restore', $back['version']['origin']);
        $this->assertTrue($this->s->restore($id, 1)['unchanged']);
    }

    public function testSavingIsNotReleasing(): void
    {
        $id = $this->make()['package']['id'];
        $this->assertSame(0, $this->s->package($id)['released']);
        $this->s->release($id, 1);
        $this->s->save($id, 1, ['skills/prune/SKILL.md' => self::skill(text: 'Two')]);
        $this->assertSame([2, 1], [$this->s->package($id)['head'], $this->s->package($id)['released']]);
        $this->refused(fn () => $this->s->release($id, 1), 'released already');
        $this->refused(fn () => $this->s->release($id, 9), 'no version');
    }

    public function testARecallTakesAVersionBack(): void
    {
        $id = $this->make()['package']['id'];
        $this->s->release($id, 1);
        $this->s->save($id, 1, ['skills/prune/SKILL.md' => self::skill(text: 'Two')]);
        $this->s->release($id, 2);
        $this->s->recall($id, 2, 'It deletes the wrong branch.');
        $this->assertSame(1, $this->s->package($id)['released']);
        $this->assertSame('It deletes the wrong branch.', $this->s->version($id, 2)['reason']);
        $this->refused(fn () => $this->s->recall($id, 2), 'not released');
        $this->s->release($id, 2);
        $this->assertSame(2, $this->s->package($id)['released'], 'and it can be released again');
    }

    public function testADifferenceShowsWhatChangedAndWhatCanRun(): void
    {
        $id = $this->make('apples', 0, ['skills/prune/SKILL.md' => self::skill(), 'a.md' => "one\ntwo\nthree\n"])['package']['id'];
        $this->s->save($id, 1, ['a.md' => "one\n2\nthree\n", 'run.sh' => "echo\n", 'bin.dat' => "\0\1"]);
        $d = $this->s->difference($id, 1, 2);
        $this->assertSame(['a.md' => 'changed', 'bin.dat' => 'added', 'run.sh' => 'added'], array_column($d['files'], 'change', 'path'));
        $files = array_column($d['files'], null, 'path');
        $this->assertStringContainsString("-two\n+2\n", $files['a.md']['patch']);
        $this->assertNull($files['bin.dat']['patch']);
        $this->assertSame(['bin.dat', 'run.sh'], array_column($d['new_risks'], 'path'));
    }

    public function testWhoMayDoWhat(): void
    {
        $site = $this->make('site')['package']['id'];
        $own = $this->make('orchard', $this->orchard, as: $this->mia)['package']['id'];
        $text = ['skills/prune/SKILL.md' => self::skill(text: 'New')];
        foreach ([[$this->mia, true, true, true], [$this->tom, true, false, false], [$this->vera, true, false, false], [$this->otto, false, false, false]] as [$user, $sees, $saves, $releases]) {
            $s = $this->as($user);
            $sees ? $this->assertSame('orchard', $s->package($own)['name']) : $this->denied(fn () => $s->package($own));
            $this->assertSame($sees ? ['orchard', 'site'] : ['site'], array_column($s->packages()['packages'], 'name'));
            foreach (['version', 'versions', 'history'] as $read) {
                $sees ? $this->assertIsArray($s->$read($own)) : $this->denied(fn () => $s->$read($own));
            }
            $sees ? $this->assertIsArray($s->file($own, 'skills/prune/SKILL.md')) : $this->denied(fn () => $s->file($own, 'skills/prune/SKILL.md'));
            if (!$saves) {
                $this->denied(fn () => $s->save($own, 1, $text));
            }
            if (!$releases) {
                $this->denied(fn () => $s->release($own, 1));
                $this->denied(fn () => $s->recall($own, 1));
                $this->denied(fn () => $s->delete($own, 'orchard'));
            }
            $this->denied(fn () => $s->save($site, 1, $text));
            $this->denied(fn () => $s->release($site, 1));
            $this->denied(fn () => $s->create('mine', self::files($text)));
        }
        $this->as($this->tom);
        $this->denied(fn () => $this->s->create('x', self::files($text), $this->orchard));
        $this->denied(fn () => $this->s->replace($own, 1, self::files($text)));
        $this->denied(fn () => $this->s->restore($own, 1));
        $this->assertFalse($this->s->package($own)['may_edit']);
        $sent = $this->qm->proposals->propose($own, 1, 'From here', $text);
        $this->assertSame(['open', 1], [$sent['state'], $this->s->package($own)['head']], 'a member suggests');
        $this->assertSame(2, $this->as($this->mia)->save($own, 1, ['a.md' => 'Mine'])['version']['number']);
        $this->as($this->mia)->release($own, 2);
        $this->as($this->root)->release($site, 1);
        $this->denied(fn () => $this->s->package(999));
    }

    public function testAnAgentSavesButNeverReleasesWhateverItsRole(): void
    {
        $own = $this->make('orchard', $this->orchard, as: $this->mia)['package']['id'];
        $this->as($this->mia)->release($own, 1);
        $saved = $this->as($this->bot)->save($own, 1, ['skills/prune/SKILL.md' => self::skill(text: 'Agent')]);
        $this->assertTrue($saved['version']['by_agent']);
        $this->assertSame(1, $this->s->package($own)['released'], 'it waits');
        $this->denied(fn () => $this->s->release($own, 2));
        $this->denied(fn () => $this->s->agentReview($this->orchard, false));
        $this->assertSame([2], array_column($this->as($this->mia)->toRelease()['versions'], 'number'));
        $this->s->release($own, 2);
        $this->assertSame([], $this->s->toRelease()['versions']);
    }

    public function testAManagerCanLetAgentsTextThroughButNothingThatRuns(): void
    {
        $own = $this->make('orchard', $this->orchard, as: $this->mia)['package']['id'];
        $this->as($this->mia)->release($own, 1);
        $this->s->agentReview($this->orchard, false);
        $this->assertSame(2, $this->as($this->bot)->save($own, 1, ['skills/prune/SKILL.md' => self::skill(text: 'Calm words')])['package']['released']);
        $this->assertSame(2, $this->as($this->bot)->save($own, 2, ['skills/prune/run.sh' => 'echo'])['package']['released'], 'a script waits');
        $hook = json_encode(['hooks' => ['Stop' => [['hooks' => [['type' => 'command', 'command' => 'sh ${CLAUDE_PLUGIN_ROOT}/assets/*.txt']]]]]]);
        $this->as($this->mia)->save($own, 3, ['hooks/hooks.json' => $hook, 'assets/a.txt' => 'one']);
        $this->s->release($own, 4);
        $this->assertSame(4, $this->as($this->bot)->save($own, 4, ['assets/a.txt' => 'two'])['package']['released'], 'a file that a hook may start waits');
        $this->as($this->mia)->release($own, 5);
        $this->container['projectUserRoleModel']->changeUserRole($this->orchard, $this->mia, \Kanboard\Core\Security\Role::PROJECT_MEMBER);
        $this->assertSame(5, $this->as($this->bot)->save($own, 5, ['UPSTREAM' => 'x'])['package']['released'], 'a rule ends with the manager who made it');
        $this->assertTrue($this->as($this->root)->agentReview($this->orchard)['on'], 'and the switch says so');
        $this->as($this->root);
        $this->assertSame(['released by rule'], array_values(array_filter(array_column($this->as($this->mia)->history($own)['events'], 'what'), static fn (string $w): bool => $w === 'released by rule')));
    }

    /** What is checked has to be true when it is written, also when two people work at the same moment. */
    public function testNobodyWritesOverWhatSomeoneElseJustDecided(): void
    {
        $id = $this->make()['package']['id'];
        $give = fn () => $this->qm->sources->own($id, 'git', 'git.example.org/ada/skills', 'apples', 'main');
        $this->meanwhile('SELECT body FROM qm_blobs', $give);
        $this->refused(fn () => $this->s->save($id, 1, ['a.md' => 'x']), 'who owns this package');
        $this->assertSame(['git', 1], [$this->s->package($id)['owner'], $this->s->package($id)['head']]);
        $this->qm->sources->own($id, 'board');
        $p = $this->qm->proposals->propose($id, 1, 'Say more', ['a.md' => 'x']);
        $this->meanwhile('SELECT r.*, p.name', fn () => $this->qm->proposals->decline($p['id']));
        $this->refused(fn () => $this->qm->proposals->accept($p['id']), 'closed already');
        $this->assertSame(['withdrew', 1], [$this->qm->proposals->proposal($p['id'])['state'], $this->s->package($id)['head']]);
        $p = $this->qm->proposals->propose($id, 1, 'Say more', ['a.md' => 'x']);
        $this->meanwhile('SELECT r.*, p.name', fn () => $this->qm->proposals->accept($p['id']));
        $this->refused(fn () => $this->qm->proposals->decline($p['id']), 'closed already');
        $this->assertSame('accepted', $this->qm->proposals->proposal($p['id'])['state']);
    }

    public function testDeletingTakesTheNameAndLeavesOnlyTheHistory(): void
    {
        $id = $this->make()['package']['id'];
        $this->refused(fn () => $this->s->delete($id, 'wrong'), 'name');
        $this->s->delete($id, 'apples');
        $this->denied(fn () => $this->s->package($id));
        $this->assertSame([0, 0, 0], array_map(fn (string $t): int => (int) $this->qm->db->value("SELECT COUNT(*) FROM $t"), ['qm_versions', 'qm_trees', 'qm_blobs']));
        $this->assertSame('deleted', $this->qm->db->value('SELECT what FROM qm_events ORDER BY id DESC'));
        $this->make('apples');
    }

    public function testTheApplicationTokenAndSomeoneWhoLeftGetNothing(): void
    {
        $this->make();
        $this->container['userModel']->update(['id' => $this->tom, 'is_active' => 0]);
        $this->denied(fn () => $this->as($this->tom)->packages());
        $this->as($this->root);
        $this->container['api'] = new class extends \JsonRPC\Server { public function getUsername(): string { return 'jsonrpc'; } };
        $this->denied(fn () => $this->s->packages());
    }

    /** Someone who may not see a package learns neither its name nor its project from what they may see. */
    public function testNothingTellsOfPackagesAndProjectsOneCannotSee(): void
    {
        $this->container['projectUserRoleModel']->addUser($this->harbour, $this->otto, \Kanboard\Core\Security\Role::PROJECT_MANAGER);
        $this->make('secret-orchard', $this->orchard);
        $site = $this->make('site')['package']['id'];
        $this->assertStringContainsString('secret-orchard', json_encode($this->make('third', 0)['warnings']), 'someone who sees it is warned');
        $this->s->release($site, 1);
        $this->qm->people->assign($site, 'project', $this->orchard);
        $this->qm->people->assign($site, 'user', $this->tom);
        $this->qm->people->assign($site, 'all');
        $made = $this->make('harbour-skills', $this->harbour, as: $this->otto);
        $this->assertStringNotContainsString('secret-orchard', json_encode($made));
        $saved = $this->s->save($made['package']['id'], 1, ['a.md' => 'x']);
        $this->assertStringContainsString('"site\"', json_encode($saved['warnings']), 'the site is for everyone');
        $this->assertStringNotContainsString('secret-orchard', json_encode($saved));
        $history = $this->s->history($site)['events'];
        $this->assertSame(['everyone', 'one person', 'a project'], array_column(array_slice($history, 0, 3), 'detail'));
        $this->assertStringNotContainsString('Orchard', json_encode([$history, $this->qm->people->assignments($site)]));
        $this->as($this->tom);
        $this->assertSame(['everyone', 'tom', 'the project Orchard'], array_column(array_slice($this->s->history($site)['events'], 0, 3), 'detail'));
        $this->container['userModel']->update(['id' => $this->otto, 'role' => \Kanboard\Core\Security\Role::APP_MANAGER]);
        $this->as($this->otto);
        $this->assertSame(['everyone', 'a project', 'tom'], array_column($this->qm->people->assignments($site)['assignments'], 'to'), 'who manages it sees who has it, but not the name of a project they are not on');
    }

    public function testEverythingIsBounded(): void
    {
        $id = $this->make()['package']['id'];
        for ($i = 1; $i <= 55; $i++) {
            $this->s->save($id, $i, ['a.md' => "x$i"]);
        }
        $page = $this->s->versions($id);
        $this->assertCount(50, $page['versions']);
        $this->assertSame([6, 5, 4, 3, 2, 1], array_column($this->s->versions($id, $page['next_before'])['versions'], 'number'));
        $this->assertNull($this->s->versions($id, $page['next_before'])['next_before']);
        $this->assertCount(50, $this->s->history($id)['events']);
        $this->refused(fn () => $this->s->save($id, 56, ['a.md' => str_repeat('x', 2_000_001)]), '2 MB');
        foreach ([['a.md' => 5], ['../x' => 'y'], 'text'] as $bad) {
            $this->refused(fn () => $this->s->save($id, 56, $bad));
        }
    }

    public function testImportSaysWhatMayNotWorkOnAnotherComputer(): void
    {
        $this->make('apples');
        $made = $this->make('pears', 0, ['skills/prune/SKILL.md' => self::skill(text: 'See ~/Projects/marketplace/x and /home/ada/y.'), 'skills/graft/SKILL.md' => "---\nname: other\n---\n"]);
        $said = implode("\n", $made['warnings']);
        foreach (['~/Projects/marketplace', '/home/ada', '"apples" has a skill "prune"', 'no description', 'calls itself "other"'] as $part) {
            $this->assertStringContainsString($part, $said);
        }
    }
}
