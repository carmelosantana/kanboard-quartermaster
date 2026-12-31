<?php

namespace Kanboard\Plugin\Quartermaster\Model;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;

/**
 * The library: packages, versions, saving, releasing. The pages, the JSON-RPC API, the MCP tools and the devices all
 * call these methods, so every rule about who may do what is asked here, once.
 *
 * A wrong value throws InvalidArgumentException with one plain sentence. "Not yours" and "not there" are both
 * AccessDeniedException. Parameter names are part of the API.
 */
final class Service
{
    private const PAGE = 50;
    /** Files longer than this are not compared line by line, and all comparisons in one answer are no longer than that. */
    private const PATCH_MAX = 300_000;
    private const PATCHES_MAX = 2_000_000;

    public function __construct(private readonly Quartermaster $app)
    {
    }

    /** The package, for someone who may see it. */
    public function need(mixed $package_id, string $right = 'sees'): array
    {
        $user = $this->app->access->user();
        $package = $this->app->packages->find(Input::id($package_id));
        if ($package === null || !$this->app->access->sees($user, $package)
            || ($right === 'edits' && !$this->app->access->edits($user, $package))
            || ($right === 'manages' && !$this->app->access->manages($user, (int) $package['project_id']))) {
            throw new AccessDeniedException();
        }
        return $package;
    }

    /** Runs a change on behalf of a person, never of an agent. */
    private function managed(mixed $package_id): array
    {
        $this->app->access->person();
        return $this->need($package_id, 'manages');
    }

    // Reading

    /** Every package you may see. project_id 0 is the site's own; leave it out for all. */
    public function packages(mixed $project_id = null, mixed $search = ''): array
    {
        $user = $this->app->access->user();
        $project = $project_id === null || $project_id === '' ? null : Input::number($project_id, 'project_id');
        $search = mb_strtolower(Input::text($search, 'search', 200));
        $rows = $this->app->db->all('SELECT p.*, t.skills, t.size, v.author, v.by_agent, v.created_at AS saved_at, (SELECT COUNT(*) FROM qm_proposals r WHERE r.package_id = p.id AND r.state = \'open\') AS proposals FROM qm_packages p LEFT JOIN qm_versions v ON v.package_id = p.id AND v.number = p.head LEFT JOIN qm_trees t ON t.hash = v.tree ORDER BY p.name');
        $sees = [];
        $out = [];
        foreach ($rows as $row) {
            $home = (int) $row['project_id'];
            if (($project !== null && $project !== $home) || !($sees[$home] ??= $this->app->access->sees($user, $row))
                || ($search !== '' && !str_contains(mb_strtolower($row['name'].' '.$row['about'].' '.$row['skills']), $search))) {
                continue;
            }
            $out[] = $this->view($row) + ['skills' => array_column(json_decode($row['skills'] ?? '[]', true), 'name'), 'size' => (int) $row['size'],
                'saved_by' => $this->username((int) $row['author']), 'by_agent' => (bool) $row['by_agent'], 'saved_at' => (int) $row['saved_at'], 'proposals' => (int) $row['proposals']];
        }
        return ['packages' => $out, 'may_add' => $this->app->access->mayAdd($user, (int) $project)];
    }

    public function package(mixed $package_id): array
    {
        $package = $this->need($package_id);
        $user = $this->app->access->user();
        return $this->view($package) + [
            'may_edit' => $this->app->access->edits($user, $package),
            'may_manage' => $this->app->access->manages($user, (int) $package['project_id']),
            'is_agent' => $this->app->access->isAgent($user),
        ];
    }

    /** What everyone who sees a package gets to know about it. */
    public function view(array $p): array
    {
        $project = $p['project_id'] === null ? null : $this->app->container['projectModel']->getById((int) $p['project_id']);
        $source = json_decode($p['source'], true);
        return [
            'id' => (int) $p['id'], 'name' => $p['name'], 'about' => $p['about'], 'project_id' => (int) $p['project_id'], 'project' => $project['name'] ?? '',
            'owner' => $p['owner'], 'source' => $source === [] ? null : $source + ['label' => Sources::label($source)], 'agents' => json_decode($p['agents'], true) + ['only' => [], 'not' => []],
            'head' => (int) $p['head'], 'released' => (int) ($this->app->packages->released((int) $p['id'])['number'] ?? 0),
            'created_at' => (int) $p['created_at'], 'updated_at' => (int) $p['updated_at'], 'checked_at' => (int) $p['checked_at'], 'trouble' => $p['trouble'],
            'url' => $this->app->link('package', ['package_id' => (int) $p['id']]),
        ];
    }

