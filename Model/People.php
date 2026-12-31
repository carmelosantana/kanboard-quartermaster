<?php

namespace Kanboard\Plugin\Quartermaster\Model;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;

/**
 * Who gets a package and who said yes to it.
 *
 * A yes belongs to one person and to the exact files of one version, and counts on all of their computers. It is never
 * given by an agent. What can run is accepted only in a signed-in browser (decideHere). A person may let a package
 * update by itself. Then a version needs no new yes while everything in it that runs, everything its text tells an
 * agent to run, fetch or open, its author and its source were in versions they accepted.
 */
final class People
{
    public function __construct(private readonly Quartermaster $app)
    {
    }

    // Assigning

    /** Gives a package to everyone (scope all), a project or one person (scope user). version 0 follows new releases. */
    public function assign(mixed $package_id, mixed $scope, mixed $target = 0, mixed $version = 0, mixed $required = false): array
    {
        $user = $this->app->access->user();
        $package = $this->app->service->need($package_id);
        $id = (int) $package['id'];
        $target = Input::number($target, 'target');
        $home = (int) $package['project_id'];
        $access = $this->app->access;
        $may = match ($scope) {
            'all' => $access->siteManager($user),
            'project' => $target > 0 && $access->manages($user, $target),
            'user' => $target === $user || ($target > 0 && $access->manages($user, $home)),
            default => throw new InvalidArgumentException('scope is all, project or user.'),
        };
        if (!$may) {
            throw new AccessDeniedException();
        }
        if ($home > 0 && ($scope === 'all' || ($scope === 'project' && $target !== $home))) {
            throw new InvalidArgumentException('This package belongs to the project "'.$this->app->service->view($package)['project'].'", so only its people can have it.');
        }
        if ($scope === 'user' && (!$access->active($target) || !$access->sees($target, $package))) {
            throw new InvalidArgumentException('That person cannot see this package.');
        }
        $pinned = Input::number($version, 'version');
        if ($pinned > 0) {
            $row = $this->app->packages->version($id, $pinned) ?? throw new InvalidArgumentException("There is no version $pinned.");
            if ((int) $row['released_at'] === 0 || (int) $row['recalled_at'] > 0) {
                throw new InvalidArgumentException("Version $pinned is not released.");
            }
        }
        $target = $scope === 'all' ? 0 : $target;
        $values = ['pinned' => $pinned, 'required' => (int) Input::yes($required, 'required'), 'created_by' => $user, 'created_at' => $this->app->now()];
        $this->app->db->write(function () use ($id, $scope, $target, $values, $package, $user, $pinned): void {
            $this->app->db->insertOnce('qm_assignments', ['package_id' => $id, 'scope' => $scope, 'target' => $target] + $values, 'package_id');
            $row = $this->app->db->one('SELECT id FROM qm_assignments WHERE package_id = ? AND scope = ? AND target = ?', [$id, $scope, $target]);
            $this->app->db->update('qm_assignments', $values, (int) $row['id']);
            $this->app->packages->log($package, $user, 'assigned', $pinned, $scope.':'.$target);
        });
        return $this->assignments($id);
    }

    public function unassign(mixed $assignment_id): array
    {
        $user = $this->app->access->user();
        $row = $this->app->db->one('SELECT * FROM qm_assignments WHERE id = ?', [Input::id($assignment_id)]) ?? throw new AccessDeniedException();
        $package = $this->app->service->need($row['package_id']);
        $target = (int) $row['target'];
        $may = match ($row['scope']) {
            'all' => $this->app->access->siteManager($user),
            'project' => $this->app->access->manages($user, $target),
            default => $target === $user || $this->app->access->manages($user, (int) $package['project_id']),
        };
        if (!$may) {
            throw new AccessDeniedException();
        }
        $this->app->db->change('DELETE FROM qm_assignments WHERE id = ?', [(int) $row['id']]);
        $this->app->packages->log($package, $user, 'unassigned', 0, $row['scope'].':'.$target);
        return $this->assignments($row['package_id']);
    }

