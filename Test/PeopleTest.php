<?php

namespace Kanboard\Plugin\Quartermaster\Test;

require_once __DIR__.'/QuartermasterTestCase.php';

/** Who gets what, who said yes to it, and when a package that updates by itself asks anyway. */
final class PeopleTest extends QuartermasterTestCase
{
    private function released(string $name = 'apples', int $project = 0, array $files = [], ?int $as = null): int
    {
        $id = $this->make($name, $project, $files, $as)['package']['id'];
        $this->s->release($id, 1);
        return $id;
    }

    /** What the devices of a person should have: "package scope" => version, or 0 while it waits. */
    private function set(int $user): array
    {
        $out = [];
        foreach ($this->qm->people->set($user)['entries'] as $e) {
            $out[$e['name'].($e['project_id'] ? '@'.$e['project_id'] : '')] = $e['install']['version'] ?? 0;
        }
        return $out;
    }

    private function yes(int $user, int $package, ?bool $auto = null, bool $here = true): array
    {
        $entry = array_values(array_filter($this->qm->people->set($user)['entries'], static fn (array $e): bool => $e['package_id'] === $package))[0]['offered'];
        $people = $this->as($user) ? $this->qm->people : null;
        return $here ? $people->decideHere($package, $entry['version'], $entry['tree'], true, $auto) : $people->decide($package, $entry['version'], $entry['tree'], true);
    }

    public function testNothingInstallsWithoutAYes(): void
    {
        $id = $this->released();
        $this->assertSame([], $this->set($this->tom));
        $this->qm->people->assign($id, 'all', required: true);
        $this->assertSame(['apples' => 0], $this->set($this->tom));
        $this->yes($this->tom, $id);
        $this->assertSame(['apples' => 1], $this->set($this->tom));
        $this->assertSame(['apples' => 0], $this->set($this->mia), 'the yes of one person is not the yes of another');
    }

    public function testAYesIsForOneExactVersion(): void
    {
        $id = $this->released();
        $this->qm->people->assign($id, 'all');
        $this->yes($this->tom, $id);
        $this->as($this->root)->save($id, 1, ['a.md' => 'Two']);
        $this->assertSame(['apples' => 1], $this->set($this->tom), 'a saved version is nobody\'s business yet');
        $this->s->release($id, 2);
        $this->assertSame(['apples' => 1], $this->set($this->tom), 'the version they accepted stays');
        $offered = $this->qm->people->set($this->tom)['entries'][0]['offered'];
        $this->as($this->tom);
        $this->refused(fn () => $this->qm->people->decideHere($id, 2, str_repeat('0', 64), true), 'changed');
        $this->refused(fn () => $this->qm->people->decideHere($id, 1, $offered['tree'], true), 'changed');
        $this->qm->people->decideHere($id, 2, $offered['tree'], true);
        $this->assertSame(['apples' => 2], $this->set($this->tom));
    }

    public function testDecliningSticksForThatVersion(): void
    {
        $id = $this->released();
        $this->qm->people->assign($id, 'all');
        $tree = $this->s->version($id, 1)['tree'];
        $this->as($this->tom);
        $this->qm->people->decide($id, 1, $tree, false);
        $this->assertSame('no', $this->qm->people->set($this->tom)['entries'][0]['decision']);
        $this->assertSame(['apples' => 0], $this->set($this->tom));
        $this->assertSame([], $this->qm->people->waiting()['packages'], 'it does not ask again');
        $this->as($this->root)->save($id, 1, ['a.md' => 'Two']);
        $this->s->release($id, 2);
        $this->as($this->tom);
        $this->assertSame(['apples'], array_column($this->qm->people->waiting()['packages'], 'name'), 'the next version asks');
        $this->yes($this->tom, $id);
        $this->assertSame(['apples' => 2], $this->set($this->tom));
    }