    public function viewVersion(array $v): array
    {
        return [
            'number' => (int) $v['number'], 'tree' => $v['tree'], 'base' => (int) $v['base'], 'origin' => $v['origin'], 'note' => $v['note'],
            'author' => $this->username((int) $v['author']), 'by_agent' => (bool) $v['by_agent'], 'owner' => $v['owner'], 'source' => $v['source'], 'commit' => $v['commit_id'], 'created_at' => (int) $v['created_at'],
            'state' => (int) $v['recalled_at'] > 0 ? 'recalled' : ((int) $v['released_at'] > 0 ? 'released' : 'saved'),
            'released_at' => (int) $v['released_at'], 'released_by' => $this->username((int) $v['released_by']), 'recalled_at' => (int) $v['recalled_at'], 'recalled_by' => $this->username((int) $v['recalled_by']), 'reason' => $v['reason'],
        ];
    }

    public function username(int $user): string
    {
        return $user === 0 ? '' : (string) ($this->app->container['userModel']->getById($user)['username'] ?? '');
    }

    public function versions(mixed $package_id, mixed $before = 0): array
    {
        $package = $this->need($package_id);
        $before = Input::number($before, 'before') ?: 2147483647;
        $rows = $this->app->db->all('SELECT * FROM qm_versions WHERE package_id = ? AND number < ? ORDER BY number DESC LIMIT '.(self::PAGE + 1), [(int) $package['id'], $before]);
        $more = count($rows) > self::PAGE;
        $rows = array_slice($rows, 0, self::PAGE);
        return ['versions' => array_map($this->viewVersion(...), $rows), 'next_before' => $more ? (int) end($rows)['number'] : null];
    }

    /** One version with its files, its skills and what in it can run. Version 0 is the newest. */
    public function version(mixed $package_id, mixed $version = 0): array
    {
        $package = $this->need($package_id);
        $row = $this->row($package, $version);
        $tree = $this->app->store->tree($row['tree']);
        return $this->viewVersion($row) + [
            'size' => $tree['size'], 'skills' => $tree['skills'], 'risks' => $tree['risks'],
            'files' => array_map(static fn (array $f): array => ['path' => $f[0], 'executable' => $f[1], 'size' => $f[2], 'sha256' => $f[3]], $tree['files']),
        ];
    }

    public function row(array $package, mixed $version): array
    {
        $number = Input::number($version, 'version') ?: (int) $package['head'];
        return $this->app->packages->version((int) $package['id'], $number) ?? throw new InvalidArgumentException("There is no version $number.");
    }

    public function file(mixed $package_id, mixed $path, mixed $version = 0): array
    {
        $package = $this->need($package_id);
        $row = $this->row($package, $version);
        $file = array_column($this->app->store->files($row['tree']), null, 0)[is_string($path) ? $path : ''] ?? throw new InvalidArgumentException('There is no such file in this version.');
        $bytes = (string) $this->app->store->bytes($file[3]);
        $text = Patch::isText($bytes);
        return ['number' => (int) $row['number'], 'path' => $file[0], 'executable' => $file[1], 'size' => $file[2], 'sha256' => $file[3], 'text' => $text ? $bytes : null, 'content_base64' => $text ? null : base64_encode($bytes)];
    }

    /** What changed from one version to another, and what in the later one is new and can run. */
    public function difference(mixed $package_id, mixed $from, mixed $to = 0): array
    {
        $package = $this->need($package_id);
        $new = $this->row($package, $to);
        $from = Input::number($from, 'from');
        $old = $from === 0 ? null : $this->row($package, $from);
        return ['from' => $from, 'to' => (int) $new['number']] + $this->compare($old['tree'] ?? null, $new['tree']);
    }