    /** Whom something was given to, in words, for the one who asks. The names of projects they are not on stay out of it. */
    public function to(string $scope, int $target, bool $manages): string
    {
        $user = $this->app->access->user();
        return match ($scope) {
            'all' => 'everyone',
            'project' => $this->app->access->role($user, $target) === '' ? 'a project' : 'the project '.$this->app->container['projectModel']->getById($target)['name'],
            default => $manages || $target === $user ? $this->app->service->username($target) : 'one person',
        };
    }

    public function assignments(mixed $package_id): array
    {
        $package = $this->app->service->need($package_id);
        $user = $this->app->access->user();
        $all = $this->app->access->manages($user, (int) $package['project_id']);
        $rows = array_filter($this->app->db->all('SELECT * FROM qm_assignments WHERE package_id = ? ORDER BY scope, target', [(int) $package['id']]), fn (array $a): bool => $all || $a['scope'] === 'all'
            || ($a['scope'] === 'user' ? (int) $a['target'] === $user : $this->app->access->role($user, (int) $a['target']) !== ''));
        return ['assignments' => array_values(array_map(fn (array $a): array => ['id' => (int) $a['id'], 'scope' => $a['scope'], 'target' => (int) $a['target'], 'to' => $this->to($a['scope'], (int) $a['target'], $all), 'pinned' => (int) $a['pinned'], 'required' => (bool) $a['required']], $rows))];
    }

    /** What a project gives its people. */
    public function projectPackages(mixed $project_id): array
    {
        $user = $this->app->access->user();
        $project = Input::id($project_id);
        if ($this->app->access->role($user, $project) === '') {
            throw new AccessDeniedException();
        }
        $rows = fn (string $where, array $values): array => $this->app->db->all("SELECT a.id AS assignment_id, a.scope, a.target, a.pinned, a.required, p.* FROM qm_assignments a JOIN qm_packages p ON p.id = a.package_id WHERE $where ORDER BY p.name, a.target", $values);
        $manages = $this->app->access->manages($user, $project);
        $sets = null;
        $view = function (array $r) use ($user, $project, $manages, &$sets): array {
            $people = null;
            if ($this->app->access->manages($user, (int) $r['project_id'])) {
                $people = $this->saidOf((int) $r['id'], $r['scope'] === 'user' ? (int) $r['target'] : 0, $sets ??= $this->setsOf($project));
            }
            return ['assignment_id' => (int) $r['assignment_id'], 'pinned' => (int) $r['pinned'], 'required' => (bool) $r['required'], 'to' => $this->to($r['scope'], (int) $r['target'], $manages), 'target' => (int) $r['target'], 'people' => $people] + $this->app->service->view($r);
        };
        // What the project itself gives comes first. The rest is there to read: what everyone has, and what one person got here.
        return [
            'packages' => array_map($view, $rows("a.scope = 'project' AND a.target = ?", [$project])),
            'personal' => array_map($view, array_values(array_filter($rows("a.scope = 'user' AND p.project_id = ?", [$project]), static fn (array $r): bool => $manages || (int) $r['target'] === $user))),
            'shared' => array_map($view, $rows("a.scope = 'all'", [])),
            'may_manage' => $manages,
            'agent_review' => $this->app->service->ruleBy($project) === 0,
        ];
    }

    /** What each person of a project should have. @return array<int, array{name: string, entries: list<array>}> */
    private function setsOf(int $project): array
    {
        $sets = [];
        foreach ($this->app->container['projectUserRoleModel']->getAllUsers($project) as $id => $name) {
            if (!$this->app->access->isAgent((int) $id) && $this->app->access->active((int) $id)) {
                $sets[(int) $id] = ['name' => (string) $name, 'entries' => $this->set((int) $id)['entries']];
            }
        }
        return $sets;
    }

    /** What the people of a project said about a package. @return list<array{name: string, decision: string, version: int}> */
    private function saidOf(int $package, int $only, array $sets): array
    {
        $out = [];
        foreach ($only > 0 ? array_intersect_key($sets, [$only => 1]) : $sets as ['name' => $name, 'entries' => $entries]) {
            foreach ($entries as $e) {
                if ($e['package_id'] === $package && $e['offered'] !== null) {
                    $out[] = ['name' => $name, 'decision' => ['yes' => 'accepted', 'no' => 'declined', '' => 'waiting'][$e['decision']], 'version' => $e['offered']['version']];
                    break;
                }
            }
        }
        return $out;
    }

