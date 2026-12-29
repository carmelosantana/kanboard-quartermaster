<?php

namespace Kanboard\Plugin\Quartermaster\Test;

require_once __DIR__.'/QuartermasterTestCase.php';

use Kanboard\Plugin\Quartermaster\Model\Tree;

/** Packages Git owns: how a copy arrives, what may change it, and how a suggestion gets back. */
final class SourcesTest extends QuartermasterTestCase
{
    /** What a client sends for a commit. */
    private static function commit(array $files, string $commit = 'a', array $more = []): array
    {
        $contents = array_map(static fn (string $text): array => [$text, false], $files);
        $tree = Tree::of($contents);
        return $more + ['name' => 'apples', 'repo' => 'git.example.org/ada/skills', 'path' => 'plugins/apples', 'ref' => 'main', 'commit' => str_repeat($commit, 40), 'files' => $tree->files, 'note' => 'Prune later',
            'contents' => array_column(array_map(static fn (string $text): array => [hash('sha256', $text), base64_encode($text)], $files), 1, 0)];
    }

    private const FILES = ['skills/prune/SKILL.md' => "---\nname: prune\ndescription: d\n---\nCut.\n", 'README.md' => "Apples\n"];

    private function pushed(array $files = self::FILES, string $commit = 'a'): int
    {
        return $this->qm->sources->push(self::commit($files, $commit))['package_id'];
    }

    public function testACheckoutSendsOnlyWhatTheBoardMissesAndReleasesNothing(): void
    {
        $body = self::commit(self::FILES);
        $first = $this->qm->sources->push(['contents' => []] + $body);
        $this->assertSame(['needs', 2, ''], [$first['state'], count($first['missing']), $first['last_commit']]);
        $done = $this->qm->sources->push($body);
        $this->assertSame(['new', 1], [$done['state'], $done['version']]);
        $view = $this->s->package($done['package_id']);
        $this->assertSame(['git', 0, 'git.example.org/ada/skills, folder plugins/apples, branch main'], [$view['owner'], $view['released'], $view['source']['label']]);
        $this->assertSame('same', $this->qm->sources->push(self::commit(self::FILES, 'b'))['state'], 'another commit with the same files');
        $next = self::commit(['README.md' => "Pears\n"] + self::FILES, 'c');
        $this->assertSame([[hash('sha256', "Pears\n")], str_repeat('b', 40)], array_values(array_intersect_key($this->qm->sources->push(['contents' => []] + $next), ['missing' => 1, 'last_commit' => 1])));
        $this->assertSame(2, $this->qm->sources->push($next)['version']);
        $this->assertSame(str_repeat('c', 40), $this->s->version($done['package_id'], 2)['commit']);
    }

    public function testADamagedOrMislaidPushIsRefused(): void
    {
        $body = self::commit(self::FILES);
        $body['contents'][array_key_first($body['contents'])] = base64_encode('other');
        $this->refused(fn () => $this->qm->sources->push($body), 'damaged');
        $this->refused(fn () => $this->qm->sources->push(self::commit(['prune/SKILL.md' => 'x', 'graft/SKILL.md' => 'y'])), 'not laid out');
        $this->refused(fn () => $this->qm->sources->push(self::commit(self::FILES, 'a', ['commit' => 'main'])), 'full id');
        $this->refused(fn () => $this->qm->sources->push(self::commit(self::FILES, 'a', ['repo' => 'https://tok@git.example.org/x'])), 'by host and path');
        $this->refused(fn () => $this->qm->sources->push(['files' => [['../x', false, 1, str_repeat('a', 64)]]] + self::commit(self::FILES)), 'cannot be used');
    }

    public function testOnlyItsOwnSourceChangesAPackage(): void
    {
        $id = $this->pushed();
        $this->refused(fn () => $this->s->save($id, 1, ['README.md' => 'x']), 'Git owns this package');
        $this->refused(fn () => $this->qm->sources->push(self::commit(self::FILES, 'b', ['repo' => 'git.example.org/eve/skills'])), 'comes from another place');
        $this->make('pears');
        $this->refused(fn () => $this->qm->sources->push(self::commit(self::FILES, 'b', ['name' => 'pears'])), 'The board owns');
        $this->as($this->tom);
        $this->denied(fn () => $this->qm->sources->push(self::commit(['README.md' => 'x'] + self::FILES, 'b')));
        $this->denied(fn () => $this->qm->sources->push(self::commit(self::FILES, 'b', ['name' => 'new'])));
        $new = ['contents' => []] + self::commit(self::FILES, 'b', ['name' => 'new', 'project_id' => $this->orchard]);
        $this->denied(fn () => $this->qm->sources->push($new));
        $this->as($this->mia);
        $this->assertSame('needs', $this->qm->sources->push($new)['state'], 'a manager may in their project');
    }