    /** @return array{files: list<array>, new_risks: list<array>} without lines only the names of the files are compared */
    public function compare(?string $old, string $new, bool $lines = true): array
    {
        $store = $this->app->store;
        $a = array_column($old === null ? [] : $store->files($old), null, 0);
        $b = array_column($store->files($new), null, 0);
        $files = [];
        $patches = new Patch(self::PATCHES_MAX);
        foreach (Tree::difference(array_values($a), array_values($b)) as $kind => $paths) {
            foreach ($paths as $path) {
                $patch = null;
                if ($lines && max($a[$path][2] ?? 0, $b[$path][2] ?? 0) <= self::PATCH_MAX) {
                    [$was, $is] = [isset($a[$path]) ? (string) $store->bytes($a[$path][3]) : '', isset($b[$path]) ? (string) $store->bytes($b[$path][3]) : ''];
                    $patch = Patch::isText($was) && Patch::isText($is) ? $patches->hunks($was, $is) : null;
                }
                $files[] = ['path' => $path, 'change' => $kind, 'size' => $b[$path][2] ?? 0, 'executable' => $b[$path][1] ?? false, 'was_executable' => $a[$path][1] ?? false, 'patch' => $patch];
            }
        }
        usort($files, static fn (array $x, array $y): int => strcmp($x['path'], $y['path']));
        return ['files' => $files, 'new_risks' => Risks::fresh($store->risks($new), $old === null ? [] : $store->risks($old))];
    }

    /**
     * What a draft would change, before anything is saved: the files line by line, and what in it is new and can run.
     *
     * @return array{files: list<array>, new_risks: list<array>}
     */
    public function lookOver(mixed $package_id, mixed $base, mixed $files = [], mixed $leave_out = []): array
    {
        $package = $this->need($package_id);
        $row = $this->row($package, $base);
        $files = Input::files($files);
        $old = $this->app->store->contents($row['tree']);
        $new = $this->onTop($package, $old, $files, Input::paths($leave_out));
        Tree::of($new); // what a save would refuse is refused here, before it is searched
        return ['files' => $this->compareContents($old, $new), 'new_risks' => Risks::fresh(Risks::of($new), $this->app->store->risks($row['tree']))];
    }

    /**
     * Files as the editor sends them. from names the file of that version it was: what the editor does not say, its
     * contents and whether it may run, comes from there, and its lines end the way they did.
     *
     * A few bytes can name a large file many times. So all of it is measured before any of it is read, and every copy is
     * the same string.
     *
     * @return list<array> files in the form save() and propose() take
     */
    public function filled(mixed $package_id, mixed $base, mixed $files): array
    {
        $row = $this->row($this->need($package_id), $base);
        if (!is_array($files) || count($files) > Tree::FILES_MAX) {
            throw new InvalidArgumentException(is_array($files) ? 'A package can have up to 1,000 files.' : 'files must be a list.');
        }
        $there = array_column($this->app->store->files($row['tree']), null, 0);
        $was = $read = [];
        $size = 0;
        foreach ($files as $i => $file) {
            if (is_array($file) && isset($file['from'])) {
                $was[$i] = $there[is_string($file['from']) ? $file['from'] : ''] ?? throw new InvalidArgumentException('There is no such file in this version.');
            }
            // What comes as base64 is measured where it is unpacked, one file after the other: Input::files().
            $sent = is_array($file) ? $file['content'] ?? null : null;
            $size += isset($file['content_base64']) ? 0 : (is_string($sent) ? strlen($sent) - substr_count($sent, "\r\n") : $was[$i][2] ?? 0);
        }
        if ($size > Tree::SIZE_MAX) {
            throw new InvalidArgumentException('A package can be up to 10 MB.');
        }
        foreach ($was as $i => [, $executable, , $hash]) {
            if (!isset($files[$i]['content_base64'])) {
                $read[$hash] ??= (string) $this->app->store->bytes($hash);
                $files[$i]['content'] = is_string($files[$i]['content'] ?? null) ? Input::lines($files[$i]['content'], $read[$hash]) : $read[$hash];
            }
            $files[$i] += ['executable' => $executable];
            unset($files[$i]['from']);
        }
        return array_values($files);
    }

