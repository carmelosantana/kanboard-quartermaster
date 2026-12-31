<?php

namespace Kanboard\Plugin\Quartermaster\Test;

require_once __DIR__.'/QuartermasterTestCase.php';

use Kanboard\Core\Http\Router;
use Kanboard\Plugin\Quartermaster\Model\Store;
use Kanboard\Plugin\Quartermaster\Net\Entrance;

/** What a computer gets to see through the door, and what others see of it. */
final class DevicesTest extends QuartermasterTestCase
{
    /** @return array{int, array} status and answer */
    private function ask(string $what, string $token = '', ?array $body = null, array $get = []): array
    {
        $server = ['REQUEST_METHOD' => $body === null ? 'GET' : 'POST', 'HTTP_X_QUARTERMASTER_TOKEN' => $token];
        $this->container['userSession']->initialize(['id' => 0, 'username' => '', 'role' => '']);
        $answer = $this->qm->door->answer($server, ['quartermaster' => $what] + $get, static fn (int $most): string => $body === null ? '' : Store::json($body));
        return [$answer['status'], json_decode($answer['body'], true)];
    }

    /** tom has the package on offer and said yes. @return array{int, string} package, token */
    private function ready(): array
    {
        $id = $this->make()['package']['id'];
        $this->s->release($id, 1);
        $this->qm->people->assign($id, 'all');
        $this->as($this->tom);
        $this->qm->people->decideHere($id, 1, $this->s->version($id, 1)['tree'], true);
        return [$id, $this->qm->devices->create('Laptop')['token']];
    }

    /** Very small things take fifty times the memory of their text. Anyone at all may ask to enrol, so this is counted first. */
    public function testABodyOfVerySmallThingsIsCountedBeforeItIsRead(): void
    {
        $token = $this->ready()[1];
        $many = substr(str_repeat('{"a":1},', 1_000_000), 0, -1);
        foreach (['enrol' => '', 'report' => $token, 'files' => $token] as $what => $as) {
            $server = ['REQUEST_METHOD' => 'POST', 'HTTP_X_QUARTERMASTER_TOKEN' => $as];
            foreach (['{"packages":['.$many.']}', '{"code":"x","hashes":['.substr(str_repeat('"a",', 2_000_000), 0, -1).']}'] as $body) {
                $before = memory_get_usage();
                memory_reset_peak_usage();
                $answer = $this->qm->door->answer($server, ['quartermaster' => $what], static fn (int $most): string => substr($body, 0, $most + 1));
                $this->assertSame([400, 'This is more than Kanboard takes at once.'], [$answer['status'], json_decode($answer['body'], true)['error']], $what);
                $this->assertLessThan(10, (memory_get_peak_usage() - $before) / 1e6, 'MB, '.$what);
            }
        }
        $this->assertSame(400, $this->qm->door->answer(['REQUEST_METHOD' => 'POST'], ['quartermaster' => 'enrol'], static fn (): string => '"code"')['status'], 'no object');
    }

    public function testACodeIsGoodForOneDeviceAndTenMinutes(): void
    {
        $this->as($this->tom);
        $code = $this->qm->devices->invite('Laptop')['code'];
        [$status, $answer] = $this->ask('enrol', '', ['code' => strtolower($code), 'name' => 'tom-laptop', 'platform' => 'linux', 'client' => '0.1.0']);
        $this->assertSame([200, 'tom'], [$status, $answer['user']]);
        $this->assertSame(200, $this->ask('check', $answer['token'])[0]);
        [$status, $wrong] = $this->ask('enrol', '', ['code' => $code, 'name' => 'x']);
        $this->assertSame(403, $status, 'used');
        $this->assertStringContainsString('My skills', $wrong['error'], 'the name of the page that makes a new code');
        $this->as($this->tom);
        $code = $this->qm->devices->invite('Other')['code'];
        $this->now += 601;
        $this->assertSame(403, $this->ask('enrol', '', ['code' => $code, 'name' => 'x'])[0], 'too late');
        $this->as($this->tom);
        $this->assertSame(['tom-laptop'], array_column($this->qm->devices->mine()['devices'], 'name'));
        $this->assertStringNotContainsString($answer['token'], json_encode($this->qm->db->all('SELECT * FROM qm_devices')), 'only its hash is stored');
    }

