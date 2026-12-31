<?php

namespace Kanboard\Plugin\Quartermaster\Model;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;

/**
 * Changes someone suggests against one version. For a package the board owns, a manager takes them over as a new
 * version. For a package Git owns, they leave as a patch or as a branch that a client writes, and they close by
 * themselves when Git has them.
 */
final class Proposals
{
    /** Bytes one suggestion may bring. */
    private const NEW_MAX = 3_000_000;
    /**
     * What is kept of one account, and of everyone together. Anyone with an account may suggest, so this has an end.
     * Suggestions that are closed stay as long as there is room, and leave with their files when there is none.
     */
    private const KEPT = 100;
    private const KEPT_BYTES = 30_000_000;
    private const ALL = 5000;
    private const ALL_BYTES = 1_000_000_000;
    private const EVENTS = 5000;

    public function __construct(private readonly Quartermaster $app)
    {
    }

    /** Suggests changes on top of a version: files to add or change, and paths to leave out. */
    public function propose(mixed $package_id, mixed $base, mixed $title, mixed $files = [], mixed $leave_out = [], mixed $note = ''): array
    {
        $package = $this->app->service->need($package_id);
        return $this->proposal($this->add($package, $this->app->service->row($package, Input::number($base, 'base', 1)), $title, $files, $leave_out, $note, ''));
    }

    /** Suggests an old version again, for a package that Git owns or that its managers save. */
    public function again(mixed $package_id, mixed $version): array
    {
        $package = $this->app->service->need($package_id);
        $old = $this->app->service->row($package, Input::number($version, 'version', 1));
        $contents = $this->app->store->contents($old['tree']);
        $files = array_map(static fn (string|int $path, array $f): array => ['path' => (string) $path, 'content_base64' => base64_encode($f[0]), 'executable' => $f[1]], array_keys($contents), $contents);
        $gone = array_values(array_diff(array_column($this->app->store->files($this->app->service->row($package, 0)['tree']), 0), array_column($files, 'path')));
        return $this->propose($package['id'], $package['head'], 'Version '.$old['number'].' again', $files, $gone);
    }

    /**
     * What someone changed in a copy on a computer. It is always a suggestion, also when its person may save. A computer
     * only knows the files its person took, so it suggests on top of those alone, and its answer is a receipt: nothing in
     * it was not on that computer already.
     */
    public function sendBack(array $body, string $device): array
    {
        $package = $this->app->service->need($body['package_id'] ?? 0);
        $version = $this->app->packages->version((int) $package['id'], Input::number($body['base'] ?? 0, 'base', 1));
        if ($version === null || !$this->app->people->holds($this->app->access->user(), (int) $package['id'], $version['tree'])) {
            throw new AccessDeniedException();
        }
        $id = $this->add($package, $version, $body['title'] ?? '', $body['files'] ?? [], $body['leave_out'] ?? [], $body['note'] ?? '', $device);
        $row = $this->app->db->one('SELECT * FROM qm_proposals WHERE id = ?', [$id]);
        return ['kind' => 'suggestion', 'id' => $id, 'base' => (int) $row['base'], 'commit' => $row['commit_id'], 'title' => $row['title'], 'url' => $this->app->link('proposal', ['proposal_id' => $id]),
            'patches' => $version['owner'] === 'git' ? $this->patches($package, $version['tree'], $row) : []];
    }

    /** @param array $row the version it is made on */
    private function add(array $package, array $row, mixed $title, mixed $files, mixed $leaveOut, mixed $note, string $device): int
    {
        $user = $this->app->access->user();
        $base = (int) $row['number'];
        $title = Input::text($title, 'title', 190);
        if ($title === '') {
            throw new InvalidArgumentException('Say in one line what you suggest.');
        }
        $contents = $this->app->service->changed($package, $base, Input::files($files), Input::paths($leaveOut));
        $had = array_column($this->app->store->files($row['tree']), 3, 3);
        $new = array_sum(array_map(static fn (array $f): int => isset($had[hash('sha256', $f[0])]) ? 0 : strlen($f[0]), $contents));
        if ($new > self::NEW_MAX) {
            throw new InvalidArgumentException('A suggestion can bring up to 3 MB of new contents. Ask someone who manages this package to save it.');
        }
        return $this->app->db->write(function () use ($package, $user, $base, $title, $row, $contents, $note, $device, $new): int {
            $tree = $this->app->store->put($contents);
            if ($tree->hash === $row['tree']) {
                throw new InvalidArgumentException('Nothing is different from version '.$base.'.');
            }
            $same = $this->app->db->value("SELECT id FROM qm_proposals WHERE package_id = ? AND base = ? AND tree = ? AND author = ? AND state = 'open'", [(int) $package['id'], $base, $tree->hash, $user]);
            if ($same !== null) {
                return (int) $same;
            }
            $id = $this->app->db->insert('qm_proposals', ['package_id' => (int) $package['id'], 'base' => $base, 'commit_id' => $row['commit_id'], 'tree' => $tree->hash, 'title' => $title, 'note' => Input::text($note, 'note', 5000), 'author' => $user,
                'by_agent' => (int) $this->app->access->isAgent($user), 'device' => Packages::cut($device, 80), 'state' => 'open', 'size' => $new + $this->app->store->lists($tree->hash), 'created_at' => $this->app->now()]);
            $this->makeRoom($user);
            $this->app->packages->log($package, $user, 'proposed', $base, $title);
            return $id;
        });
    }