    /** The same comparison for files that are not stored. @return list<array> */
    public function compareContents(array $old, array $new): array
    {
        $files = [];
        $patches = new Patch(self::PATCHES_MAX);
        foreach (array_unique([...array_map(strval(...), array_keys($old)), ...array_map(strval(...), array_keys($new))]) as $path) {
            $was = $old[$path] ?? null;
            $is = $new[$path] ?? null;
            if ($was === $is) {
                continue;
            }
            $short = strlen($was[0] ?? '') <= self::PATCH_MAX && strlen($is[0] ?? '') <= self::PATCH_MAX && Patch::isText($was[0] ?? '') && Patch::isText($is[0] ?? '');
            $files[] = ['path' => $path, 'change' => $was === null ? 'added' : ($is === null ? 'gone' : 'changed'), 'size' => strlen($is[0] ?? ''), 'executable' => $is[1] ?? false, 'was_executable' => $was[1] ?? false, 'patch' => $short ? $patches->hunks($was[0] ?? '', $is[0] ?? '') : null];
        }
        usort($files, static fn (array $x, array $y): int => strcmp($x['path'], $y['path']));
        return $files;
    }

    /** Makes a package from a .zip, sent as base64. */
    public function createFromArchive(mixed $name, mixed $archive, mixed $project_id = 0, mixed $note = ''): array
    {
        return $this->create($name, $this->unpack($archive), $project_id, $note);
    }

    /** @return list<array> files in the form create() takes */
    private function unpack(mixed $archive): array
    {
        $bytes = is_string($archive) ? Input::base64($archive, 20_000_000) : null;
        if ($bytes === null || $bytes === false || $bytes === '' || strlen($bytes) > 20_000_000) {
            throw new InvalidArgumentException('archive must be a zip file as base64, up to 20 MB.');
        }
        $file = (string) tempnam(sys_get_temp_dir(), 'qm');
        try {
            file_put_contents($file, $bytes);
            $files = [];
            foreach (Archive::zip($file) as $path => [$text, $executable]) {
                $files[] = ['path' => (string) $path, 'content_base64' => base64_encode($text), 'executable' => $executable];
            }
            return $files;
        } finally {
            @unlink($file);
        }
    }

    /** Everything that happened to a package, newest first. */
    public function history(mixed $package_id, mixed $before = 0): array
    {
        $package = $this->need($package_id);
        $manages = $this->app->access->manages($this->app->access->user(), (int) $package['project_id']);
        $detail = fn (array $e): string => in_array($e['what'], ['assigned', 'unassigned'], true) ? $this->app->people->to(strtok($e['detail'], ':'), (int) strtok(':'), $manages) : $e['detail'];
        $before = Input::number($before, 'before') ?: 2147483647;
        $rows = $this->app->db->all('SELECT * FROM qm_events WHERE package_id = ? AND id < ? ORDER BY id DESC LIMIT '.(self::PAGE + 1), [(int) $package['id'], $before]);
        $more = count($rows) > self::PAGE;
        $rows = array_slice($rows, 0, self::PAGE);
        return ['events' => array_map(fn (array $e): array => ['id' => (int) $e['id'], 'at' => (int) $e['at'], 'actor' => $this->username((int) $e['actor']), 'by_agent' => (bool) $e['by_agent'], 'what' => $e['what'], 'version' => (int) $e['number'], 'detail' => $detail($e), 'package' => $e['name']], $rows), 'next_before' => $more ? (int) end($rows)['id'] : null];
    }

    /** Saved versions that wait for a release by you. */
    public function toRelease(): array
    {
        $user = $this->app->access->user();
        $out = [];
        foreach ($this->app->db->all('SELECT * FROM qm_packages ORDER BY name') as $package) {
            $released = (int) ($this->app->packages->released((int) $package['id'])['number'] ?? 0);
            if ((int) $package['head'] > $released && $this->app->access->manages($user, (int) $package['project_id'])) {
                $version = $this->app->packages->version((int) $package['id'], (int) $package['head']);
                if ((int) $version['recalled_at'] === 0) {
                    $new = Risks::running($this->compare($released === 0 ? null : $this->app->packages->version((int) $package['id'], $released)['tree'], $version['tree'], false)['new_risks']);
                    $programs = count(Risks::programs($new));
                    $out[] = ['package_id' => (int) $package['id'], 'package' => $package['name'], 'released' => $released] + $this->viewVersion($version) + ['new_risks' => $programs, 'new_files' => count($new) - $programs];
                }
            }
        }
        return ['versions' => $out];
    }

    // Changing