    /** The name someone typed on the page counts, also when the computer sends its own. One typed on the computer comes later and wins. */
    public function testTheNameTypedOnThePageStays(): void
    {
        $enrol = function (string $typed, array $more): array {
            $this->as($this->tom);
            [$status, $answer] = $this->ask('enrol', '', ['code' => $this->qm->devices->invite($typed)['code'], 'name' => 'tom-pc.lan'] + $more);
            $this->assertSame(200, $status);
            $this->assertSame($answer['name'], $this->qm->db->value('SELECT name FROM qm_devices WHERE id = ?', [$answer['device_id']]));
            return $answer;
        };
        $this->assertSame('Study', $enrol('Study', ['named' => false])['name']);
        $this->assertSame('tom-pc.lan', $enrol('Study', ['named' => true])['name']);
        $this->assertSame('tom-pc.lan', $enrol('', ['named' => false])['name'], 'nobody typed one');
        $this->assertSame('tom-pc.lan', $enrol('Study', [])['name'], 'a client before 0.1.1 cannot say whose name it is');
        $this->as($this->tom);
        $code = $this->qm->devices->invite('Study')['code'];
        $this->assertSame(400, $this->ask('enrol', '', ['code' => $code, 'name' => 'x', 'named' => 'perhaps'])[0]);
        $this->assertSame(200, $this->ask('enrol', '', ['code' => $code, 'name' => 'x', 'named' => false])[0], 'the code is still good');
    }

    public function testAComputerThatLeavesIsOffTheListAndItsTokenIsWorthNothing(): void
    {
        [, $token] = $this->ready();
        $other = $this->qm->devices->create('Desk')['token'];
        $this->assertSame(405, $this->ask('leave', $token)[0], 'a link cannot sign a computer out');
        $this->assertSame([200, ['ok' => true]], $this->ask('leave', $token, []));
        $this->assertSame([401, 401, 200], [$this->ask('check', $token)[0], $this->ask('leave', $token, [])[0], $this->ask('check', $other)[0]]);
        $this->as($this->tom);
        $this->assertSame(['Desk'], array_column($this->qm->devices->mine()['devices'], 'name'));
    }

    public function testOnlyAPersonAddsDevicesAndOnlyTheirOwn(): void
    {
        $this->as($this->bot);
        $this->denied(fn () => $this->qm->devices->create('Robot'));
        $this->as($this->tom);
        $id = $this->qm->devices->create('Laptop')['device_id'];
        $this->as($this->mia);
        $this->denied(fn () => $this->qm->devices->revoke($id));
        $this->as($this->root);
        $this->qm->devices->revoke($id);
        $this->as($this->tom);
        $this->assertSame([], $this->qm->devices->mine()['devices']);
    }

    public function testNothingWithoutAToken(): void
    {
        [, $token] = $this->ready();
        foreach (['check', 'set', 'files', 'report'] as $what) {
            $this->assertSame(401, $this->ask($what, '', in_array($what, ['files', 'report'], true) ? [] : null)[0], $what);
            $this->assertSame(401, $this->ask($what, str_repeat('a', strlen($token)), in_array($what, ['files', 'report'], true) ? [] : null)[0], $what);
        }
        $this->assertSame(404, $this->ask('nothing', $token)[0]);
        $this->assertSame(405, $this->ask('files', $token)[0]);
        $this->container['userModel']->disable($this->tom);
        $this->assertSame(403, $this->ask('set', $token)[0], 'an account that is off gets no empty list, which would remove everything');
    }

    public function testTheUnchangedAnswerIsTiny(): void
    {
        [, $token] = $this->ready();
        [, $set] = $this->ask('set', $token);
        [, $same] = $this->ask('check', $token, null, ['n' => $set['number'], 'h' => substr($set['hash'], 0, 16)]);
        $this->assertSame(['n' => $set['number'], 'same' => true, 'every' => 900], $same);
        $this->assertFalse($this->ask('check', $token, null, ['n' => $set['number'], 'h' => str_repeat('0', 16)])[1]['same'], 'the same number of another board');
        $this->assertFalse($this->ask('check', $token, null, ['n' => 0])[1]['same']);
    }

