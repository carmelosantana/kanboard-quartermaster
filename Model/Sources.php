<?php

namespace Kanboard\Plugin\Quartermaster\Model;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;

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
                $this->app->db->update('qm_packages', ['source' => Store::json(['commit' => $commit] + $source), 'checked_at' => $this->app->now(), 'trouble' => ''], (int) $package['id']);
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
            $bytes = isset($sent[$hash]) ? base64_decode((string) $sent[$hash], true) : $this->app->store->bytes($hash);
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

    /** Saves a copy from Git as a new version, or as a new package. */
    private function take(?array $package, string $name, int $project, array $contents, array $source, string $origin, string $note, array $agents, int $user): array
    {
        $facts = ['origin' => $origin, 'note' => $note, 'commit' => $source['commit'], 'source' => $source, 'agents' => $agents];
        return $this->app->db->write(function () use ($package, $name, $project, $contents, $source, $user, $facts): array {
            if ($package === null) {
                [$package, $version] = $this->app->packages->create($name, $project ?: null, 'git', $contents, $user, $facts);
            } else {
                $this->app->db->update('qm_packages', ['source' => Store::json($source), 'checked_at' => $this->app->now(), 'trouble' => ''], (int) $package['id']);
                $version = $this->app->packages->add((int) $package['id'], (int) $package['head'], $contents, $user, $facts);
            }
            $this->app->proposals->settle((int) $package['id']);
            $saved = $this->app->service->saved($this->app->packages->find((int) $package['id']), $version, $contents);
            return ['state' => $version === null ? 'same' : 'new', 'package_id' => (int) $package['id'], 'version' => $saved['version']['number'], 'warnings' => $saved['warnings'], 'last_commit' => $source['commit']];
        });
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