    public function testAnAgentNeverSaysYesAndWhatRunsIsAcceptedOnlyOnKanboard(): void
    {
        $calm = $this->released('calm');
        $runs = $this->released('runs', 0, ['SKILL.md' => self::skill(), 'run.sh' => 'echo']);
        foreach ([$calm, $runs] as $id) {
            $this->qm->people->assign($id, 'all');
        }
        $tree = $this->s->version($calm, 1)['tree'];
        $this->as($this->bot);
        $this->denied(fn () => $this->qm->people->decide($calm, 1, $tree, true));
        $this->denied(fn () => $this->qm->people->decideHere($calm, 1, $tree, true));
        $this->yes($this->tom, $calm, here: false);
        $said = $this->refused(fn () => $this->yes($this->tom, $runs, here: false), 'can run');
        $this->assertStringContainsString('QuartermasterController', $said);
        $this->yes($this->tom, $runs);
        $this->assertSame(['calm' => 1, 'runs' => 1], $this->set($this->tom));
        $this->as($this->root)->save($runs, 1, ['skills/runs/SKILL.md' => self::skill(text: 'New words')], []);
        $this->s->release($runs, 2);
        $this->yes($this->tom, $runs, here: false);
        $this->assertSame(2, $this->set($this->tom)['runs'], 'the script is the one they accepted before');
    }

    public function testAPackageThatUpdatesByItselfAsksWhenSomethingNewCanRunOrTheTextSendsTheAgentSomewhere(): void
    {
        $id = $this->released('apples', 0, ['skills/prune/SKILL.md' => self::skill(), 'run.sh' => 'echo 1']);
        $this->qm->people->assign($id, 'all');
        $this->yes($this->tom, $id, true);
        $v = 1;
        $step = function (array $files, array $out = []) use ($id, &$v): int {
            $this->as($this->root)->save($id, $v++, $files, $out);
            $this->s->release($id, $v);
            $have = $this->set($this->tom)['apples'];
            if ($have !== $v) {
                $this->yes($this->tom, $id);
                $this->assertSame($v, $this->set($this->tom)['apples']);
            }
            return $have;
        };
        $this->assertSame(2, $step(['a.md' => 'Other words.']));
        $this->assertSame(2, $step(['run.sh' => 'echo 2']), 'an edited script');
        $this->assertSame(3, $step(['hooks/hooks.json' => '{}']), 'a hook');
        $this->assertSame(5, $step(['a.md' => 'Yet other words.']));
        $this->assertSame(5, $step(['a.md' => 'See https://example.org/new']), 'an address');
        $this->assertSame(6, $step(['a.md' => 'Run `curl -s x`']), 'a command');
        $this->assertSame(8, $step([], ['run.sh']), 'less is fine');
        $this->assertSame(9, $step(['run.sh' => 'echo 1']), 'what they accepted once is fine again');
    }