    /** Inside the transaction that adds a suggestion: is there room for it? When only closed ones are in the way, they leave. */
    private function makeRoom(int $user): void
    {
        foreach ([['author = ?', [$user], self::KEPT, self::KEPT_BYTES, 'You have %d suggestions here, or 30 MB of them. That is as much as Kanboard keeps for one account. Take back one you no longer need, or ask for an answer to them.'],
            ['0 = ?', [0], self::ALL, self::ALL_BYTES, 'Kanboard keeps no more than %d suggestions, or 1 GB of them, and that much is open. Try again when some are answered.']] as [$whose, $values, $most, $bytes, $says]) {
            $kept = fn (string $state): array => array_map(intval(...), $this->app->db->one("SELECT COUNT(*) AS n, COALESCE(SUM(size), 0) AS size FROM qm_proposals WHERE $whose".$state, $values));
            $all = $kept('');
            if ($all['n'] <= $most && $all['size'] <= $bytes) {
                continue;
            }
            $open = $kept(" AND state = 'open'");
            if ($open['n'] > $most || $open['size'] > $bytes) {
                throw new InvalidArgumentException(sprintf($says, $most));
            }
            $this->app->db->change("DELETE FROM qm_proposals WHERE $whose AND state <> 'open'", $values);
            $this->app->store->sweep();
            // Whoever suggests and takes back all day writes history too. Its end is the same for everyone.
            $last = $this->app->db->value("SELECT id FROM qm_events WHERE what LIKE 'propos%' ORDER BY id DESC LIMIT 1 OFFSET ".self::EVENTS);
            $last === null || $this->app->db->change("DELETE FROM qm_events WHERE what LIKE 'propos%' AND id <= ?", [(int) $last]);
        }
    }

    /** The newest suggestions you may see. state is open or all. */
    public function proposals(mixed $package_id = 0, mixed $state = 'open'): array
    {
        $only = Input::number($package_id, 'package_id');
        $only === 0 || $this->app->service->need($only);
        if (!in_array($state, ['open', 'all'], true)) {
            throw new InvalidArgumentException('state is open or all.');
        }
        return $this->newest(static fn (array $p): bool => $only === 0 || (int) $p['id'] === $only, $state === 'open');
    }

    /** Open suggestions for these packages. @param list<int> $packages */
    public function among(array $packages): array
    {
        return $this->newest(static fn (array $p): bool => in_array((int) $p['id'], $packages, true));
    }

    /** Open suggestions that you may take over or turn down. */
    public function toAnswer(): array
    {
        $user = $this->app->access->user();
        return $this->newest(fn (array $p): bool => $this->app->access->manages($user, (int) $p['project_id']));
    }

    /** The packages are chosen first, so that many suggestions for one of them never hide those for the others you asked about. */
    private function newest(callable $wanted, bool $open = true): array
    {
        $user = $this->app->access->user();
        $packages = array_filter($this->app->db->all('SELECT id, project_id FROM qm_packages'), fn (array $p): bool => $this->app->access->sees($user, $p) && $wanted($p));
        $ids = implode(', ', array_map(static fn (array $p): int => (int) $p['id'], $packages)) ?: '0';
        $rows = $this->app->db->all("SELECT r.*, p.name, p.project_id, p.owner, p.head FROM qm_proposals r JOIN qm_packages p ON p.id = r.package_id WHERE r.package_id IN ($ids)".($open ? " AND r.state = 'open'" : '').' ORDER BY r.id DESC LIMIT 200');
        return ['proposals' => array_map($this->brief(...), $rows)];
    }