    public function testTheSetIsWholeAndNamesEveryFile(): void
    {
        [$id, $token] = $this->ready();
        [$status, $set] = $this->ask('set', $token);
        $this->assertSame([200, true, 1], [$status, $set['complete'], $set['count']]);
        $tree = $set['entries'][0]['install']['tree'];
        $files = $set['trees'][$tree];
        $this->assertSame('skills/prune/SKILL.md', $files[0][0]);
        [, $got] = $this->ask('files', $token, ['hashes' => [$files[0][3]]]);
        $bytes = base64_decode($got['files'][$files[0][3]]);
        $this->assertSame($files[0][3], hash('sha256', $bytes));
        $secret = $this->make('secret', $this->harbour, ['SKILL.md' => self::skill('x', 'Not for tom')], $this->root);
        $hash = $this->s->version($secret['package']['id'], 1)['files'][0]['sha256'];
        $this->assertSame(404, $this->ask('files', $token, ['hashes' => [$hash]])[0], 'files outside its set are not there');
    }

    public function testAReportShowsOnMyDevices(): void
    {
        [$id, $token] = $this->ready();
        $row = function (): array {
            $this->as($this->tom);
            $device = $this->qm->devices->mine()['devices'][0];
            return [$device['packages'][0]['state'], $device['packages'][0]['version']];
        };
        $this->assertSame(['behind', 0], $row(), 'it did not ask yet');
        [, $set] = $this->ask('set', $token);
        $tree = $set['entries'][0]['install']['tree'];
        $report = fn (string $state, string $tree): array => ['number' => $set['number'], 'client' => '0.1.0', 'platform' => 'linux', 'agents' => [['agent' => 'claude', 'home' => '~/.claude', 'version' => '2.1']], 'warnings' => ['The old installer is still on.'],
            'packages' => [['package_id' => $id, 'project_id' => 0, 'state' => $state, 'tree' => $tree, 'places' => [['agent' => 'claude', 'folder' => '~/.claude', 'state' => $state, 'hash' => str_repeat('c', 64)]]]]];
        $this->assertSame(200, $this->ask('report', $token, $report('current', $tree))[0]);
        $this->assertSame(['current', 1], $row());
        $this->as($this->root)->save($id, 1, ['a.md' => 'Two']);
        $this->s->release($id, 2);
        $this->assertSame(['waiting', 1], $row(), 'the next one needs a yes');
        $this->as($this->tom);
        $this->qm->people->decide($id, 2, $this->s->version($id, 2)['tree'], false);
        $this->assertSame(['declined', 1], $row());
        $this->qm->people->decide($id, 2, $this->s->version($id, 2)['tree'], true);
        $this->assertSame(['behind', 1], $row());
        $this->ask('report', $token, $report('edited', $tree));
        $this->assertSame(['conflict', 1], $row(), 'edited, and there is a newer one');
        $this->now += 8 * 86400;
        $this->assertSame(['unseen', 1], $row());
        $this->ask('check', $token);
        $this->assertSame('conflict', $row()[0], 'heard from it again');
    }

    public function testAReportIsCheckedLikeAnyInput(): void
    {
        [$id, $token] = $this->ready();
        $this->assertSame(400, $this->ask('report', $token, ['number' => 1, 'packages' => [['package_id' => $id, 'state' => 'splendid', 'tree' => '']]])[0]);
        $this->assertSame(400, $this->ask('report', $token, ['number' => 1, 'packages' => 'x'])[0]);
        $this->assertSame(200, $this->ask('report', $token, ['number' => 1, 'packages' => [['package_id' => 999999, 'state' => 'edited', 'tree' => '']]])[0], 'a package that is gone meanwhile is skipped');
        $long = array_fill(0, 200, array_fill_keys(['agent', 'folder', 'state', 'hash', 'converter', 'note', 'next'], str_repeat('x', 300)));
        $rows = array_map(static fn (int $project): array => ['package_id' => $id, 'project_id' => $project, 'state' => 'current', 'tree' => '', 'places' => $long], range(1, 4));
        [$status, $answer] = $this->ask('report', $token, ['number' => 1, 'packages' => $rows]);
        $this->assertSame([400, true], [$status, str_contains($answer['error'], '1 MB')]);
    }

