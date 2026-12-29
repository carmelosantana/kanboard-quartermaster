<?php

namespace Kanboard\Plugin\Quartermaster\Model;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Plugin\Quartermaster\Net\GitHub;

/**
 * Packages that Git owns. The board keeps a read-only copy of one folder of one repository at one commit, and never
 * writes to Git. A copy arrives from a checkout (a computer of someone who has the repository sends it) or from GitHub.
 * Either way it is saved and waits for a person who releases it.
 */
final class Sources
{
    public function __construct(private readonly Quartermaster $app)
    {
    }

    /** For example: github.com/ada/skills, folder plugins/apples, branch main */
    public static function label(array $source): string
    {
        return $source === [] ? '' : trim(($source['repo'] ?? '').(($source['path'] ?? '') === '' ? '' : ', folder '.$source['path']).(($source['ref'] ?? '') === '' ? '' : ', branch '.$source['ref']), ', ');
    }

    /**
     * Takes one package from a checkout. The first request names the files, and the answer says which contents the board
     * does not have. The second one brings them.
     */
    public function push(array $body): array
    {
        $user = $this->app->access->user();
        $name = Shape::name($body['name'] ?? '');
        $source = self::source('checkout', $body['repo'] ?? '', $body['path'] ?? '', $body['ref'] ?? '');
        $commit = self::commit($body['commit'] ?? '');
        $list = $this->files($body['files'] ?? null);
        $tree = Tree::fromFiles($list);
        $package = $this->app->packages->named($name);
        if ($package === null) {
            $project = Input::number($body['project_id'] ?? 0, 'project_id');
            if (!$this->app->access->mayAdd($user, $project)) {
                throw new AccessDeniedException();
            }
            $known = [];
            $last = '';
        } else {
            $package = $this->app->service->need($package['id'], 'edits');
            $old = json_decode($package['source'], true);
            if ($package['owner'] !== 'git') {
                throw new InvalidArgumentException("The board owns \"$name\". Give it to Git on its page first.");
            }
            if ([$old['repo'] ?? '', $old['path'] ?? ''] !== [$source['repo'], $source['path']]) {
                throw new InvalidArgumentException("\"$name\" comes from another place: ".self::label($old).'. Change that on its page first.');
            }
            $head = $this->app->packages->version((int) $package['id'], (int) $package['head']);
            $last = (string) ($old['commit'] ?? '');
            $known = array_column($this->app->store->files($head['tree']), 3, 3);
            if ($head['tree'] === $tree->hash) {
                $this->app->db->write(fn () => $this->arrived((int) $package['id'], ['commit' => $commit] + $source));
                $this->app->proposals->settle((int) $package['id']);
                return ['state' => 'same', 'package_id' => (int) $package['id'], 'version' => (int) $head['number'], 'last_commit' => $last];
            }
        }
        $sent = is_array($body['contents'] ?? null) ? $body['contents'] : [];
        $missing = array_values(array_filter(array_unique(array_column($list, 3)), static fn (string $hash): bool => !isset($known[$hash]) && !isset($sent[$hash])));
        if ($missing !== []) {
            return ['state' => 'needs', 'missing' => $missing, 'last_commit' => $last];
        }
        $contents = [];
        foreach ($list as [$path, $executable, , $hash]) {
            $bytes = isset($sent[$hash]) ? (is_string($sent[$hash]) ? Input::base64($sent[$hash], Tree::FILE_MAX) : null) : $this->app->store->bytes($hash);
            if (!is_string($bytes) || !hash_equals($hash, hash('sha256', $bytes))) {
                throw new InvalidArgumentException('This file arrived damaged: '.Packages::cut($path, 120));
            }
            $contents[$path] = [$bytes, $executable];
        }
        $shaped = Shape::package($contents, $name);
        if (array_keys($shaped) !== array_keys($contents)) {
            throw new InvalidArgumentException('These files are not laid out as a package.');
        }
        $agents = is_array($body['agents'] ?? null) ? ['only' => Service::agentNames($body['agents']['only'] ?? []), 'not' => Service::agentNames($body['agents']['not'] ?? [])] : [];
        return $this->take($package, $name, (int) ($project ?? 0), $contents, ['commit' => $commit] + $source, 'push', Input::text($body['note'] ?? '', 'note', 500), $agents, $user);
    }

    // GitHub