    // The set a person's devices should have

    /**
     * Everything a person's devices should have, whole, with a number that grows whenever it changes.
     *
     * @return array{number: int, hash: string, complete: true, count: int, entries: list<array>}
     */
    public function set(int $user): array
    {
        $entries = $this->entries($user);
        $hash = hash('sha256', Store::json($entries));
        $row = $this->app->db->one('SELECT number, hash FROM qm_sets WHERE user_id = ?', [$user]);
        if ($row === null || $row['hash'] !== $hash) {
            $row = $this->app->db->write(function () use ($user, $hash): array {
                $this->app->db->insertOnce('qm_sets', ['user_id' => $user, 'number' => 0, 'hash' => '', 'at' => 0], 'user_id');
                $row = $this->app->db->hold('qm_sets', 'user_id = ?', [$user]);
                if ($row['hash'] !== $hash) {
                    $row = ['number' => (int) $row['number'] + 1, 'hash' => $hash];
                    $this->app->db->change('UPDATE qm_sets SET number = ?, hash = ?, at = ? WHERE user_id = ?', [$row['number'], $hash, $this->app->now(), $user]);
                }
                return $row;
            });
        }
        return ['number' => (int) $row['number'], 'hash' => $hash, 'complete' => true, 'count' => count($entries), 'entries' => $entries];
    }

    /** @return list<array> one entry for each package and place (0 is the whole computer, else the checkouts of a project) */
    private function entries(int $user): array
    {
        if ($user === 0 || !$this->app->access->active($user)) {
            return [];
        }
        $projects = $this->app->access->projects($user);
        $wide = $narrow = [];
        foreach ($this->app->db->all('SELECT a.scope, a.target, a.pinned, a.required, p.* FROM qm_assignments a JOIN qm_packages p ON p.id = a.package_id ORDER BY p.name, a.scope, a.target') as $a) {
            $target = (int) $a['target'];
            $home = $a['project_id'] === null ? null : (int) $a['project_id'];
            if (($home !== null && !isset($projects[$home]) && !($a['scope'] === 'user' && $target === $user && $this->app->access->sees($user, $a))) || ($a['scope'] === 'user' && $target !== $user) || ($a['scope'] === 'project' && !isset($projects[$target]))) {
                continue;
            }
            if ($a['scope'] === 'project') {
                $narrow[$a['id']][$target] = $a;
            } elseif (!isset($wide[$a['id']]) || $a['scope'] === 'user') {
                $wide[$a['id']] = $a;
            }
        }
        $entries = [];
        foreach ($wide as $a) {
            $entries[] = $this->entry($user, $a, 0, '');
        }
        foreach (array_diff_key($narrow, $wide) as $places) {
            foreach ($places as $project => $a) {
                $entries[] = $this->entry($user, $a, $project, $projects[$project]);
            }
        }
        $entries = array_values(array_filter($entries));
        usort($entries, static fn (array $a, array $b): int => [$a['name'], $a['project_id']] <=> [$b['name'], $b['project_id']]);
        return $entries;
    }

    private function entry(int $user, array $a, int $project, string $projectName): ?array
    {
        $id = (int) $a['id'];
        $versions = $this->app->db->all('SELECT * FROM qm_versions WHERE package_id = ? AND released_at > 0 ORDER BY number DESC', [$id]);
        $recalled = array_values(array_unique(array_column(array_filter($versions, static fn (array $v): bool => (int) $v['recalled_at'] > 0), 'tree')));
        $out = array_values(array_filter($versions, static fn (array $v): bool => (int) $v['recalled_at'] === 0 && ((int) $a['pinned'] === 0 || (int) $v['number'] <= (int) $a['pinned'])));
        $recalled = array_values(array_diff($recalled, array_column($out, 'tree')));
        if ($out === [] && $recalled === []) {
            return null;
        }
        $said = $this->said($user, $id);
        $install = null;
        foreach ($out as $v) {
            if ($this->accepted($said, $v)) {
                $install = $v;
                break;
            }
        }
        $offered = $out[0] ?? null;
        $brief = static fn (?array $v): ?array => $v === null ? null : ['version' => (int) $v['number'], 'tree' => $v['tree']];
        // Whom the files are from, so that a computer with the same repository can compare them with it.
        $from = static fn (?array $v): array => $v === null ? [] : ['owner' => $v['owner'], 'source' => $v['source'], 'commit' => $v['commit_id']];
        return [
            'package_id' => $id, 'name' => $a['name'], 'project_id' => $project, 'project' => $projectName, 'required' => (bool) $a['required'], 'agents' => json_decode($a['agents'], true) + ['only' => [], 'not' => []],
            'offered' => $brief($offered), 'decision' => $offered === null ? '' : ($install !== null && $install['tree'] === $offered['tree'] ? 'yes' : (($said['no'][$offered['tree']] ?? false) ? 'no' : '')),
            'install' => $install === null ? null : $brief($install) + $from($install), 'recalled' => $recalled,
        ];
    }