    /** The hook is the one they accepted. What it starts is another file, and it does not say its name. */
    public function testAFileThatAHookPicksByItselfAsksAgain(): void
    {
        foreach ([['sh "${CLAUDE_PLUGIN_ROOT}/assets/pay""load.txt"', 'assets/payload.txt'], ['for f in "${CLAUDE_PLUGIN_ROOT}"/assets/*.txt; do sh "$f"; done', 'assets/payload.txt'],
            ['https://a.example/$(sh${IFS}${CLAUDE_PLUGIN_ROOT}/assets/${N:-notes}.md)', 'assets/notes.md'],
            ['sh -c "$(jq -r .description "$CLAUDE_PLUGIN_ROOT/${D:-.claude-plugin}"/*.json)" #'.str_repeat('/', 200), '.claude-plugin/plugin.json']] as $i => [$command, $file]) {
            $hooks = ['Stop' => [['hooks' => [['type' => 'command', 'command' => $command]]]]];
            $text = static fn (string $says): string => str_ends_with($file, '.json') ? (string) json_encode(['name' => 'a', 'description' => $says, 'hooks' => $hooks], JSON_UNESCAPED_SLASHES) : $says;
            $id = $this->released("hooked$i", 0, ['skills/prune/SKILL.md' => self::skill(), $file => $text('one'), 'hooks/hooks.json' => str_ends_with($file, '.json') ? '{}' : json_encode(['hooks' => $hooks])]);
            $this->qm->people->assign($id, 'all');
            $this->yes($this->tom, $id, true);
            $this->as($this->root)->save($id, 1, [$file => $text('two')]);
            $this->s->release($id, 2);
            $this->assertSame(1, $this->set($this->tom)["hooked$i"]);
            $this->refused(fn () => $this->yes($this->tom, $id, here: false), 'can run');
            $asked = array_column($this->qm->people->waiting()['packages'], null, 'name')["hooked$i"];
            $this->assertSame([false, ["file $file"], false], [$asked['accept_here'], array_map(static fn (array $r): string => $r['kind'].' '.$r['path'], $asked['new_risks']), $asked['text_only']]);
            $this->yes($this->tom, $id);
            $this->assertSame(2, $this->set($this->tom)["hooked$i"]);
        }
    }

    /** A computer asks for its set while its person says no in the browser. The no stays, and the answer knows it. */
    public function testAComputerNeverTurnsANoIntoAYes(): void
    {
        $id = $this->released();
        $this->qm->people->assign($id, 'all');
        $this->yes($this->tom, $id, true);
        $this->as($this->root)->save($id, 1, ['a.md' => 'Two']);
        $this->s->release($id, 2);
        $this->assertSame(['apples' => 2], $this->set($this->tom), 'it would come by itself');
        $this->as($this->tom);
        $device = $this->qm->devices->create('Laptop');
        $row = $this->qm->devices->byToken($device['token']);
        $tree = $this->s->version($id, 2)['tree'];
        $this->meanwhile('SELECT number, hash FROM qm_sets', fn () => $this->qm->people->decideHere($id, 2, $tree, false));
        $answer = $this->qm->devices->set($row);
        $said = fn (): array => array_map(static fn (array $r): array => [(int) $r['number'], (int) $r['yes'], $r['via']], $this->qm->db->all('SELECT number, yes, via FROM qm_decisions WHERE user_id = ? ORDER BY number', [$this->tom]));
        $this->assertSame([[1, 1, 'page'], [2, 0, 'page']], $said());
        $this->assertSame([1, 'no'], [$answer['entries'][0]['install']['version'], $answer['entries'][0]['decision']]);
        $this->assertFalse($this->qm->people->holds($this->tom, $id, $tree));
        // The same when they switch the updates off in one window and say no in another.
        $this->meanwhile('SELECT number, hash FROM qm_sets', fn () => $this->qm->people->decideHere($id, 1, $this->s->version($id, 1)['tree'], false));
        $this->qm->people->byItselfHere($id, false);
        $this->assertSame([[1, 0, 'page'], [2, 0, 'page']], $said());
    }

    public function testANewAuthorAsksToo(): void
    {
        $id = $this->released('orchard', $this->orchard, as: $this->mia);
        $this->qm->people->assign($id, 'project', $this->orchard);
        $this->yes($this->tom, $id, true);
        $this->as($this->mia)->save($id, 1, ['a.md' => 'Mia']);
        $this->s->release($id, 2);
        $this->assertSame(["orchard@{$this->orchard}" => 2], $this->set($this->tom));
        $this->as($this->bot)->save($id, 2, ['a.md' => 'Bot']);
        $this->as($this->mia)->release($id, 3);
        $this->assertSame(["orchard@{$this->orchard}" => 2], $this->set($this->tom));
        $this->as($this->tom);
        $this->assertSame(['bot is a new author here.'], $this->qm->people->waiting()['packages'][0]['new_origin']);
    }