    /**
     * Looks at a public repository and says which packages are in it, what is new in each compared with what is here,
     * and what can run. Nothing is saved.
     */
    public function look(mixed $address, mixed $ref = '', mixed $path = ''): array
    {
        // It makes this server fetch something, so it is for those who can bring it in.
        if (!$this->app->access->addsSomewhere($this->app->access->user())) {
            throw new AccessDeniedException();
        }
        $at = GitHub::address($address);
        $repository = $this->github()->repository($at['owner'], $at['name']);
        $ref = is_string($ref) && $ref !== '' ? $ref : ($at['ref'] ?: $repository['default']);
        $source = self::source('github', 'github.com/'.$repository['name'], is_string($path) && $path !== '' ? trim($path, '/') : $at['path'], $ref);
        $commit = $this->github()->commit($repository['name'], $source['ref']);
        $packages = [];
        foreach ($this->read($repository['name'], $commit, $source['path'] === '' ? null : [$source['path'] => null]) as $folder => $found) {
            $packages[] = ['path' => $folder] + $this->preview($found, ['path' => $folder] + $source);
        }
        return ['repo' => $source['repo'], 'ref' => $source['ref'], 'commit' => $commit, 'licence' => $repository['licence'], 'url' => 'https://github.com/'.$repository['name'].'/tree/'.$commit, 'packages' => $packages];
    }

    private function preview(array $found, array $source): array
    {
        $out = ['name' => $found['name'], 'problem' => $found['problem'] ?? '', 'package_id' => 0, 'state' => 'new', 'files' => [], 'new_risks' => [], 'skills' => [], 'warnings' => []];
        if (!isset($found['contents'])) {
            return ['state' => 'refused'] + $out;
        }
        $package = $this->app->packages->named($found['name']);
        if ($package !== null && !$this->app->access->sees($this->app->access->user(), $package)) {
            return ['problem' => 'The name "'.$found['name'].'" is taken.', 'state' => 'refused'] + $out;
        }
        $tree = Tree::of($found['contents']);
        $risks = Risks::of($found['contents']);
        $head = $package === null ? null : $this->app->packages->version((int) $package['id'], (int) $package['head']);
        $old = $head === null ? [] : $this->app->store->contents($head['tree']);
        $ours = $package !== null && $package['owner'] === 'git' && $this->samePlace($this->json($package), $source);
        $out['package_id'] = (int) ($package['id'] ?? 0);
        $out['state'] = match (true) {
            $package === null => 'new',
            !$ours => 'refused',
            $head['tree'] === $tree->hash => 'same',
            default => 'changed',
        };
        if ($out['state'] === 'refused') {
            $out['problem'] = $package['owner'] === 'board' ? 'The board has a package with this name.' : 'A package with this name comes from '.self::label($this->json($package)).'.';
        }
        $out['tree'] = $tree->hash;
        $out['files'] = $this->app->service->compareContents($old, $found['contents']);
        $out['new_risks'] = Risks::fresh($risks, $head === null ? [] : $this->app->store->risks($head['tree']));
        $out['skills'] = Shape::skills($found['contents']);
        $out['warnings'] = Shape::warnings($found['contents'], $found['name'], $this->app->packages->skillNames((int) ($package['id'] ?? 0)));
        return $out;
    }

    private function samePlace(array $a, array $b): bool
    {
        return strcasecmp($a['repo'] ?? '', $b['repo']) === 0 && ($a['path'] ?? '') === $b['path'];
    }

    /**
     * Brings packages of a repository here at one commit, as versions that wait for a release. paths names the folders
     * from the preview; commit is the one that was looked at.
     */
    public function import(mixed $address, mixed $commit, mixed $paths, mixed $ref = '', mixed $project_id = 0): array
    {
        $user = $this->app->access->user();
        $project = Input::number($project_id, 'project_id');
        if (!$this->app->access->mayAdd($user, $project)) {
            throw new AccessDeniedException();
        }
        $at = GitHub::address($address);
        $commit = self::commit($commit);
        $paths = Input::paths($paths);
        if ($paths === [] || count($paths) > 50) {
            throw new InvalidArgumentException('Choose one or more packages, up to 50.');
        }
        $repository = $this->github()->repository($at['owner'], $at['name']);
        $ref = is_string($ref) && $ref !== '' ? $ref : ($at['ref'] ?: $repository['default']);
        $done = [];
        foreach ($this->read($repository['name'], $this->github()->commit($repository['name'], $commit), array_fill_keys($paths, null)) as $folder => $found) {
            $source = ['repo_id' => $repository['id'], 'commit' => $commit] + self::source('github', 'github.com/'.$repository['name'], $folder, $ref);
            $done[] = ['path' => $folder, 'name' => $found['name']] + $this->bring($found, $source, $project, $user);
        }
        return ['packages' => $done];
    }