    // Consent

    /** What a person said about a package. @return array{auto: bool, yes: array<string, true>, no: array<string, true>, versions: list<array>} */
    private function said(int $user, int $package): array
    {
        $rows = $this->app->db->all('SELECT tree, number, yes FROM qm_decisions WHERE user_id = ? AND package_id = ?', [$user, $package]);
        $yes = array_filter($rows, static fn (array $r): bool => (int) $r['yes'] === 1);
        return [
            'auto' => (int) $this->app->db->value('SELECT auto FROM qm_choices WHERE user_id = ? AND package_id = ?', [$user, $package]) === 1,
            'yes' => array_fill_keys(array_column($yes, 'tree'), true),
            'no' => array_fill_keys(array_column(array_filter($rows, static fn (array $r): bool => (int) $r['yes'] === 0), 'tree'), true),
            'versions' => array_values(array_filter(array_map(fn (array $r): ?array => $this->app->packages->version($package, (int) $r['number']), $yes))),
        ];
    }

    /**
     * The set for a computer that takes it now. The yes a version stood for when it came by itself is written down. When
     * its person says no at the same moment, that no counts: it is never written over, and the set is made anew.
     */
    public function take(int $user): array
    {
        for ($i = 0; $i < 5; $i++) {
            $set = $this->set($user);
            $takes = array_filter($set['entries'], static fn (array $e): bool => $e['install'] !== null);
            $said = $this->answers($user);
            $new = array_filter($takes, static fn (array $e): bool => !isset($said[$e['package_id'].':'.$e['install']['tree']]));
            foreach ($new as $e) {
                $this->receipt($user, $e['package_id'], $this->app->packages->version($e['package_id'], $e['install']['version']));
            }
            $said = $new === [] ? $said : $this->answers($user);
            if (array_filter($takes, static fn (array $e): bool => ($said[$e['package_id'].':'.$e['install']['tree']] ?? 0) !== 1) === []) {
                return $set;
            }
        }
        throw new \RuntimeException('The answers of this person change faster than they can be read.');
    }

    /** @return array<string, int> "package:tree" => 1 for a yes, 0 for a no */
    private function answers(int $user): array
    {
        return array_column(array_map(static fn (array $r): array => [$r['package_id'].':'.$r['tree'], (int) $r['yes']], $this->app->db->all('SELECT package_id, tree, yes FROM qm_decisions WHERE user_id = ?', [$user])), 1, 0);
    }

    /** Are these exact files ones that this person took? Also when the version was taken back since: an edited copy of it stays on a computer. */
    public function holds(int $user, int $package, string $tree): bool
    {
        return $this->app->db->value('SELECT id FROM qm_decisions WHERE user_id = ? AND package_id = ? AND tree = ? AND yes = 1', [$user, $package, $tree]) !== null;
    }

    /** Did this person ever answer for a version of it? Nothing gets onto a computer without a yes, and only who sees a package can give one. */
    public function had(int $user, int $package): bool
    {
        return $this->app->db->value('SELECT id FROM qm_decisions WHERE user_id = ? AND package_id = ? LIMIT 1', [$user, $package]) !== null;
    }

    private function accepted(array $said, array $version): bool
    {
        if (isset($said['yes'][$version['tree']])) {
            return true;
        }
        return $said['auto'] && !isset($said['no'][$version['tree']]) && $said['versions'] !== [] && $this->news($said, $version) === ['risks' => [], 'origin' => []];
    }