    private function brief(array $r): array
    {
        return [
            'id' => (int) $r['id'], 'package_id' => (int) $r['package_id'], 'package' => $r['name'], 'owner' => $r['owner'], 'base' => (int) $r['base'], 'newest' => (int) $r['head'], 'on_old_version' => $r['state'] === 'open' && (int) $r['base'] !== (int) $r['head'], 'commit' => $r['commit_id'], 'title' => $r['title'], 'note' => $r['note'], 'author' => $this->app->service->username((int) $r['author']),
            'by_agent' => (bool) $r['by_agent'], 'device' => $r['device'], 'state' => $r['state'], 'created_at' => (int) $r['created_at'], 'closed_at' => (int) $r['closed_at'], 'closed_by' => $this->app->service->username((int) $r['closed_by']), 'url' => $this->app->link('proposal', ['proposal_id' => (int) $r['id']]),
        ];
    }

    /** @return array{array, array} the proposal and its package */
    private function need(mixed $id): array
    {
        $row = $this->app->db->one('SELECT r.*, p.name, p.project_id, p.owner, p.head FROM qm_proposals r JOIN qm_packages p ON p.id = r.package_id WHERE r.id = ?', [Input::id($id)]) ?? throw new AccessDeniedException();
        return [$row, $this->app->service->need($row['package_id'])];
    }

    /** One suggestion with its changes, what in it can run, and how it reaches Git. */
    public function proposal(mixed $proposal_id): array
    {
        [$row, $package] = $this->need($proposal_id);
        $user = $this->app->access->user();
        $base = $this->app->service->row($package, (int) $row['base']);
        $difference = $this->app->service->compare($base['tree'], $row['tree']);
        $clash = $row['state'] === 'open' ? $this->merged($package, $row)[1] : [];
        return $this->brief($row) + [
            'files' => $difference['files'], 'new_risks' => $difference['new_risks'], 'conflicts' => $clash,
            'patches' => $package['owner'] === 'git' ? $this->patches($package, $base['tree'], $row) : [],
            'may_decide' => $row['state'] === 'open' && !$this->app->access->isAgent($user) && $this->app->access->manages($user, (int) $package['project_id']),
            'may_withdraw' => $row['state'] === 'open' && (int) $row['author'] === $user,
        ];
    }

    /**
     * One patch for each repository the changed files truly come from: a package can hold folders copied from others. A
     * patch that is too large to answer is left out as a whole, because half of one is worth nothing.
     *
     * @return list<array{repo: string, commit: string, patch: string, too_large: bool, copied: bool, files: list<string>}>
     */
    private function patches(array $package, string $from, array $row): array
    {
        $source = json_decode($package['source'], true);
        $a = $this->app->store->contents($from);
        $b = $this->app->store->contents($row['tree']);
        $upstream = Shape::upstream($a);
        $patches = new Patch();
        $out = [];
        foreach (Tree::changed($this->app->store->files($from), $this->app->store->files($row['tree'])) as $path) {
            $there = $upstream[$path] ?? ['repo' => $source['repo'] ?? '', 'commit' => $row['commit_id'], 'path' => (($source['path'] ?? '') === '' ? '' : $source['path'].'/').$path];
            $key = $there['repo'].' '.$there['commit'];
            $out[$key] ??= ['repo' => $there['repo'], 'commit' => $there['commit'], 'files' => [], 'patch' => '', 'too_large' => false, 'copied' => isset($upstream[$path])];
            $out[$key]['files'][] = $there['path'];
            $patch = $out[$key]['too_large'] ? null : $patches->between(array_intersect_key($a, [$path => 1]), array_intersect_key($b, [$path => 1]), [$path => $there['path']]);
            $out[$key] = ['patch' => $patch === null ? '' : $out[$key]['patch'].$patch, 'too_large' => $patch === null] + $out[$key];
        }
        return array_values($out);
    }

    /**
     * The newest version with the suggestion on top, file by file.
     *
     * @return array{array<string, array{string, bool}>, list<string>} contents, and the paths both sides changed
     */
    private function merged(array $package, array $row): array
    {
        return $this->onNewest($package, $this->app->store->contents($this->app->service->row($package, (int) $row['base'])['tree']), $this->app->store->contents($row['tree']));
    }