    private function bring(array $found, array $source, int $project, int $user): array
    {
        if (!isset($found['contents'])) {
            return ['state' => 'refused', 'problem' => $found['problem']];
        }
        $package = $this->app->packages->named($found['name']);
        if ($package !== null) {
            $package = $this->app->service->need($package['id'], 'edits');
            if ($package['owner'] !== 'git' || !$this->samePlace($this->json($package), $source)) {
                return ['state' => 'refused', 'problem' => 'There is another package with this name.'];
            }
        }
        return $this->take($package, $found['name'], $project, $found['contents'], $source, 'pull', '', [], $user) + ['problem' => ''];
    }

    /**
     * Looks for a new commit of one package. With take it becomes a new version that waits for a release; without, only
     * what would change is told.
     */
    public function checkPackage(mixed $package_id, mixed $take = false): array
    {
        $package = $this->app->service->need($package_id, 'edits');
        $source = $this->json($package);
        if ($package['owner'] !== 'git' || ($source['kind'] ?? '') !== 'github') {
            throw new InvalidArgumentException('This package does not come from GitHub. '.($package['owner'] === 'git' ? 'A computer with the checkout sends it: quartermaster push' : ''));
        }
        return $this->newer($package, $source, Input::yes($take, 'take'), $this->app->access->user());
    }

    private function newer(array $package, array $source, bool $take, int $user): array
    {
        $id = (int) $package['id'];
        $now = $this->app->now();
        try {
            $repo = substr($source['repo'], strlen('github.com/'));
            [$owner, $name] = explode('/', $repo, 2);
            $repository = $this->github()->repository($owner, $name);
            if (isset($source['repo_id']) && $source['repo_id'] !== $repository['id']) {
                throw new InvalidArgumentException('Another repository has this address now. Nothing was read from it.');
            }
            $commit = $this->github()->commit($repo, $source['ref']);
            if ($commit === ($source['commit'] ?? '')) {
                $this->app->db->update('qm_packages', ['checked_at' => $now, 'trouble' => ''], $id);
                return ['state' => 'same', 'commit' => $commit, 'version' => (int) $package['head']];
            }
            $found = $this->read($repo, $commit, [$source['path'] => $package['name']])[$source['path']];
            if (!isset($found['contents'])) {
                throw new InvalidArgumentException($found['problem']);
            }
        } catch (InvalidArgumentException $e) {
            $this->app->db->update('qm_packages', ['checked_at' => $now, 'trouble' => Packages::cut($e->getMessage(), 190)], $id);
            throw $e;
        }
        $source = ['commit' => $commit] + $source;
        if ($take) {
            return ['commit' => $commit] + $this->take($package, $package['name'], 0, $found['contents'], $source, 'pull', '', [], $user);
        }
        $this->app->db->update('qm_packages', ['checked_at' => $now, 'trouble' => ''], $id);
        return ['commit' => $commit, 'version' => (int) $package['head']] + $this->preview(['name' => $package['name']] + $found, $source);
    }

    /** The Foreman job: looks at every package from GitHub, the one that waited longest first. */
    public function checkAll(int $deadline): array
    {
        $new = $bad = $seen = 0;
        foreach ($this->app->db->all("SELECT * FROM qm_packages WHERE owner = 'git' ORDER BY checked_at, id") as $package) {
            $source = $this->json($package);
            if (($source['kind'] ?? '') !== 'github' || $seen >= 15) {
                continue;
            }
            if (time() >= $deadline - 5) {
                break;
            }
            $seen++;
            try {
                // Nobody asked, so whoever brought the package in stands as the author of the copy. A person still releases it.
                $new += $this->newer($package, $source, true, (int) $package['created_by'])['state'] === 'new' ? 1 : 0;
            } catch (InvalidArgumentException) {
                $bad++;
            }
        }
        return ['seen' => $seen, 'new' => $new, 'trouble' => $bad];
    }

    private function github(): GitHub
    {
        $c = $this->app->container;
        return new GitHub(isset($c['quartermasterHttp']) ? $c['quartermasterHttp'] : null);
    }