    public function testAReportCannotNameWhatItsPersonNeverHad(): void
    {
        [$id, $token] = $this->ready();
        $secret = $this->make('secret-plans', $this->harbour, ['SKILL.md' => self::skill('x')], $this->root)['package']['id'];
        $this->s->release($secret, 1);
        $offered = $this->make('offered-only')['package']['id'];
        $this->s->release($offered, 1);
        $this->qm->people->assign($offered, 'all');
        $tree = $this->s->version($secret, 1)['tree'];
        $rows = array_map(static fn (int $p, int $project): array => ['package_id' => $p, 'project_id' => $project, 'state' => 'current', 'tree' => $tree], [$secret, $secret, $id, $offered], [0, $this->harbour, 0, 0]);
        $this->assertSame(200, $this->ask('report', $token, ['number' => 1, 'packages' => $rows])[0]);
        $names = function (): array {
            $this->as($this->tom);
            return array_column($this->qm->devices->mine()['devices'][0]['packages'], 'name');
        };
        $this->assertSame(['apples', 'offered-only'], $names());
        $this->assertSame(0, (int) $this->qm->db->value('SELECT COUNT(*) FROM qm_reports WHERE package_id = ?', [$secret]));

        // An edited copy stays on the computer when the person loses the package. That one they had.
        $this->as($this->root);
        $this->qm->people->unassign($this->qm->people->assignments($id)['assignments'][0]['id']);
        $this->ask('report', $token, ['number' => 2, 'packages' => [['package_id' => $id, 'state' => 'edited', 'tree' => $this->as($this->root)->version($id, 1)['tree']]]]);
        $this->assertSame(['offered-only', 'apples'], $names());
    }

    /** A computer is read agent by agent. What is wrong with one copy is not said of the others, and what waits is said of each. */
    public function testAComputerIsShownByAgentWithTheWorstFirst(): void
    {
        [$id, $token] = $this->ready();
        $only = $this->as($this->root)->create('claude-only', self::files(['SKILL.md' => self::skill('x')]))['package']['id'];
        $this->s->chooseAgents($only, ['claude']);
        $this->s->release($only, 1);
        $this->qm->people->assign($only, 'all');
        [, $set] = $this->ask('set', $token);
        $tree = $this->as($this->root)->version($id, 1)['tree'];
        $place = static fn (string $agent, string $state, string $note = ''): array => ['agent' => $agent, 'folder' => "~/.$agent/x", 'state' => $state, 'note' => $note];
        $this->ask('report', $token, ['number' => $set['number'], 'agents' => [['agent' => 'claude', 'home' => '~/.claude'], ['agent' => 'claude', 'home' => '~/.claude-work'], ['agent' => 'codex', 'home' => '~/.codex'], ['agent' => 'pi', 'home' => '~/.pi/agent']],
            'packages' => [['package_id' => $id, 'state' => 'edited', 'tree' => $tree, 'note' => 'You changed this copy.', 'places' => [$place('claude', 'current'), $place('claude', 'current'), $place('codex', 'edited', 'Changed here: a.md'), $place('pi', 'unsupported', 'No hooks')]]]]);
        $show = function (): array {
            $this->as($this->tom);
            $device = $this->qm->devices->mine()['devices'][0];
            return array_map(static fn (array $a): array => [$a['agent'], $a['state'], array_map(static fn (array $r): string => $r['name'].' '.$r['state'].($r['note'] === '' ? '' : ': '.$r['note']), $a['rows'])], \Kanboard\Plugin\Quartermaster\Model\Devices::byAgent($device));
        };
        $this->assertSame([
            ['codex', 'edited', ['apples edited: Changed here: a.md']],
            ['pi', 'unsupported', ['apples unsupported: No hooks']],
            ['claude', 'waiting', ['claude-only waiting', 'apples current', 'apples current']],
        ], $show(), 'a package for one agent is not said to wait for the others');
        $this->as($this->root)->save($id, 1, ['b.md' => 'Two']);
        $this->s->release($id, 2);
        $this->as($this->tom);
        $this->qm->people->decide($id, 2, $this->s->version($id, 2)['tree'], true);
        $this->assertSame(['codex conflict: Changed here: a.md', 'claude behind', 'pi unsupported: No hooks'], array_map(static fn (array $a): string => $a[0].' '.explode(' ', $a[2][0], 2)[1], $show()));
        $this->now += 9 * 86400;
        $this->assertSame(['unseen'], array_values(array_unique(array_column($show(), 1))));
        $this->assertSame([], \Kanboard\Plugin\Quartermaster\Model\Devices::byAgent(['agents' => [], 'packages' => []]));
    }