    public function testChangingTheOwnerIsRecordedAndAsksEveryoneAgain(): void
    {
        $id = $this->pushed();
        $this->s->release($id, 1);
        $this->qm->people->assign($id, 'all');
        $this->as($this->tom);
        $this->qm->people->decideHere($id, 1, $this->s->version($id, 1)['tree'], true, true);
        $this->as($this->bot);
        $this->denied(fn () => $this->qm->sources->own($id, 'board'));
        $this->as($this->root);
        $this->refused(fn () => $this->qm->sources->own($id, 'git', 'git.example.org/ada/skills', 'plugins/apples', 'main'), 'like that already');
        $this->assertSame('board', $this->qm->sources->own($id, 'board')['owner']);
        $this->s->save($id, 1, ['README.md' => 'Calm words']);
        $this->s->release($id, 2);
        $this->assertSame(1, $this->qm->people->set($this->tom)['entries'][0]['install']['version']);
        $this->as($this->tom);
        $this->assertSame(['The board owns this package now.'], $this->qm->people->waiting()['packages'][0]['new_origin']);
        $this->assertStringContainsString('to the board', $this->s->history($id)['events'][2]['detail']);
        $this->as($this->root);
        $this->qm->sources->own($id, 'git', 'git.example.org/ada/skills', 'plugins/apples', 'main');
        $this->assertSame('new', $this->qm->sources->push(self::commit(['README.md' => 'From Git again'] + self::FILES, 'd'))['state']);
    }

    public function testASuggestionForGitClosesWhenGitHasIt(): void
    {
        $upstream = "repo https://git.example.org/eve/graft\nfrom kit\ncommit ".str_repeat('e', 40)."\n".hash('sha256', 'x').' skills/graft/SKILL.md'."\n";
        $files = self::FILES + ['skills/graft/SKILL.md' => "---\nname: graft\ndescription: d\n---\nJoin.\n", 'UPSTREAM' => $upstream];
        $id = $this->pushed($files);
        $this->as($this->bot);
        $new = ['skills/prune/SKILL.md' => str_replace('Cut.', 'Cut in winter.', $files['skills/prune/SKILL.md']), 'skills/graft/SKILL.md' => str_replace('Join.', 'Join in spring.', $files['skills/graft/SKILL.md'])];
        $p = $this->qm->proposals->propose($id, 1, 'Say when', $new);
        $this->assertSame([true, 'open', false, true], [$p['by_agent'], $p['state'], $p['may_decide'], $p['may_withdraw']]);
        $this->assertSame([['https://git.example.org/eve/graft', ['kit/graft/SKILL.md'], true], ['git.example.org/ada/skills', ['plugins/apples/skills/prune/SKILL.md'], false]], array_map(static fn (array $x): array => [$x['repo'], $x['files'], $x['copied']], $p['patches']));
        $this->assertStringContainsString('+Cut in winter.', $p['patches'][1]['patch']);
        $this->assertSame($p['id'], $this->qm->proposals->propose($id, 1, 'Say when', $new)['id'], 'the same again is the same suggestion');
        $this->as($this->root);
        $this->refused(fn () => $this->qm->proposals->accept($p['id']), 'Git owns this package');
        $this->pushed(['skills/prune/SKILL.md' => $new['skills/prune/SKILL.md']] + $files, 'b');
        $this->assertSame('open', $this->qm->proposals->proposal($p['id'])['state'], 'only half of it is there');
        $this->pushed(['README.md' => 'Also this'] + $new + $files, 'c');
        $this->assertSame('merged', $this->qm->proposals->proposal($p['id'])['state']);
    }