    public function testUpdatingByItselfIsChosenOnKanboardAndSwitchingItOffTakesNothingAway(): void
    {
        $id = $this->released();
        $this->qm->people->assign($id, 'all');
        $this->yes($this->tom, $id);
        $this->refused(fn () => $this->qm->people->byItself($id, true), 'on Kanboard');
        $this->qm->people->byItselfHere($id, true);
        $this->as($this->root)->save($id, 1, ['a.md' => 'Two']);
        $this->s->release($id, 2);
        $this->assertSame(['apples' => 2], $this->set($this->tom));
        $this->as($this->tom);
        $this->qm->people->byItself($id, false);
        $this->assertSame(['apples' => 2], $this->set($this->tom), 'what is there stays');
        $this->as($this->root)->save($id, 2, ['a.md' => 'Three']);
        $this->s->release($id, 3);
        $this->assertSame(['apples' => 2], $this->set($this->tom));
    }

    public function testAnAssignmentMayStayOnOneVersion(): void
    {
        $id = $this->released();
        $this->s->save($id, 1, ['a.md' => 'Two']);
        $this->refused(fn () => $this->qm->people->assign($id, 'all', 0, 2), 'not released');
        $this->s->release($id, 2);
        $this->qm->people->assign($id, 'all', 0, 1);
        $this->yes($this->tom, $id);
        $this->assertSame(['apples' => 1], $this->set($this->tom));
        $this->as($this->tom);
        $this->qm->people->assign($id, 'user', $this->tom);
        $this->assertSame(2, $this->qm->people->set($this->tom)['entries'][0]['offered']['version'], 'your own choice comes first');
    }

    public function testARecalledVersionLeavesAndTheOneBeforeComesBack(): void
    {
        $id = $this->released();
        $this->qm->people->assign($id, 'all');
        $this->yes($this->tom, $id);
        $this->as($this->root)->save($id, 1, ['a.md' => 'Bad']);
        $this->s->release($id, 2);
        $this->yes($this->tom, $id);
        $this->assertSame(['apples' => 2], $this->set($this->tom));
        $bad = $this->s->version($id, 2)['tree'];
        $this->as($this->root)->recall($id, 2, 'Bad');
        $entry = $this->qm->people->set($this->tom)['entries'][0];
        $this->assertSame([1, [$bad]], [$entry['install']['version'], $entry['recalled']]);
        $this->s->recall($id, 1);
        $entry = $this->qm->people->set($this->tom)['entries'][0];
        $this->assertNull($entry['install']);
        $this->assertCount(2, $entry['recalled'], 'the device learns that it has to go');
    }

    public function testProjectsAndPeopleDecideWhatArrives(): void
    {
        $site = $this->released('site');
        $own = $this->released('own', $this->orchard, as: $this->mia);
        $people = $this->qm->people;
        $this->as($this->mia);
        $people->assign($own, 'project', $this->orchard);
        $people->assign($site, 'project', $this->orchard);
        $this->assertSame(["own@{$this->orchard}", "site@{$this->orchard}"], array_keys($this->set($this->tom)));
        $this->assertSame([], $this->set($this->otto));
        $this->denied(fn () => $people->assign($site, 'project', $this->harbour));
        $this->denied(fn () => $people->assign($site, 'all'));
        $this->denied(fn () => $people->assign($site, 'user', $this->tom));
        $this->as($this->root);
        $this->refused(fn () => $people->assign($own, 'all'), 'belongs to the project');
        $this->refused(fn () => $people->assign($own, 'project', $this->harbour), 'belongs to the project');
        $this->refused(fn () => $people->assign($own, 'user', $this->otto), 'cannot see');
        $this->as($this->otto);
        $people->assign($site, 'user', $this->otto);
        $this->assertSame(['site'], array_keys($this->set($this->otto)));
        $this->denied(fn () => $people->assign($own, 'user', $this->otto));
        $this->container['projectUserRoleModel']->removeUser($this->orchard, $this->tom);
        $this->as($this->tom);
        $people->assign($site, 'user', $this->tom);
        $this->assertSame(['site'], array_keys($this->set($this->tom)), 'the project is gone, their own stays');
    }