    /** A lost computer must not be able to change what others get, whatever its person may do. */
    public function testAComputerOnlySuggestsAlsoWhenItsPersonManagesThePackage(): void
    {
        $own = $this->make('orchard', $this->orchard, as: $this->mia)['package']['id'];
        $this->s->release($own, 1);
        $this->qm->people->assign($own, 'project', $this->orchard);
        $this->qm->people->decideHere($own, 1, $this->s->version($own, 1)['tree'], true);
        ['device_id' => $device, 'token' => $token] = $this->qm->devices->create('Laptop');
        $edit = ['package_id' => $own, 'base' => 1, 'title' => 'Better', 'files' => [['path' => 'a.md', 'content' => "one\n"]]];
        [$status, $answer] = $this->ask('propose', $token, $edit);
        $this->assertSame([200, 'suggestion', ['kind', 'id', 'base', 'commit', 'title', 'url', 'patches'], []], [$status, $answer['kind'], array_keys($answer), $answer['patches']], 'a receipt, and nothing of the package');
        $this->assertSame(1, $this->as($this->mia)->package($own)['head']);

        $files = ['skills/graft/SKILL.md' => self::skill('graft')];
        $push = ['name' => 'pears', 'project_id' => $this->orchard, 'repo' => 'git.example.org/mia/skills', 'commit' => str_repeat('a', 40), 'files' => array_map(static fn (string $p, string $t): array => [$p, false, strlen($t), hash('sha256', $t)], array_keys($files), $files),
            'contents' => array_combine(array_map(static fn (string $t): string => hash('sha256', $t), $files), array_map(base64_encode(...), $files))];
        [$status, $answer] = $this->ask('push', $token, $push);
        $this->assertSame(403, $status);
        $this->assertStringContainsString('My skills', $answer['error'], 'it says where to allow it');
        $this->as($this->tom);
        $this->denied(fn () => $this->qm->devices->mayPush($device, true));
        $this->as($this->bot);
        $this->denied(fn () => $this->qm->devices->mayPush($device, true));
        $this->as($this->mia);
        $this->assertSame([true], array_column($this->qm->devices->mayPush($device, true)['devices'], 'may_push'));
        [$status, $answer] = $this->ask('push', $token, $push);
        $this->assertSame([200, 'new', 1], [$status, $answer['state'], $answer['version']]);
        $this->assertSame([0, 'git'], [$this->as($this->mia)->package($answer['package_id'])['released'], $this->s->package($answer['package_id'])['owner']], 'it waits for a person');
        $this->assertSame('suggestion', $this->ask('propose', $token, ['title' => 'Again', 'files' => [['path' => 'b.md', 'content' => 'x']]] + $edit)[1]['kind'], 'packages of the board stay out of its reach');
        $this->assertSame(1, $this->as($this->mia)->package($own)['head']);
        $this->qm->devices->mayPush($device, false);
        $this->assertSame(403, $this->ask('push', $token, $push)[0]);
    }