    /** @return array{array<string, array{string, bool}>, list<string>} */
    private function onNewest(array $package, array $base, array $want): array
    {
        $now = $this->app->store->contents($this->app->packages->version((int) $package['id'], (int) $package['head'])['tree']);
        $clash = [];
        foreach (array_unique([...array_keys($base), ...array_keys($want)]) as $path) {
            $was = $base[$path] ?? null;
            $new = $want[$path] ?? null;
            $is = $now[$path] ?? null;
            if ($was === $new || $is === $new) {
                continue;
            }
            if ($is !== $was) {
                $clash[] = (string) $path;
            } elseif ($new === null) {
                unset($now[$path]);
            } else {
                $now[$path] = $new;
            }
        }
        return [$now, $clash];
    }

    /** Takes a suggestion over as a new version of a package the board owns. It still has to be released. */
    public function accept(mixed $proposal_id): array
    {
        $user = $this->app->access->person();
        [$row, $package] = $this->need($proposal_id);
        $this->decides($user, $package);
        if ($package['owner'] !== 'board') {
            throw new InvalidArgumentException('Git owns this package, so bring the change into the repository. The suggestion closes by itself when it arrives from there.');
        }
        return $this->app->db->write(function () use ($row, $package, $user): array {
            $this->close($row, 'accepted', $user);
            [$contents, $clash] = $this->merged($package, $row);
            if ($clash !== []) {
                throw new InvalidArgumentException('Both sides changed the same files since version '.$row['base'].': '.implode(', ', array_slice($clash, 0, 5)).'. Nothing was changed.');
            }
            $version = $this->app->packages->add((int) $package['id'], (int) $package['head'], Shape::package($contents, $package['name']), (int) $row['author'], ['origin' => 'proposal', 'note' => $row['title'], 'owner' => 'board']);
            $saved = $this->app->packages->find((int) $package['id']);
            return ['proposal' => $this->proposal($row['id']), 'version' => $version === null ? (int) $saved['head'] : (int) $version['number']];
        });
    }

    /** Turns a suggestion down, or takes your own back. */
    public function decline(mixed $proposal_id, mixed $reason = ''): array
    {
        [$row, $package] = $this->need($proposal_id);
        $user = $this->app->access->user();
        $reason = Input::text($reason, 'reason', 300);
        $own = (int) $row['author'] === $user && $row['state'] === 'open';
        if (!$own) {
            $this->app->access->person();
            $this->decides($user, $package);
        }
        $this->app->db->write(fn () => $this->close($row, $own ? 'withdrew' : 'declined', $user, $reason));
        return $this->proposal($row['id']);
    }

    private function decides(int $user, array $package): void
    {
        if (!$this->app->access->manages($user, (int) $package['project_id'])) {
            throw new AccessDeniedException();
        }
    }

    /** Inside a write transaction. Of two people who answer at the same moment, only the first one does. */
    private function close(array $row, string $state, int $user, string $reason = ''): void
    {
        $this->app->store->lock();
        if ($this->app->db->change("UPDATE qm_proposals SET state = ?, closed_at = ?, closed_by = ? WHERE id = ? AND state = 'open'", [$state, $this->app->now(), $user, (int) $row['id']]) !== 1) {
            throw new InvalidArgumentException('This suggestion is closed already.');
        }
        $this->app->packages->log($this->app->packages->find((int) $row['package_id']), $user, 'proposal '.$state, (int) $row['base'], $row['title'].($reason === '' ? '' : ': '.$reason));
    }

    /** Closes every suggestion whose changes are all in the newest version. */
    public function settle(int $package): int
    {
        return $this->app->db->write(fn (): int => $this->settleNow($package));
    }

    private function settleNow(int $package): int
    {
        $this->app->store->lock();
        $closed = 0;
        $head = $this->app->db->one('SELECT v.tree FROM qm_packages p JOIN qm_versions v ON v.package_id = p.id AND v.number = p.head WHERE p.id = ?', [$package]);
        $now = array_column($this->app->store->files($head['tree']), null, 0);
        $bases = [];
        foreach ($this->app->db->all("SELECT r.*, v.tree AS base_tree FROM qm_proposals r JOIN qm_versions v ON v.package_id = r.package_id AND v.number = r.base WHERE r.package_id = ? AND r.state = 'open' ORDER BY r.base", [$package]) as $row) {
            $bases = [$row['base_tree'] => $bases[$row['base_tree']] ?? $this->app->store->files($row['base_tree'])];
            $files = $this->app->store->files($row['tree']);
            $want = array_column($files, null, 0);
            foreach (Tree::changed($bases[$row['base_tree']], $files) as $path) {
                if (($now[$path] ?? null) !== ($want[$path] ?? null)) {
                    continue 2;
                }
            }
            $this->close($row, 'merged', 0);
            $closed++;
        }
        return $closed;
    }
}