    /** Makes a package the board owns. files: a map from path to text, or a list of {path, content or content_base64, executable}. */
    public function create(mixed $name, mixed $files, mixed $project_id = 0, mixed $note = ''): array
    {
        $user = $this->app->access->user();
        $project = Input::number($project_id, 'project_id');
        if (!$this->app->access->mayAdd($user, $project)) {
            throw new AccessDeniedException();
        }
        $name = Shape::name($name);
        $contents = Shape::package(self::plain(Input::files($files)), $name);
        [$package, $version] = $this->app->packages->create($name, $project ?: null, 'board', $contents, $user, ['origin' => 'upload', 'note' => Input::text($note, 'note', 500)]);
        return $this->saved($package, $version, $contents);
    }

    /** @param array<string, array{string, ?bool}> $files */
    private static function plain(array $files): array
    {
        return array_map(static fn (array $f): array => [$f[0], (bool) $f[1]], $files);
    }

    /**
     * Saves changes on top of the version you started from: files to add or change, and paths to leave out. It is
     * refused when a newer version exists. Saving does not release.
     */
    public function save(mixed $package_id, mixed $base, mixed $files = [], mixed $leave_out = [], mixed $note = '', mixed $more_files = []): array
    {
        $package = $this->need($package_id, 'edits');
        $base = Input::number($base, 'base');
        $this->boardOwned($package);
        if ($base !== (int) $package['head']) {
            throw new Stale($base, (int) $package['head']);
        }
        $contents = $this->changed($package, $base, Input::files($files) + Input::files($more_files), Input::paths($leave_out));
        return $this->store($package, $base, $contents, 'edit', Input::text($note, 'note', 500));
    }

    /** Everything new in one step: the files given are the whole version. */
    public function replace(mixed $package_id, mixed $base, mixed $files, mixed $note = ''): array
    {
        $package = $this->need($package_id, 'edits');
        $this->boardOwned($package);
        return $this->store($package, Input::number($base, 'base'), Shape::package(self::plain(Input::files($files)), $package['name']), 'upload', Input::text($note, 'note', 500));
    }

    /** Files of a version with changes put on top. */
    public function changed(array $package, int $base, array $files, array $leaveOut): array
    {
        return $this->onTop($package, $base === 0 ? [] : $this->app->store->contents($this->row($package, $base)['tree']), $files, $leaveOut);
    }

    /** @param array<string, array{string, bool}> $contents */
    private function onTop(array $package, array $contents, array $files, array $leaveOut): array
    {
        foreach ($leaveOut as $path) {
            if (!isset($contents[$path])) {
                throw new InvalidArgumentException('There is no such file to leave out: '.Packages::cut($path, 120));
            }
            unset($contents[$path]);
        }
        foreach ($files as $path => [$bytes, $executable]) {
            $contents[$path] = [$bytes, $executable ?? $contents[$path][1] ?? false];
        }
        return Shape::package($contents, $package['name']);
    }

    /** Brings an old version back as a new one. */
    public function restore(mixed $package_id, mixed $version): array
    {
        $package = $this->need($package_id, 'edits');
        $this->boardOwned($package);
        $old = $this->row($package, $version);
        return $this->store($package, (int) $package['head'], $this->app->store->contents($old['tree']), 'restore', 'Version '.$old['number'].' again');
    }

    private function boardOwned(array $package): void
    {
        if ($package['owner'] !== 'board') {
            throw new InvalidArgumentException('Git owns this package ('.Sources::label(json_decode($package['source'], true)).'), so it is not edited here. Make a proposal instead.');
        }
    }

    private function store(array $package, int $base, array $contents, string $origin, string $note): array
    {
        $user = $this->app->access->user();
        $version = $this->app->packages->add((int) $package['id'], $base, $contents, $user, ['origin' => $origin, 'note' => $note, 'owner' => 'board']);
        if ($version !== null && $this->app->access->isAgent($user)) {
            $this->byRule($package, $version);
        }
        $version === null || $this->app->proposals->settle((int) $package['id']);
        return $this->saved($this->app->packages->find((int) $package['id']), $version, $contents);
    }

    /** A manager may have decided that words an agent changes need no release by hand. What can run always does. */
    private function byRule(array $package, array $version): void
    {
        $this->app->db->write(function () use ($package, $version): void {
            $this->app->db->hold('qm_packages', 'id = ?', [(int) $package['id']]);
            $by = $this->ruleBy((int) $package['project_id']);
            $released = $this->app->packages->released((int) $package['id']);
            if ($by > 0 && $released !== null && (int) $released['number'] === (int) $version['base'] && Risks::running($this->compare($released['tree'], $version['tree'], false)['new_risks']) === []) {
                $this->app->packages->release((int) $package['id'], (int) $version['number'], $by, true);
            }
        });
    }