    /**
     * What a version has that none of the versions a person accepted had.
     *
     * @return array{risks: list<array>, origin: list<string>}
     */
    private function news(array $said, array $version): array
    {
        $known = [];
        foreach (array_unique(array_column($said['versions'], 'tree')) as $tree) {
            $known += array_column($this->app->store->risks($tree), null, 'key');
        }
        $origin = [];
        if ($said['versions'] !== []) {
            $was = static fn (string $what): array => array_map(strval(...), array_column($said['versions'], $what));
            if (!in_array((string) $version['author'], $was('author'), true)) {
                $origin[] = $this->app->service->username((int) $version['author']).' is a new author here.';
            }
            if (!in_array($version['owner'], $was('owner'), true)) {
                $origin[] = $version['owner'] === 'git' ? 'Git owns this package now.' : 'The board owns this package now.';
            }
            if ($version['owner'] === 'git' && !in_array($version['source'], $was('source'), true)) {
                $origin[] = 'It comes from another place now: '.$version['source'];
            }
        }
        return ['risks' => Risks::fresh($this->app->store->risks($version['tree']), array_values($known)), 'origin' => $origin];
    }

    /** Released versions that wait for your yes, with what is new since the last one you accepted. */
    public function waiting(): array
    {
        return ['packages' => $this->waitingFor($this->app->access->user())];
    }

    /** @return list<array> */
    public function waitingFor(int $user): array
    {
        $list = [];
        foreach ($this->set($user)['entries'] as $e) {
            if ($e['offered'] === null || $e['decision'] !== '' || isset($list[$e['package_id'].':'.$e['offered']['tree']])) {
                continue;
            }
            $list[$e['package_id'].':'.$e['offered']['tree']] = $this->ask($user, $e);
        }
        return array_values($list);
    }

    /**
     * What this person said about the versions that are offered to them now, a yes and a no.
     *
     * @return list<array{package_id: int, name: string, project: string, version: int, tree: string, have: int, decision: string, reason: string, at: int, by_itself: bool}>
     */
    public function answered(int $user): array
    {
        $said = [];
        foreach ($this->app->db->all('SELECT package_id, tree, reason, at FROM qm_decisions WHERE user_id = ?', [$user]) as $r) {
            $said[$r['package_id'].':'.$r['tree']] = $r;
        }
        $auto = array_fill_keys(array_map(intval(...), array_column($this->app->db->all('SELECT package_id FROM qm_choices WHERE user_id = ? AND auto = 1', [$user]), 'package_id')), true);
        $list = [];
        foreach ($this->set($user)['entries'] as $e) {
            if ($e['offered'] !== null && $e['decision'] !== '') {
                $r = $said[$e['package_id'].':'.$e['offered']['tree']] ?? [];
                $list[$e['package_id'].':'.$e['offered']['tree']] ??= ['package_id' => $e['package_id'], 'name' => $e['name'], 'project' => $e['project'], 'version' => $e['offered']['version'], 'tree' => $e['offered']['tree'], 'have' => $e['install']['version'] ?? 0,
                    'decision' => $e['decision'], 'reason' => (string) ($r['reason'] ?? ''), 'at' => (int) ($r['at'] ?? 0), 'by_itself' => isset($auto[$e['package_id']])];
            }
        }
        return array_values($list);
    }

    /** Why this person said no to these files, or nothing. */
    public function reason(int $user, int $package, string $tree): string
    {
        return (string) $this->app->db->value('SELECT reason FROM qm_decisions WHERE user_id = ? AND package_id = ? AND tree = ? AND yes = 0', [$user, $package, $tree]);
    }

    /** How many versions wait for a yes. Cheap enough for every page. */
    public function waits(int $user): int
    {
        return count(array_unique(array_map(static fn (array $e): string => $e['package_id'].':'.$e['offered']['tree'], array_filter($this->set($user)['entries'], static fn (array $e): bool => $e['offered'] !== null && $e['decision'] === ''))));
    }

    /** One offered version with what it brings, also when it was answered already. Null when it is not offered to this person. */
    public function askAbout(int $user, int $package, int $version): ?array
    {
        foreach ($this->set($user)['entries'] as $e) {
            if ($e['package_id'] === $package && ($e['offered']['version'] ?? 0) === $version) {
                return $this->ask($user, $e) + ['decision' => $e['decision']];
            }
        }
        return null;
    }