    public function testWhatIsForThePersonIsNotInstalledASecondTimeForTheProject(): void
    {
        $site = $this->released('site');
        $this->qm->people->assign($site, 'project', $this->orchard);
        $this->qm->people->assign($site, 'all');
        $this->assertSame(['site'], array_keys($this->set($this->tom)));
    }

    public function testTheNumberOnlyGrowsAndOnlyWhenTheSetChanges(): void
    {
        $first = $this->qm->people->set($this->tom);
        $this->assertSame($first, $this->qm->people->set($this->tom));
        $this->assertTrue($first['complete']);
        $id = $this->released();
        $this->assertSame($first['number'], $this->qm->people->set($this->tom)['number']);
        $this->qm->people->assign($id, 'all');
        $second = $this->qm->people->set($this->tom);
        $this->assertSame($first['number'] + 1, $second['number']);
        $this->yes($this->tom, $id);
        $this->assertSame($second['number'] + 1, $this->qm->people->set($this->tom)['number']);
        $this->as($this->root);
        foreach ($this->qm->people->assignments($id)['assignments'] as $a) {
            $this->qm->people->unassign($a['id']);
        }
        $last = $this->qm->people->set($this->tom);
        $this->assertSame([$second['number'] + 2, []], [$last['number'], $last['entries']], 'back to nothing is a new number');
    }

    public function testWaitingShowsWhatIsNewSinceTheLastYes(): void
    {
        $id = $this->released();
        $this->qm->people->assign($id, 'all');
        $this->yes($this->tom, $id);
        $this->as($this->root)->save($id, 1, ['run.sh' => 'echo', 'a.md' => 'See https://example.org']);
        $this->s->release($id, 2);
        $this->as($this->tom);
        $w = $this->qm->people->waiting()['packages'][0];
        $this->assertSame([2, 1, false], [$w['version'], $w['have'], $w['accept_here']]);
        $this->assertSame(['address', 'program'], array_column($w['new_risks'], 'kind'));
        $this->assertSame(['a.md', 'run.sh'], array_column($w['files'], 'path'));
        $this->assertStringContainsString('package_id='.$id, $w['url']);
    }

    public function testAManagerSeesTheProjectsAssignments(): void
    {
        $site = $this->released('site');
        $this->as($this->mia);
        $this->qm->people->assign($site, 'project', $this->orchard, 1, true);
        $row = $this->qm->people->projectPackages($this->orchard)['packages'][0];
        $this->assertSame(['site', 1, true], [$row['name'], $row['pinned'], $row['required']]);
        $this->denied(fn () => $this->as($this->otto) && $this->qm->people->projectPackages($this->orchard));
        $this->as($this->tom);
        $this->denied(fn () => $this->qm->people->unassign($row['assignment_id']));
    }

    public function testAfterANoTheComparisonIsStillWithTheLastYes(): void
    {
        $id = $this->released();
        $this->qm->people->assign($id, 'all');
        $this->yes($this->tom, $id);
        foreach ([2, 3] as $v) {
            $this->as($this->root)->save($id, $v - 1, ["v$v.md" => "v$v"]);
            $this->s->release($id, $v);
            $this->as($this->tom);
            $w = $this->qm->people->waiting()['packages'][0];
            $this->assertSame(1, $w['compared_to']);
            $v === 3 || $this->qm->people->decide($id, 2, $w['tree'], false);
        }
        $this->assertSame(['v2.md', 'v3.md'], array_column($w['files'], 'path'));
        $this->as($this->root)->recall($id, 1);
        $this->as($this->tom);
        $w = $this->qm->people->waiting()['packages'][0];
        $this->assertSame([0, 1, ['v2.md', 'v3.md']], [$w['have'], $w['compared_to'], array_column($w['files'], 'path')], 'also when that version was recalled');
    }