    /** The manager by whose rule the words of agents go out in a project (0 for the site), or 0 when they wait. The rule ends when its manager is no longer one. */
    public function ruleBy(int $project): int
    {
        $rule = json_decode($this->app->state('review:'.$project), true);
        $by = ($rule['agents'] ?? true) === false ? (int) $rule['by'] : 0;
        return $by > 0 && $this->app->access->active($by) && !$this->app->access->isAgent($by) && $this->app->access->leads($by, $project) ? $by : 0;
    }

    /** What a save answers. $version is null when nothing changed. */
    public function saved(array $package, ?array $version, array $contents): array
    {
        return [
            'package' => $this->view($package),
            'version' => $this->viewVersion($version ?? $this->app->packages->version((int) $package['id'], (int) $package['head'])),
            'unchanged' => $version === null,
            'warnings' => Shape::warnings($contents, $package['name'], $this->app->packages->skillNames((int) $package['id'])),
        ];
    }

    /** Offers a version to everyone the package is assigned to. Only a person who manages it can. Nobody gets it without a yes of their own. */
    public function release(mixed $package_id, mixed $version): array
    {
        $package = $this->managed($package_id);
        $this->app->packages->release((int) $package['id'], Input::number($version, 'version', 1), $this->app->access->user());
        return $this->package($package['id']);
    }

    /** Takes a released version back. Devices go back to the last version their person accepted, or remove the package. */
    public function recall(mixed $package_id, mixed $version, mixed $reason = ''): array
    {
        $package = $this->need($package_id, 'manages');
        $this->app->packages->recall((int) $package['id'], Input::number($version, 'version', 1), $this->app->access->user(), Input::text($reason, 'reason', 190));
        return $this->package($package['id']);
    }

    /** Names the agents a package is for, or the ones it is not for. Two empty lists mean every agent. */
    public function chooseAgents(mixed $package_id, mixed $only = [], mixed $not = []): array
    {
        $package = $this->need($package_id, 'manages');
        $agents = ['only' => self::agentNames($only), 'not' => self::agentNames($not)];
        $this->app->db->update('qm_packages', ['agents' => Store::json($agents), 'updated_at' => $this->app->now()], (int) $package['id']);
        $this->app->packages->log($package, $this->app->access->user(), 'agents', 0, ($agents['only'] === [] ? '' : 'only '.implode(', ', $agents['only']).' ').($agents['not'] === [] ? '' : 'not '.implode(', ', $agents['not'])));
        return $this->package($package['id']);
    }

    /** @return list<string> */
    public static function agentNames(mixed $names): array
    {
        if (!is_array($names) || array_diff(array_filter($names, is_string(...)), Quartermaster::AGENTS) !== [] || count(array_filter($names, is_string(...))) !== count($names)) {
            throw new InvalidArgumentException('Agents are: '.implode(', ', Quartermaster::AGENTS).'.');
        }
        return array_values(array_unique($names));
    }

    /** Whether what an agent saves in a project (0 for the site) waits for a person. When it is off, words go out by this rule. Anything that can run still waits. */
    public function agentReview(mixed $project_id, mixed $on = null): array
    {
        $project = Input::number($project_id, 'project_id');
        $user = $on === null ? $this->app->access->user() : $this->app->access->person();
        if (!$this->app->access->manages($user, $project)) {
            throw new AccessDeniedException();
        }
        if ($on !== null) {
            $this->app->remember('review:'.$project, Store::json(['agents' => Input::yes($on, 'on'), 'by' => $user]));
        }
        return ['project_id' => $project, 'on' => $this->ruleBy($project) === 0];
    }

    /** Deletes a package with every version. Devices remove it on their next sync. */
    public function delete(mixed $package_id, mixed $name): array
    {
        $package = $this->managed($package_id);
        if ($name !== $package['name']) {
            throw new InvalidArgumentException('Give the name of the package to delete it.');
        }
        $this->app->packages->delete((int) $package['id'], $this->app->access->user());
        return ['deleted' => $package['name']];
    }
}