    private function ask(int $user, array $e): array
    {
        $package = $this->app->packages->find($e['package_id']);
        $version = $this->app->packages->version($e['package_id'], $e['offered']['version']);
        $said = $this->said($user, $e['package_id']);
        $news = $this->news($said, $version);
        // A no does not count: the comparison is with the last version this person accepted, also when it was recalled since.
        usort($said['versions'], static fn (array $a, array $b): int => (int) $b['number'] <=> (int) $a['number']);
        $last = $e['install'] ?? ($said['versions'] === [] ? null : ['version' => (int) $said['versions'][0]['number'], 'tree' => $said['versions'][0]['tree']]);
        $fresh = array_column($news['risks'], 'key', 'key');
        $runs = array_map(static fn (array $r): array => $r + ['new' => isset($fresh[$r['key']])], Risks::programs($this->app->store->risks($version['tree'])));
        return [
            'package_id' => $e['package_id'], 'name' => $e['name'], 'about' => $package['about'], 'project_id' => $e['project_id'], 'project' => $e['project'], 'required' => $e['required'], 'owner' => $package['owner'],
            'version' => $e['offered']['version'], 'tree' => $e['offered']['tree'], 'have' => $e['install']['version'] ?? 0, 'compared_to' => $last['version'] ?? 0, 'note' => $version['note'], 'author' => $this->app->service->username((int) $version['author']), 'by_agent' => (bool) $version['by_agent'],
            'released_by' => $this->app->service->username((int) $version['released_by']), 'released_at' => (int) $version['released_at'],
            'new_risks' => $news['risks'], 'new_origin' => $news['origin'],
            // Where a yes may come from: with something new that can run, only from Kanboard's own page.
            'accept_here' => Risks::running($news['risks']) === [],
            // Everything in it that can run, new or not, so that "text only" is only said when it is true.
            'runs' => $runs, 'text_only' => $runs === [], 'by_itself' => $said['auto'],
            // Only words, and nothing new in them that a person has to look at.
            'plain' => $runs === [] && $news === ['risks' => [], 'origin' => []],
            'skills' => $this->app->store->tree($version['tree'])['skills'],
            'files' => array_map(static fn (array $f): array => array_diff_key($f, ['patch' => 1]), $this->app->service->compare($last['tree'] ?? null, $version['tree'], false)['files']),
            'url' => $this->app->link('decide', ['package_id' => $e['package_id'], 'version' => $e['offered']['version']]),
        ];
    }

    /**
     * Accepts or declines one version. From the API and MCP a version with something new that can run is only declined.
     * reason says why not. Those who manage the package can read it.
     */
    public function decide(mixed $package_id, mixed $version, mixed $tree, mixed $accept, mixed $reason = ''): array
    {
        return $this->record($package_id, $version, $tree, Input::yes($accept, 'accept'), 'api', $reason);
    }

    /** The same, for a person who is signed in to Kanboard in a browser. Only the page's controller calls this. */
    public function decideHere(mixed $package_id, mixed $version, mixed $tree, bool $accept, ?bool $auto = null, mixed $reason = ''): array
    {
        $done = $this->record($package_id, $version, $tree, $accept, 'page', $reason);
        if ($accept && $auto !== null) {
            $this->byItselfHere($package_id, $auto);
        }
        return $done;
    }

    /**
     * One yes for several versions, all or none, each named by its exact files. Only for plain ones: anything else is
     * looked at by itself.
     *
     * @param list<array{0: mixed, 1: mixed, 2: mixed}> $chosen package, version and tree
     */
    public function takePlain(array $chosen): int
    {
        $user = $this->app->access->person();
        $waits = [];
        foreach ($chosen === [] ? [] : $this->waitingFor($user) as $w) {
            $waits[$w['package_id'].':'.$w['version'].':'.$w['tree']] = $w;
        }
        foreach ($chosen as [$package, $version, $tree]) {
            $w = $waits[(is_scalar($package) ? $package : '').':'.(is_scalar($version) ? $version : '').':'.(is_string($tree) ? $tree : '')] ?? throw new InvalidArgumentException('One of these changed or is no longer offered. Nothing was accepted. Look at them again.');
            $w['plain'] || throw new InvalidArgumentException('"'.$w['name'].'" is more than plain text, so look at it by itself. Nothing was accepted.');
        }
        if ($chosen === []) {
            throw new InvalidArgumentException('Nothing was chosen.');
        }
        $this->app->db->write(fn () => array_walk($chosen, fn (array $c) => $this->record($c[0], $c[1], $c[2], true, 'page')));
        return count($chosen);
    }