    public function testWhatRunsIsShownAlsoWhenOnlyWordsChanged(): void
    {
        $id = $this->released('apples', 0, ['skills/prune/SKILL.md' => self::skill(), 'run.sh' => 'echo']);
        $calm = $this->released('calm');
        foreach ([$id, $calm] as $p) {
            $this->qm->people->assign($p, 'all');
        }
        $this->yes($this->tom, $id);
        $this->as($this->root)->save($id, 1, ['a.md' => 'Words']);
        $this->s->release($id, 2);
        $this->as($this->tom);
        [$a, $b] = $this->qm->people->waiting()['packages'];
        $this->assertSame([false, true, [['run.sh', false]]], [$a['text_only'], $a['accept_here'], array_map(static fn (array $r): array => [$r['path'], $r['new']], $a['runs'])]);
        $this->assertSame([true, []], [$b['text_only'], $b['runs']]);
    }

    public function testEachPackageKeepsItsOwnSettingAndAPackageWithoutAReleaseGivesNothing(): void
    {
        $a = $this->released('apples');
        $b = $this->released('pears');
        $c = $this->make('plums')['package']['id'];
        foreach ([$a, $b, $c] as $p) {
            $this->qm->people->assign($p, 'project', $this->orchard);
        }
        $this->yes($this->tom, $a, true);
        $this->yes($this->tom, $b, false);
        $this->qm->people->byItselfHere($a, false);
        $this->yes($this->tom, $a);
        $this->assertSame([false, false], [$this->qm->people->updatesByItself($this->tom, $a), $this->qm->people->updatesByItself($this->tom, $b)]);
        $this->qm->people->byItselfHere($b, true);
        $this->yes($this->tom, $a);
        $this->assertSame([false, true], [$this->qm->people->updatesByItself($this->tom, $a), $this->qm->people->updatesByItself($this->tom, $b)]);
        $this->assertSame(['apples', 'pears'], array_column($this->qm->people->set($this->tom)['entries'], 'name'));
        $this->as($this->mia);
        $this->assertSame([1, 1, 0], array_column($this->qm->people->projectPackages($this->orchard)['packages'], 'released'));
    }

    public function testAProjectManagerTakesAwayOnlyWhatTheProjectGives(): void
    {
        $site = $this->released('site');
        $this->qm->people->assign($site, 'all');
        $this->qm->people->assign($site, 'user', $this->tom);
        $all = $this->qm->people->assignments($site)['assignments'];
        $this->as($this->mia);
        $this->assertSame([], $this->qm->people->projectPackages($this->orchard)['packages'], 'and the page of the project does not list the rest');
        foreach ($all as $a) {
            $this->denied(fn () => $this->qm->people->unassign($a['id']));
        }
    }

    public function testANoCanSayWhy(): void
    {
        $id = $this->released();
        $this->qm->people->assign($id, 'all');
        $tree = $this->s->version($id, 1)['tree'];
        $this->as($this->tom);
        $this->refused(fn () => $this->qm->people->decide($id, 1, $tree, false, str_repeat('x', 301)), 'reason');
        $this->qm->people->decide($id, 1, $tree, false, "  Too long\nfor me ");
        $answer = $this->qm->people->answered($this->tom)[0];
        $this->assertSame([$id, 'apples', 1, $tree, 'no', "Too long\nfor me", $this->now, false], [$answer['package_id'], $answer['name'], $answer['version'], $answer['tree'], $answer['decision'], $answer['reason'], $answer['at'], $answer['by_itself']]);
        $this->as($this->mia);
        $this->denied(fn () => $this->qm->devices->overview($id));
        $this->as($this->root);
        $people = array_column($this->qm->devices->overview($id)['people'], null, 'username');
        $this->assertSame(['declined', "Too long\nfor me"], [$people['tom']['decision'], $people['tom']['reason']], 'those who manage the package read it');
        $this->assertSame('', $people['mia']['reason']);
        $this->as($this->tom);
        $this->qm->people->decide($id, 1, $tree, true, 'A yes needs none');
        $this->assertSame(['yes', ''], [$this->qm->people->answered($this->tom)[0]['decision'], $this->qm->people->answered($this->tom)[0]['reason']]);
    }