    /**
     * Reads packages from one commit.
     *
     * @param ?array<string, ?string> $wanted folder => name when it is known; null for every package there is
     * @return array<string, array{name: string, contents?: array, problem?: string}> folder => what is in it
     */
    private function read(string $repo, string $commit, ?array $wanted): array
    {
        return $this->github()->archive($repo, $commit, function (string $file) use ($repo, $commit, $wanted): array {
            $manifests = static fn (string $path): bool => preg_match('~(?:^|/)\.claude-plugin/(?:marketplace|plugin)\.json$~', $path) === 1;
            $list = Archive::tar($file, static fn (string $path, int $size): bool => $size < 1_000_000 && $manifests($path));
            if ($list['comment'] !== $commit) {
                throw new InvalidArgumentException('GitHub sent another commit than the one that was asked for. Nothing was read from it.');
            }
            $json = static fn (string $path): array => json_decode($list['files'][$path][0] ?? '', true) ?: [];
            $folders = [];
            foreach ($json('.claude-plugin/marketplace.json')['plugins'] ?? [] as $plugin) {
                if (is_string($plugin['source'] ?? null) && str_starts_with($plugin['source'], './') && is_string($plugin['name'] ?? null)) {
                    $folders[trim(substr($plugin['source'], 2), '/')] = $plugin['name'];
                }
            }
            $named = $folders;
            $folders = $wanted ?? ($folders ?: ['' => null]);
            $inside = static fn (string $path): ?string => array_find(array_keys($folders), static fn (string|int $f): bool => $f === '' || str_starts_with($path, $f.'/'));
            $all = Archive::tar($file, static fn (string $path): bool => $inside($path) !== null);
            $out = [];
            foreach ($folders as $folder => $name) {
                $folder = (string) $folder;
                $start = $folder === '' ? '' : $folder.'/';
                $name ??= $named[$folder] ?? $json($start.'.claude-plugin/plugin.json')['name'] ?? basename($folder === '' ? $repo : $folder);
                $name = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(is_string($name) ? $name : basename($repo))), '-');
                $out[$folder] = ['name' => $name];
                try {
                    foreach ($all['links'] as $link) {
                        str_starts_with($link, $start) && throw new InvalidArgumentException('It holds a link, so it is refused: '.Packages::cut($link, 120));
                    }
                    $contents = [];
                    foreach ($all['files'] as $path => $f) {
                        str_starts_with((string) $path, $start) && $contents[substr((string) $path, strlen($start))] = $f;
                    }
                    if ($contents === []) {
                        throw new InvalidArgumentException('There is no such folder in the repository.');
                    }
                    Shape::name($name);
                    $shaped = Shape::package($contents, $name);
                    Tree::of($shaped);
                    $out[$folder]['contents'] = $shaped;
                } catch (InvalidArgumentException $e) {
                    $out[$folder]['problem'] = $e->getMessage();
                }
            }
            return $out;
        });
    }

    /** Saves a copy from Git as a new version, or as a new package. */
    private function take(?array $package, string $name, int $project, array $contents, array $source, string $origin, string $note, array $agents, int $user): array
    {
        $facts = ['origin' => $origin, 'note' => $note, 'commit' => $source['commit'], 'source' => $source, 'agents' => $agents];
        return $this->app->db->write(function () use ($package, $name, $project, $contents, $source, $user, $facts): array {
            if ($package === null) {
                [$package, $version] = $this->app->packages->create($name, $project ?: null, 'git', $contents, $user, $facts);
            } else {
                $this->arrived((int) $package['id'], $source);
                $version = $this->app->packages->add((int) $package['id'], (int) $package['head'], $contents, $user, $facts);
            }
            $this->app->proposals->settle((int) $package['id']);
            $saved = $this->app->service->saved($this->app->packages->find((int) $package['id']), $version, $contents);
            return ['state' => $version === null ? 'same' : 'new', 'package_id' => (int) $package['id'], 'version' => $saved['version']['number'], 'warnings' => $saved['warnings'], 'last_commit' => $source['commit']];
        });
    }

    /** Notes the commit a copy came from, inside a write transaction. Only while the package still comes from that place. */
    private function arrived(int $package, array $source): void
    {
        $this->app->store->lock();
        $now = $this->app->db->hold('qm_packages', 'id = ?', [$package]);
        if ($now === null || $now['owner'] !== 'git' || !$this->samePlace($this->json($now), $source)) {
            throw new InvalidArgumentException('Someone just changed where this package comes from. Look at it again.');
        }
        $this->app->db->update('qm_packages', ['source' => Store::json($source), 'checked_at' => $this->app->now(), 'trouble' => ''], $package);
    }

    /**
     * Changes who owns a package. owner board: it is edited here from now on, and Git no longer counts. owner git: it is
     * a copy of a folder in a repository from now on, and what is here stays until the first copy arrives. The versions
     * stay, and everyone is asked again for the next one, because it comes from someone else.
     */
    public function own(mixed $package_id, mixed $owner, mixed $repo = '', mixed $path = '', mixed $ref = ''): array
    {
        $user = $this->app->access->person();
        $package = $this->app->service->need($package_id, 'manages');
        if (!in_array($owner, ['board', 'git'], true)) {
            throw new InvalidArgumentException('owner is board or git.');
        }
        $source = $owner === 'board' ? [] : self::source(is_string($repo) && str_starts_with($repo, 'github.com/') && ($this->json($package)['kind'] ?? 'github') === 'github' ? 'github' : 'checkout', $repo, $path, $ref);
        if ($owner === $package['owner'] && array_diff_key($source, ['kind' => 1]) == array_diff_key($this->json($package), ['kind' => 1, 'commit' => 1])) {
            throw new InvalidArgumentException('It is like that already.');
        }
        $this->app->db->write(function () use ($package, $owner, $source, $user): void {
            $was = $package['owner'] === 'git' ? self::label($this->json($package)) : 'the board';
            $this->app->db->update('qm_packages', ['owner' => $owner, 'source' => Store::json($source), 'updated_at' => $this->app->now(), 'trouble' => '', 'checked_at' => 0], (int) $package['id']);
            $this->app->packages->log($package, $user, 'owner', (int) $package['head'], 'from '.$was.' to '.($owner === 'git' ? self::label($source) : 'the board'));
        });
        return $this->app->service->package($package['id']);
    }

    private function json(array $package): array
    {
        return json_decode($package['source'], true) ?: [];
    }

    /** @return list<array{string, bool, int, string}> */
    private function files(mixed $files): array
    {
        if (!is_array($files) || !array_is_list($files) || $files === [] || count($files) > Tree::FILES_MAX) {
            throw new InvalidArgumentException('files must be a list of up to 1,000 files.');
        }
        return array_map(static function (mixed $f): array {
            if (!is_array($f) || !is_string($f[0] ?? null) || !is_int($f[2] ?? null) || !is_string($f[3] ?? null) || !preg_match('/\A[0-9a-f]{64}\z/', $f[3])) {
                throw new InvalidArgumentException('Each file is a list of path, executable, size and SHA-256.');
            }
            return [$f[0], (bool) ($f[1] ?? false), $f[2], $f[3]];
        }, $files);
    }

    /** @return array{kind: string, repo: string, path: string, ref: string} */
    public static function source(string $kind, mixed $repo, mixed $path, mixed $ref): array
    {
        if (!is_string($repo) || strlen($repo) > 120 || !preg_match('~\A[a-z0-9][a-z0-9.-]*(?::[0-9]{1,5})?(?:/[A-Za-z0-9_.\~-]+)+\z~', $repo) || str_contains($repo, '..')) {
            throw new InvalidArgumentException('Name the repository by host and path, for example: github.com/ada/skills');
        }
        if (!is_string($path) || ($path !== '' && strlen($path) > 100)) {
            throw new InvalidArgumentException('The folder in the repository is not usable.');
        }
        $path === '' || Tree::check($path);
        if (!is_string($ref) || strlen($ref) > 100 || !preg_match('~\A(?:[A-Za-z0-9_][A-Za-z0-9_./+-]*)?\z~', $ref) || str_contains($ref, '..')) {
            throw new InvalidArgumentException('The branch or tag is not usable.');
        }
        return ['kind' => $kind, 'repo' => $repo, 'path' => $path, 'ref' => $ref];
    }

    public static function commit(mixed $commit): string
    {
        return is_string($commit) && preg_match('/\A(?:[0-9a-f]{40}|[0-9a-f]{64})\z/', $commit) ? $commit : throw new InvalidArgumentException('commit must be the full id of a commit.');
    }
}