    /** What a computer never got it cannot ask for by suggesting a change to it. */
    public function testAComputerSuggestsOnlyOnTopOfFilesItsPersonAccepted(): void
    {
        [$id, $token] = $this->ready();
        $this->as($this->root)->save($id, 1, ['secret.md' => 'Not released yet']);
        $other = $this->make('orchard', $this->orchard, as: $this->mia)['package']['id'];
        $suggest = fn (int $package, int $base): array => $this->ask('propose', $token, ['package_id' => $package, 'base' => $base, 'title' => "Change $base", 'files' => [['path' => 'secret.md', 'content' => 'x']]]);
        $no = $suggest(9999, 1);
        $this->assertSame(403, $no[0]);
        $this->assertSame([$no, $no, $no], [$suggest($id, 2), $suggest($id, 9), $suggest($other, 1)], 'not released, not there and not accepted are one answer');
        $this->assertSame(200, $suggest($id, 1)[0]);
        $this->assertStringNotContainsString('prune', json_encode($suggest($id, 1)[1]), 'nothing of the files comes back');

        $this->as($this->tom);
        $this->qm->people->byItselfHere($id, true);
        $this->as($this->root)->release($id, 2);
        $this->assertSame(403, $suggest($id, 2)[0], 'no computer has it yet');
        $this->ask('set', $token);
        $this->assertSame(200, $suggest($id, 2)[0], 'a version that came by itself');
        $this->as($this->root)->recall($id, 1);
        $this->assertSame(200, $suggest($id, 1)[0], 'a version that was taken back stays on the computer when it was edited there');
        $this->as($this->tom);
        $this->qm->people->decideHere($id, 2, $this->s->version($id, 2)['tree'], false);
        $this->assertSame(403, $suggest($id, 2)[0], 'they said no to it');
    }

    public function testAManagerSeesWhoHasIt(): void
    {
        [$id] = $this->ready();
        $this->as($this->mia);
        $this->denied(fn () => $this->qm->devices->overview($id));
        $this->as($this->root);
        $people = array_column($this->qm->devices->overview($id)['people'], null, 'username');
        $this->assertSame('behind', $people['tom']['devices'][0]['state']);
        $this->assertSame(['waiting', []], [$people['mia']['decision'], $people['mia']['devices']]);
        $this->assertArrayNotHasKey('bot', $people);
    }

    public function testTheEntranceKeepsTheRouterThatWasThere(): void
    {
        $before = new class($this->container) extends Router {
            public int $asked = 0;
            public function dispatch() { $this->asked++; }
            public function getPlugin() { return 'Before'; }
        };
        $entrance = new Entrance($this->container, $before);
        $entrance->dispatch();
        $this->assertSame([1, 'Before'], [$before->asked, $entrance->getPlugin()]);
    }

    public function testOnlyAReportMakesAComputerCurrentAndNothingIsHidden(): void
    {
        [$id, $token] = $this->ready();
        $mine = fn (): array => ($this->as($this->tom) ? $this->qm->devices->mine() : [])['devices'][0];
        $this->assertSame(['behind', false], [$mine()['packages'][0]['state'], $mine()['in_step']], 'a yes alone changes nothing on the computer');
        [, $set] = $this->ask('set', $token);
        $tree = $set['entries'][0]['install']['tree'];
        $report = fn (string $agent): array => ['number' => $set['number'], 'packages' => [['package_id' => $id, 'state' => 'current', 'tree' => $tree, 'places' => [['agent' => 'claude', 'state' => 'current'], ['agent' => 'codex', 'state' => $agent, 'note' => 'why']]]]];
        $this->ask('report', $token, $report('unsupported'));
        $this->assertSame([false, ['current' => 1, 'unsupported' => 1], 'codex'], [$mine()['in_step'], (array) $mine()['counts'], $mine()['packages'][0]['attention'][0]['agent']]);
        $this->ask('report', $token, $report('current'));
        $this->assertTrue($mine()['in_step']);
        $this->as($this->root)->save($id, 1, ['a.md' => 'x']);
        $this->s->release($id, 2);
        $this->as($this->tom);
        $this->qm->people->decide($id, 2, $this->s->version($id, 2)['tree'], false);
        $this->assertSame([false, ['declined' => 1]], [$mine()['in_step'], (array) $mine()['counts']]);
    }
}