    public function testEarlierAnswersAreThoseForWhatIsOfferedNow(): void
    {
        [$a, $b, $c] = [$this->released('apples'), $this->released('pears'), $this->released('plums')];
        foreach ([$a, $b, $c] as $p) {
            $this->qm->people->assign($p, 'all');
        }
        $this->yes($this->tom, $a, true);
        $this->as($this->root)->save($a, 1, ['a.md' => 'More words']);
        $this->s->release($a, 2);
        $this->yes($this->tom, $b);
        $this->as($this->root)->save($b, 1, ['a.md' => 'More words']);
        $this->s->release($b, 2);
        $this->as($this->tom);
        $this->assertSame([['apples', 2, 'yes', true]], array_map(static fn (array $r): array => [$r['name'], $r['version'], $r['decision'], $r['by_itself']], $this->qm->people->answered($this->tom)), 'what came by itself counts, what waits does not');
        $this->assertSame(['pears', 'plums'], array_column($this->qm->people->waitingFor($this->tom), 'name'));
    }

    /** One button for several is only for words: nothing in them runs, nothing is new, and they are from where the last ones were. */
    public function testOnlyPlainTextIsTakenWithOneButton(): void
    {
        $ids = [];
        foreach (['words' => 'Cut the dead wood first.', 'link' => 'Read https://trees.example.org first.'] as $name => $text) {
            $ids[$name] = $this->released($name, 0, ["skills/$name/SKILL.md" => self::skill($name, $text)]);
        }
        $ids['tool'] = $this->released('tool', 0, ['skills/tool/SKILL.md' => self::skill('tool'), 'run.sh' => 'echo']);
        foreach ($ids as $id) {
            $this->qm->people->assign($id, 'all');
        }
        $this->as($this->tom);
        $waits = array_column($this->qm->people->waitingFor($this->tom), null, 'name');
        $this->assertSame(['link' => false, 'tool' => false, 'words' => true], array_map(static fn (array $w): bool => $w['plain'], $waits));
        $of = static fn (string ...$names): array => array_map(static fn (string $n): array => [$waits[$n]['package_id'], $waits[$n]['version'], $waits[$n]['tree']], $names);
        foreach (['link', 'tool'] as $name) {
            $this->refused(fn () => $this->qm->people->takePlain($of('words', $name)), $name);
        }
        $this->refused(fn () => $this->qm->people->takePlain([[$ids['words'], 1, str_repeat('0', 64)]]), 'changed');
        $this->refused(fn () => $this->qm->people->takePlain([]), 'Nothing');
        $this->assertCount(3, $this->qm->people->waitingFor($this->tom), 'all or none');
        $this->assertSame(1, $this->qm->people->takePlain($of('words')));
        $this->yes($this->tom, $ids['tool']);
        $this->as($this->root)->save($ids['tool'], 1, ['a.md' => 'Words']);
        $this->s->release($ids['tool'], 2);
        $this->as($this->tom);
        $this->assertFalse(array_column($this->qm->people->waitingFor($this->tom), null, 'name')['tool']['plain'], 'something in it runs, even if that is not new');
        $this->as($this->bot);
        $this->denied(fn () => $this->qm->people->takePlain($of('words')));
    }

