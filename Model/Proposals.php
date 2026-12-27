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
    public function __construct(private readonly Quartermaster $app)
    {
    }

    /** Suggests changes on top of a version: files to add or change, and paths to leave out. */
    public function propose(mixed $package_id, mixed $base, mixed $title, mixed $files = [], mixed $leave_out = [], mixed $note = '', string $device = ''): array
    {
        $package = $this->app->service->need($package_id);
        $user = $this->app->access->user();
        $base = Input::number($base, 'base', 1);
        $title = Input::text($title, 'title', 190);
        if ($title === '') {
            throw new InvalidArgumentException('Say in one line what you suggest.');
        }
        $row = $this->app->service->row($package, $base);
        $contents = $this->app->service->changed($package, $base, Input::files($files), Input::paths($leave_out));
        $id = $this->app->db->write(function () use ($package, $user, $base, $title, $row, $contents, $note, $device): int {
            $tree = $this->app->store->put($contents);
            if ($tree->hash === $row['tree']) {
                throw new InvalidArgumentException('Nothing is different from version '.$base.'.');
            }
            $same = $this->app->db->value("SELECT id FROM qm_proposals WHERE package_id = ? AND tree = ? AND author = ? AND state = 'open'", [(int) $package['id'], $tree->hash, $user]);
            if ($same !== null) {
                return (int) $same;
            }
            $id = $this->app->db->insert('qm_proposals', ['package_id' => (int) $package['id'], 'base' => $base, 'commit_id' => $row['commit_id'], 'tree' => $tree->hash, 'title' => $title, 'note' => Input::text($note, 'note', 5000), 'author' => $user,
                'by_agent' => (int) $this->app->access->isAgent($user), 'device' => Packages::cut($device, 80), 'state' => 'open', 'created_at' => $this->app->now()]);
            $this->app->packages->log($package, $user, 'proposed', $base, $title);
            return $id;
        });
        return $this->proposal($id);
    }

    /**
     * What someone changed in a copy on a computer. A package the board owns gets it as a new version that waits for a
     * release, when this person may save there and nobody changed the same files. Else it becomes a suggestion.
     */
    public function sendBack(array $body, string $device): array
    {
        $package = $this->app->service->need($body['package_id'] ?? 0);
        $user = $this->app->access->user();
        $base = Input::number($body['base'] ?? 0, 'base', 1);
        $title = Input::text($body['title'] ?? '', 'title', 190);
        if ($package['owner'] === 'board' && $this->app->access->edits($user, $package)) {
            $contents = $this->app->service->changed($package, $base, Input::files($body['files'] ?? []), Input::paths($body['leave_out'] ?? []));
            [$merged, $clash] = $this->onNewest($package, $this->app->store->contents($this->app->service->row($package, $base)['tree']), $contents);
            if ($clash === []) {
                $saved = $this->app->service->save($package['id'], (int) $package['head'], ...$this->asChanges($package, $merged), note: $title.' (from '.$device.')');
                return ['kind' => 'version', 'version' => $saved['version']['number'], 'unchanged' => $saved['unchanged'], 'title' => $title, 'url' => $saved['package']['url'], 'patches' => []];
            }
        }
        return ['kind' => 'suggestion'] + $this->propose($package['id'], $base, $title, $body['files'] ?? [], $body['leave_out'] ?? [], $body['note'] ?? '', $device);
    }

    /** @return array{files: list<array>, leave_out: list<string>} */
    private function asChanges(array $package, array $contents): array
    {
        $now = $this->app->store->contents($this->app->packages->version((int) $package['id'], (int) $package['head'])['tree']);
        $files = [];
        foreach ($contents as $path => $file) {
            if (($now[$path] ?? null) !== $file) {
                $files[] = ['path' => (string) $path, 'content_base64' => base64_encode($file[0]), 'executable' => $file[1]];
            }
        }
        return ['files' => $files, 'leave_out' => array_map(strval(...), array_keys(array_diff_key($now, $contents)))];
    }

    /** Suggestions you may see. state is open or all. */
    public function proposals(mixed $package_id = 0, mixed $state = 'open'): array
    {
        $user = $this->app->access->user();
        $only = Input::number($package_id, 'package_id');
        $only === 0 || $this->app->service->need($only);
        if (!in_array($state, ['open', 'all'], true)) {
            throw new InvalidArgumentException('state is open or all.');
        }
        $rows = $this->app->db->all('SELECT r.*, p.name, p.project_id, p.owner, p.head FROM qm_proposals r JOIN qm_packages p ON p.id = r.package_id WHERE (? = 0 OR r.package_id = ?)'.($state === 'open' ? " AND r.state = 'open'" : '').' ORDER BY r.id DESC LIMIT 200', [$only, $only]);
        return ['proposals' => array_values(array_map($this->brief(...), array_filter($rows, fn (array $r): bool => $this->app->access->sees($user, $r))))];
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
     * One patch for each repository the changed files truly come from: a package can hold folders copied from others.
     *
     * @return list<array{repo: string, commit: string, path: string, patch: string, files: list<string>}>
     */
    private function patches(array $package, string $from, array $row): array
    {
        $source = json_decode($package['source'], true);
        $a = $this->app->store->contents($from);
        $b = $this->app->store->contents($row['tree']);
        $upstream = Shape::upstream($a);
        $out = [];
        foreach (Tree::changed($this->app->store->files($from), $this->app->store->files($row['tree'])) as $path) {
            $there = $upstream[$path] ?? ['repo' => $source['repo'] ?? '', 'commit' => $row['commit_id'], 'path' => (($source['path'] ?? '') === '' ? '' : $source['path'].'/').$path];
            $key = $there['repo'].' '.$there['commit'];
            $out[$key] ??= ['repo' => $there['repo'], 'commit' => $there['commit'], 'files' => [], 'patch' => '', 'copied' => isset($upstream[$path])];
            $out[$key]['files'][] = $there['path'];
            $out[$key]['patch'] .= Patch::between(array_intersect_key($a, [$path => 1]), array_intersect_key($b, [$path => 1]), [$path => $there['path']]);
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
        $this->decides($user, $package, $row);
        if ($package['owner'] !== 'board') {
            throw new InvalidArgumentException('Git owns this package, so bring the change into the repository. The suggestion closes by itself when it arrives from there.');
        }
        [$contents, $clash] = $this->merged($package, $row);
        if ($clash !== []) {
            throw new InvalidArgumentException('Both sides changed the same files since version '.$row['base'].': '.implode(', ', array_slice($clash, 0, 5)).'. Nothing was changed.');
        }
        return $this->app->db->write(function () use ($row, $package, $contents, $user): array {
            $version = $this->app->packages->add((int) $package['id'], (int) $package['head'], Shape::package($contents, $package['name']), (int) $row['author'], ['origin' => 'proposal', 'note' => $row['title']]);
            $this->close($row, 'accepted', $user);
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
        if ((int) $row['author'] === $user && $row['state'] === 'open') {
            $this->close($row, 'withdrew', $user, $reason);
        } else {
            $this->app->access->person();
            $this->decides($user, $package, $row);
            $this->close($row, 'declined', $user, $reason);
        }
        return $this->proposal($row['id']);
    }

    private function decides(int $user, array $package, array $row): void
    {
        if (!$this->app->access->manages($user, (int) $package['project_id'])) {
            throw new AccessDeniedException();
        }
        if ($row['state'] !== 'open') {
            throw new InvalidArgumentException('This suggestion is closed already.');
        }
    }

    private function close(array $row, string $state, int $user, string $reason = ''): void
    {
        $this->app->db->update('qm_proposals', ['state' => $state, 'closed_at' => $this->app->now(), 'closed_by' => $user], (int) $row['id']);
        $this->app->packages->log($this->app->packages->find((int) $row['package_id']), $user, 'proposal '.$state, (int) $row['base'], $row['title'].($reason === '' ? '' : ': '.$reason));
    }

    /** Closes every suggestion whose changes are all in the newest version. */
    public function settle(int $package): int
    {
        $closed = 0;
        $head = $this->app->db->one('SELECT v.tree FROM qm_packages p JOIN qm_versions v ON v.package_id = p.id AND v.number = p.head WHERE p.id = ?', [$package]);
        foreach ($this->app->db->all("SELECT * FROM qm_proposals WHERE package_id = ? AND state = 'open'", [$package]) as $row) {
            $base = $this->app->packages->version($package, (int) $row['base']);
            $now = array_column($this->app->store->files($head['tree']), null, 0);
            $want = array_column($this->app->store->files($row['tree']), null, 0);
            foreach (Tree::changed($this->app->store->files($base['tree']), $this->app->store->files($row['tree'])) as $path) {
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