    public function testASuggestionForTheBoardIsTakenOverByAManager(): void
    {
        $id = $this->make('orchard', $this->orchard, ['skills/prune/SKILL.md' => self::skill(), 'a.md' => "one\n", 'b.md' => "one\n"], $this->mia)['package']['id'];
        $this->as($this->tom);
        $p = $this->qm->proposals->propose($id, 1, 'Better', ['a.md' => "two\n"], ['b.md']);
        $this->denied(fn () => $this->qm->proposals->accept($p['id']));
        $this->as($this->otto);
        $this->denied(fn () => $this->qm->proposals->proposal($p['id']));
        $this->assertSame([], $this->qm->proposals->proposals()['proposals']);
        $this->as($this->mia)->save($id, 1, ['c.md' => 'else']);
        $done = $this->qm->proposals->accept($p['id']);
        $this->assertSame([3, 'accepted'], [$done['version'], $done['proposal']['state']]);
        $this->assertSame(['a.md', 'c.md', 'skills/prune/SKILL.md'], array_column($this->s->version($id, 3)['files'], 'path'));
        $this->assertSame(['tom', 'saved'], [$this->s->version($id, 3)['author'], $this->s->version($id, 3)['state']]);
        $this->as($this->tom);
        $p = $this->qm->proposals->propose($id, 3, 'Again', ['a.md' => "three\n"]);
        $this->as($this->mia)->save($id, 3, ['a.md' => "four\n"]);
        $this->assertSame(['a.md'], $this->qm->proposals->proposal($p['id'])['conflicts']);
        $this->refused(fn () => $this->qm->proposals->accept($p['id']), 'Both sides changed');
        $this->as($this->tom);
        $this->assertSame('withdrew', $this->qm->proposals->decline($p['id'])['state']);
        $this->refused(fn () => $this->qm->proposals->propose($id, 4, 'Nothing', []), 'Nothing is different');
    }

    public function testLeavingOutAndRenamingAreListedAndAnOldBaseIsMarked(): void
    {
        $id = $this->pushed(self::FILES + ['old.md' => 'Same', 'gone.md' => 'x']);
        $p = $this->qm->proposals->propose($id, 1, 'Tidy', ['new.md' => 'Same'], ['old.md', 'gone.md']);
        $this->assertSame([['gone.md', 'gone'], ['new.md', 'added'], ['old.md', 'gone']], array_map(static fn (array $f): array => [$f['path'], $f['change']], $p['files']));
        $this->assertFalse($p['on_old_version']);
        $this->pushed(['README.md' => 'Newer'] + self::FILES + ['old.md' => 'Same', 'gone.md' => 'x'], 'b');
        $again = $this->qm->proposals->proposal($p['id']);
        $this->assertSame([true, 1, 2], [$again['on_old_version'], $again['base'], $again['newest']]);
    }

    public function testWhatComesBackFromAComputerIsASuggestionThatAManagerTakesOver(): void
    {
        $board = $this->make('orchard', $this->orchard, ['skills/prune/SKILL.md' => self::skill(), 'a.md' => "one\n"], $this->mia)['package']['id'];
        $this->as($this->mia)->release($board, 1);
        $accept = fn (int $id) => $this->qm->people->decideHere($id, 1, $this->s->version($id, 1)['tree'], true);
        $accept($board);
        $this->s->save($board, 1, ['b.md' => 'other']);
        $body = ['package_id' => $board, 'base' => 1, 'title' => 'Better', 'files' => [['path' => 'a.md', 'content' => "two\n"]]];
        $r = $this->qm->proposals->sendBack($body, 'Laptop');
        $this->assertSame(['suggestion', 2], [$r['kind'], $this->s->package($board)['head']]);
        $this->assertSame(3, $this->qm->proposals->accept($r['id'])['version'], 'on top of the newest');
        $this->assertSame(['a.md', 'b.md', 'skills/prune/SKILL.md'], array_column($this->s->version($board, 3)['files'], 'path'));
        $this->as($this->tom);
        $this->denied(fn () => $this->qm->proposals->sendBack($body, 'Phone'));
        $this->as($this->root);
        $git = $this->pushed();
        $this->s->release($git, 1);
        $accept($git);
        $r = $this->qm->proposals->sendBack(['package_id' => $git, 'base' => 1, 'title' => 'x', 'files' => [['path' => 'README.md', 'content' => 'y']]], 'Laptop');
        $this->assertSame(['suggestion', 'git.example.org/ada/skills', str_repeat('a', 40)], [$r['kind'], $r['patches'][0]['repo'], $r['commit']]);
        $this->qm->proposals->decline($r['id'], 'No');
        $this->assertNotContains($r['id'], array_column($this->qm->proposals->proposals()['proposals'], 'id'), 'it leaves the list');
    }
}