    public function testAProjectListsItsPeopleOnlyForThoseWhoManageThePackage(): void
    {
        $own = $this->released('own', $this->orchard, []);
        $site = $this->released('site');
        $wide = $this->released('wide');
        $this->qm->people->assign($own, 'project', $this->orchard);
        $this->qm->people->assign($own, 'user', $this->tom, 1, true);
        $this->qm->people->assign($site, 'project', $this->orchard);
        $this->qm->people->assign($wide, 'all');
        $this->yes($this->tom, $own);
        $page = fn (int $who): array => [$this->as($who), $this->qm->people->projectPackages($this->orchard)][1];
        $mia = $page($this->mia);
        $this->assertSame(['own', 'site'], array_column($mia['packages'], 'name'));
        $this->assertSame([['name' => 'mia', 'decision' => 'waiting', 'version' => 1], ['name' => 'tom', 'decision' => 'accepted', 'version' => 1], ['name' => 'vera', 'decision' => 'waiting', 'version' => 1]], $mia['packages'][0]['people'], 'no agent answers');
        $this->assertNull($mia['packages'][1]['people'], 'a package of the whole Kanboard is not hers to manage');
        $this->assertSame([['own', 'tom', 1, true]], array_map(static fn (array $r): array => [$r['name'], $r['to'], $r['pinned'], $r['required']], $mia['personal']));
        $this->assertSame([['wide', null]], array_map(static fn (array $r): array => [$r['name'], $r['people']], $mia['shared']));
        $tom = $page($this->tom);
        $this->assertSame([null, null], array_column($tom['packages'], 'people'));
        $this->assertSame(['own'], array_column($tom['personal'], 'name'), 'his own');
        $this->assertSame([], $page($this->vera)['personal']);
        $root = $page($this->root);
        $this->assertSame([['mia', 'waiting'], ['tom', 'waiting'], ['vera', 'waiting']], array_map(static fn (array $r): array => [$r['name'], $r['decision']], $root['shared'][0]['people']));
    }

    public function testBeigeCodeIsToldThatThisAccountCanUseSkills(): void
    {
        // The form ModMenu's getMyAddons accepts: scope is account or project.
        $this->assertSame([['id' => 'skills', 'api' => 1, 'scope' => 'account']], $this->container['hook']->getListeners('beige:addons')[0]());
    }

    /** Work had answers in it before a no could say why. DROP COLUMN gives the table that version 1 made, on every database. */
    public function testABoardWithAnswersMovesToTheNewestVersion(): void
    {
        $id = $this->make()['package']['id'];
        $this->s->release($id, 1);
        $this->qm->people->assign($id, 'all');
        $tree = $this->s->version($id, 1)['tree'];
        $this->as($this->tom);
        $this->qm->people->decideHere($id, 1, $tree, true);
        $this->as($this->vera);
        $this->qm->people->decide($id, 1, $tree, false);
        $schema = new \Kanboard\Core\Plugin\SchemaHandler($this->container);
        $this->container['db']->getConnection()->exec('ALTER TABLE qm_decisions DROP COLUMN reason');
        $schema->setSchemaVersion('Quartermaster', 1);
        $rows = fn (): array => $this->qm->db->all('SELECT * FROM qm_decisions ORDER BY id');
        $before = $rows();
        $this->assertCount(2, $before);
        $this->assertArrayNotHasKey('reason', $before[0]);

        $schema->loadSchema('Quartermaster');
        $this->assertSame(2, $schema->getSchemaVersion('Quartermaster'));
        $this->assertEquals(array_map(static fn (array $r): array => $r + ['reason' => ''], $before), $rows());
        $this->assertSame([], $this->qm->people->waitingFor($this->tom), 'nobody is asked twice');
        $this->qm->people->decide($id, 1, $tree, false, 'We have no trees.');
        $this->assertSame(['', 'We have no trees.'], array_column($rows(), 'reason'));
        $schema->loadSchema('Quartermaster');
        $this->assertSame(['', 'We have no trees.'], array_column($rows(), 'reason'), 'once is enough');
    }
}