    private function record(mixed $packageId, mixed $number, mixed $tree, bool $accept, string $via, mixed $reason = ''): array
    {
        $reason = Input::text($reason, 'reason', 300);
        $user = $this->app->access->person();
        $package = $this->app->service->need($packageId);
        $id = (int) $package['id'];
        $version = $this->app->packages->version($id, Input::number($number, 'version', 1));
        if ($version === null || !is_string($tree) || !hash_equals($version['tree'], $tree) || (int) $version['released_at'] === 0 || (int) $version['recalled_at'] > 0) {
            throw new InvalidArgumentException('This version changed or is no longer offered. Look at it again.');
        }
        if ($accept && $via !== 'page' && Risks::running($this->news($this->said($user, $id), $version)['risks']) !== []) {
            throw new InvalidArgumentException('This version brings something new that can run, so accept it on Kanboard: '.$this->app->link('decide', ['package_id' => $id, 'version' => (int) $version['number']]));
        }
        $this->app->db->write(fn () => $this->put($user, $id, $version, $accept, $via, $accept ? '' : $reason));
        return ['package_id' => $id, 'version' => (int) $version['number'], 'accepted' => $accept];
    }

    /** Writes down that something came by itself. What this person said about these files stays, a yes and a no. */
    private function receipt(int $user, int $package, array $version): void
    {
        $this->app->db->insertOnce('qm_decisions', ['user_id' => $user, 'package_id' => $package, 'tree' => $version['tree'], 'number' => (int) $version['number'], 'yes' => 1, 'via' => 'auto', 'at' => $this->app->now()], 'user_id');
    }

    /** What a person says now replaces what they said before. Only their own words come here. */
    private function put(int $user, int $package, array $version, bool $yes, string $via, string $reason): void
    {
        $values = ['number' => (int) $version['number'], 'yes' => (int) $yes, 'via' => $via, 'at' => $this->app->now(), 'reason' => $reason];
        $this->app->db->insertOnce('qm_decisions', ['user_id' => $user, 'package_id' => $package, 'tree' => $version['tree']] + $values, 'user_id');
        $this->app->db->change('UPDATE qm_decisions SET number = ?, yes = ?, via = ?, at = ?, reason = ? WHERE user_id = ? AND package_id = ? AND tree = ?', [...array_values($values), $user, $package, $version['tree']]);
    }

    /** Stops a package from updating by itself. Letting it is a choice made on Kanboard. */
    public function byItself(mixed $package_id, mixed $on): array
    {
        if (Input::yes($on, 'on')) {
            throw new InvalidArgumentException('Choose this on Kanboard: '.$this->app->link('package', ['package_id' => Input::id($package_id)]));
        }
        return $this->byItselfHere($package_id, false);
    }

    public function byItselfHere(mixed $package_id, bool $on): array
    {
        $user = $this->app->access->person();
        $package = $this->app->service->need($package_id);
        $id = (int) $package['id'];
        $this->app->db->write(function () use ($user, $id, $on): void {
            if (!$on) {
                // What came by itself stays, so write down the yes it stood for.
                foreach ($this->set($user)['entries'] as $e) {
                    if ($e['package_id'] === $id && $e['install'] !== null) {
                        $this->receipt($user, $id, $this->app->packages->version($id, $e['install']['version']));
                    }
                }
            }
            $this->app->db->insertOnce('qm_choices', ['user_id' => $user, 'package_id' => $id, 'auto' => 0], 'user_id');
            $this->app->db->change('UPDATE qm_choices SET auto = ? WHERE user_id = ? AND package_id = ?', [(int) $on, $user, $id]);
        });
        return ['package_id' => $id, 'by_itself' => $on];
    }

    public function updatesByItself(int $user, int $package): bool
    {
        return $this->said($user, $package)['auto'];
    }
}
