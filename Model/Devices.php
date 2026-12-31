<?php

namespace Kanboard\Plugin\Quartermaster\Model;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;

/**
 * Computers. Each has its own token, of which only the hash is kept. It gets there by a code that works once, for ten
 * minutes, or when its person asks for it over the API. A computer pulls; the board never reaches out to it.
 */
final class Devices
{
    public const STATES = ['current', 'behind', 'waiting', 'edited', 'conflict', 'declined', 'unsupported', 'failed'];
    /** Seconds a computer waits between two questions. */
    public const EVERY = 900;
    private const CODE_TIME = 600;
    private const QUIET_HOURS = 168;
    private const MOST = 50;
    /** Bytes of contents in one answer. */
    private const FILES_MAX = 6 * 1024 * 1024;
    /** Bytes that are kept of one report. */
    private const REPORT_MAX = 1_000_000;

    public function __construct(private readonly Quartermaster $app)
    {
    }

    // For people

    /** Adds this computer for the person who asks and answers its token, once. Beige Code uses this. */
    public function create(mixed $name): array
    {
        $user = $this->app->access->person();
        $token = $this->token();
        $id = $this->add($user, $this->name($name), ['token' => hash('sha256', $token)]);
        return ['device_id' => $id, 'token' => $token, 'every' => self::EVERY];
    }

    /** A code to type on the computer. */
    public function invite(mixed $name = ''): array
    {
        $user = $this->app->access->person();
        $letters = 'ABCDEFGHJKMNPQRSTVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < 12; $i++) {
            $code .= $letters[random_int(0, strlen($letters) - 1)];
        }
        $until = $this->app->now() + self::CODE_TIME;
        $id = $this->add($user, trim((string) $name) === '' ? '' : $this->name($name), ['code' => hash('sha256', $code), 'code_until' => $until]);
        return ['device_id' => $id, 'code' => implode('-', str_split($code, 4)), 'until' => $until];
    }

    private function add(int $user, string $name, array $row): int
    {
        return $this->app->db->write(function () use ($user, $name, $row): int {
            $this->app->db->change("DELETE FROM qm_devices WHERE token = '' AND code_until < ?", [$this->app->now()]);
            if ((int) $this->app->db->value('SELECT COUNT(*) FROM qm_devices WHERE user_id = ?', [$user]) >= self::MOST) {
                throw new InvalidArgumentException('You have '.self::MOST.' computers here. Remove one you no longer use first.');
            }
            return $this->app->db->insert('qm_devices', ['user_id' => $user, 'name' => $name, 'created_at' => $this->app->now(), 'agents' => '[]', 'warnings' => '[]'] + $row);
        });
    }

    private function token(): string
    {
        return 'qmd_'.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private function name(mixed $name): string
    {
        $name = Input::text($name, 'name', 80);
        return $name !== '' ? $name : throw new InvalidArgumentException('The computer needs a name.');
    }

    private function own(mixed $id, bool $admin = false): array
    {
        $user = $this->app->access->person();
        $row = $this->app->db->one('SELECT * FROM qm_devices WHERE id = ?', [Input::id($id)]);
        return $row !== null && ((int) $row['user_id'] === $user || ($admin && $this->app->access->admin($user))) ? $row : throw new AccessDeniedException();
    }

    public function rename(mixed $device_id, mixed $name): array
    {
        $this->app->db->update('qm_devices', ['name' => $this->name($name)], (int) $this->own($device_id)['id']);
        return $this->mine();
    }

    /** Lets a computer send packages from its Git checkouts, or stops that. What it sends still waits for a release. */
    public function mayPush(mixed $device_id, mixed $on): array
    {
        $this->app->db->update('qm_devices', ['may_push' => (int) Input::yes($on, 'on')], (int) $this->own($device_id)['id']);
        return $this->mine();
    }

    /** Signs a computer out. What is installed there stays until its person removes it. */
    public function revoke(mixed $device_id): array
    {
        $row = $this->own($device_id, true);
        $this->app->db->change('DELETE FROM qm_devices WHERE id = ?', [(int) $row['id']]);
        return $this->mine();
    }

    /** The same, asked by the computer itself. */
    public function leave(array $device): array
    {
        $this->app->db->change('DELETE FROM qm_devices WHERE id = ?', [(int) $device['id']]);
        return ['ok' => true];
    }

    /** Your computers, and the state of every package on each. */
    public function mine(): array
    {
        $user = $this->app->access->user();
        $set = $this->app->people->set($user);
        $rows = $this->app->db->all("SELECT * FROM qm_devices WHERE user_id = ? AND token <> '' ORDER BY name, id", [$user]);
        return ['devices' => array_map(fn (array $d): array => $this->view($d, $set), $rows), 'quiet_hours' => $this->quietHours()];
    }

    private function view(array $d, array $set): array
    {
        $unseen = $this->unseen($d);
        $reports = [];
        foreach ($this->app->db->all('SELECT r.*, p.name FROM qm_reports r JOIN qm_packages p ON p.id = r.package_id WHERE r.device_id = ? ORDER BY p.name', [(int) $d['id']]) as $r) {
            $reports[$r['package_id'].':'.$r['project_id']] = $r;
        }
        $packages = [];
        foreach ($set['entries'] as $e) {
            $key = $e['package_id'].':'.$e['project_id'];
            $packages[] = $this->state($e, $reports[$key] ?? null, $unseen);
            unset($reports[$key]);
        }
        // Copies that stayed although the person no longer has the package, because they were edited there.
        foreach ($reports as $r) {
            if (!$this->app->people->had((int) $d['user_id'], (int) $r['package_id'])) {
                continue;
            }
            $packages[] = $this->state(['package_id' => (int) $r['package_id'], 'project_id' => (int) $r['project_id'], 'name' => $r['name'], 'project' => '', 'install' => null, 'offered' => null, 'decision' => ''], $r, $unseen) + ['left' => true];
        }
        // Only what the computer reported counts. One agent that lacks something shows, even when the package is in place elsewhere.
        $counts = array_count_values(array_merge(...array_map(static fn (array $p): array => array_values(array_unique([$p['state'], ...array_column($p['attention'], 'state')])), $packages)));
        ksort($counts);
        return [
            'device_id' => (int) $d['id'], 'name' => $d['name'], 'platform' => $d['platform'], 'client' => $d['client'], 'created_at' => (int) $d['created_at'], 'seen_at' => (int) $d['seen_at'], 'may_push' => (int) $d['may_push'] === 1,
            'unseen' => $unseen, 'in_step' => !$unseen && (int) $d['seen_at'] > 0 && (int) $d['number'] === $set['number'] && array_diff_key($counts, ['current' => 1]) === [], 'counts' => (object) $counts,
            'agents' => json_decode($d['agents'], true), 'warnings' => json_decode($d['warnings'], true), 'packages' => $packages,
        ];
    }

    private function state(array $entry, ?array $report, bool $unseen): array
    {
        $have = $report['tree'] ?? '';
        $want = $entry['install']['tree'] ?? '';
        $newer = $entry['offered'] !== null && $entry['offered']['tree'] !== $want;
        $state = match (true) {
            $unseen => 'unseen',
            $report !== null && in_array($report['state'], ['edited', 'conflict'], true) => $want !== '' && $want !== $have ? 'conflict' : $report['state'],
            $have !== $want => $want === '' && $have !== '' ? 'behind' : ($report !== null && $report['state'] === 'failed' ? 'failed' : 'behind'),
            $report !== null && in_array($report['state'], ['failed', 'unsupported'], true) => $report['state'],
            $newer => $entry['decision'] === 'no' ? 'declined' : 'waiting',
            default => 'current',
        };
        $places = json_decode($report['places'] ?? '[]', true);
        return [
            'package_id' => $entry['package_id'], 'project_id' => $entry['project_id'], 'project' => $entry['project'], 'name' => $entry['name'], 'state' => $state,
            'attention' => array_values(array_filter($places, static fn (array $p): bool => ($p['state'] ?? 'current') !== 'current')),
            'version' => $have === '' ? 0 : (int) $this->app->db->value('SELECT MAX(number) FROM qm_versions WHERE package_id = ? AND tree = ?', [$entry['package_id'], $have]),
            'wanted' => $entry['install']['version'] ?? 0, 'offered' => $entry['offered']['version'] ?? 0, 'note' => $report['note'] ?? '', 'agents' => $entry['agents'] ?? ['only' => [], 'not' => []], 'places' => $places, 'at' => (int) ($report['at'] ?? 0),
        ];
    }

    /** The states, worst first. */
    private const WORST = ['conflict', 'failed', 'edited', 'unseen', 'behind', 'unsupported', 'waiting', 'declined', 'current'];

    public static function worse(string $a, string $b): int
    {
        return array_search($a, self::WORST, true) <=> array_search($b, self::WORST, true);
    }

    /**
     * One computer of mine(), read agent by agent, the worst first. Each row is one package in one place.
     *
     * @return list<array{agent: string, state: string, rows: list<array>}>
     */
    public static function byAgent(array $device): array
    {
        $agents = array_fill_keys(array_column($device['agents'], 'agent'), []);
        foreach ($device['packages'] as $p) {
            $places = array_filter($p['places'], static fn (array $place): bool => ($place['agent'] ?? '') !== '');
            $rows = [];
            foreach ($places as $place) {
                // What is wrong in one place is said there alone. What concerns the version is said of every place.
                $own = $place['state'] ?? 'current';
                $state = match (true) {
                    $p['state'] === 'unseen' => 'unseen',
                    $own === 'edited' && $p['state'] === 'conflict' => 'conflict',
                    in_array($p['state'], ['edited', 'conflict', 'failed', 'unsupported'], true) && $p['attention'] !== [] => $own === 'current' && $p['version'] !== $p['wanted'] ? 'behind' : $own,
                    default => self::worse($own, $p['state']) < 0 ? $own : $p['state'],
                };
                $rows[] = [$place['agent'], $state, $place['note'] ?? '', $place['folder'] ?? ''];
            }
            // Nothing is on this computer yet, so it is said of every agent the package is for.
            foreach ($places === [] ? array_keys($agents) : [] as $agent) {
                if (!in_array($agent, $p['agents']['not'], true) && ($p['agents']['only'] === [] || in_array($agent, $p['agents']['only'], true))) {
                    $rows[] = [$agent, $p['state'], $p['note'], ''];
                }
            }
            foreach ($rows as [$agent, $state, $note, $folder]) {
                $agents[$agent][] = ['state' => $state, 'note' => $note, 'folder' => $folder] + array_intersect_key($p, array_flip(['package_id', 'name', 'project', 'version', 'wanted', 'offered']));
            }
        }
        $out = [];
        foreach ($agents as $agent => $rows) {
            usort($rows, static fn (array $a, array $b): int => self::worse($a['state'], $b['state']));
            $out[] = ['agent' => (string) $agent, 'state' => $rows[0]['state'] ?? 'current', 'rows' => $rows];
        }
        usort($out, static fn (array $a, array $b): int => self::worse($a['state'], $b['state']));
        return $out;
    }

    public function quietHours(): int
    {
        return (int) ($this->app->state('quiet') ?: self::QUIET_HOURS);
    }

    /** After how many hours without a word a computer counts as unseen. For site administrators. */
    public function setQuietHours(mixed $hours): array
    {
        if (!$this->app->access->admin($this->app->access->person())) {
            throw new AccessDeniedException();
        }
        $this->app->remember('quiet', (string) Input::number($hours, 'hours', 1, 8760));
        return ['quiet_hours' => $this->quietHours()];
    }

    private function unseen(array $device): bool
    {
        return max((int) $device['seen_at'], (int) $device['created_at']) < $this->app->now() - $this->quietHours() * 3600;
    }

    /** Who has a package, on which computers, and in what state. For those who manage it. */
    public function overview(mixed $package_id): array
    {
        $package = $this->app->service->need($package_id, 'manages');
        $id = (int) $package['id'];
        $people = [];
        foreach ($this->app->container['userModel']->getActiveUsersList() as $user => $name) {
            if ($this->app->access->isAgent((int) $user)) {
                continue;
            }
            $set = $this->app->people->set((int) $user);
            $entries = array_values(array_filter($set['entries'], static fn (array $e): bool => $e['package_id'] === $id));
            if ($entries === []) {
                continue;
            }
            $devices = [];
            foreach ($this->app->db->all("SELECT * FROM qm_devices WHERE user_id = ? AND token <> '' ORDER BY name, id", [(int) $user]) as $d) {
                $report = $this->app->db->one('SELECT * FROM qm_reports WHERE device_id = ? AND package_id = ? AND project_id = ?', [(int) $d['id'], $id, $entries[0]['project_id']]);
                $state = $this->state($entries[0], $report, $this->unseen($d));
                $devices[] = ['name' => $d['name'], 'state' => $state['state'], 'version' => $state['version'], 'seen_at' => (int) $d['seen_at']];
            }
            $decision = $entries[0]['decision'];
            $people[] = ['user_id' => (int) $user, 'username' => $this->app->service->username((int) $user), 'name' => $name, 'decision' => $decision === '' ? 'waiting' : ($decision === 'yes' ? 'accepted' : 'declined'), 'has' => $entries[0]['install']['version'] ?? 0, 'offered' => $entries[0]['offered']['version'] ?? 0,
                'reason' => $decision === 'no' ? $this->app->people->reason((int) $user, $id, $entries[0]['offered']['tree']) : '', 'devices' => $devices];
        }
        return ['people' => $people];
    }

    // For computers

    /** $named says that someone typed the name on the computer. Otherwise the one typed with the code counts, when there is one. */
    public function redeem(mixed $code, mixed $name, mixed $client, mixed $platform, mixed $named = true): array
    {
        $code = is_string($code) ? strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code)) : '';
        $name = $this->name($name);
        $named = Input::yes($named, 'named');
        $token = $this->token();
        $row = $this->app->db->write(function () use ($code, $name, $named, $client, $platform, $token): array {
            $row = strlen($code) === 12 ? $this->app->db->hold('qm_devices', "code = ? AND token = '' AND code_until >= ?", [hash('sha256', $code), $this->app->now()]) : null;
            if ($row === null || !$this->app->access->active((int) $row['user_id'])) {
                throw new AccessDeniedException();
            }
            $row['name'] = $named || $row['name'] === '' ? $name : $row['name'];
            $this->app->db->update('qm_devices', ['token' => hash('sha256', $token), 'code' => '', 'code_until' => 0, 'name' => $row['name'], 'seen_at' => $this->app->now(), 'client' => Input::text($client, 'client', 40), 'platform' => Input::text($platform, 'platform', 40)], (int) $row['id']);
            return $row;
        });
        return ['token' => $token, 'device_id' => (int) $row['id'], 'user' => $this->app->service->username((int) $row['user_id']), 'name' => $row['name'], 'every' => self::EVERY];
    }

    public function byToken(string $token): ?array
    {
        return str_starts_with($token, 'qmd_') ? $this->app->db->one("SELECT * FROM qm_devices WHERE token = ? AND token <> ''", [hash('sha256', $token)]) : null;
    }

    public function seen(array $device): void
    {
        if ((int) $device['seen_at'] < $this->app->now() - 240) {
            $this->app->db->change('UPDATE qm_devices SET seen_at = ? WHERE id = ?', [$this->app->now(), (int) $device['id']]);
        }
    }

    /** The question asked most: is there anything new since number n? */
    public function check(array $device, mixed $n, mixed $h): array
    {
        $set = $this->app->people->set((int) $device['user_id']);
        return ['n' => $set['number'], 'same' => (string) $set['number'] === (string) $n && is_string($h) && hash_equals(substr($set['hash'], 0, 16), $h), 'every' => self::EVERY];
    }

    /** Everything this computer should have, whole, with the files of each version. */
    public function set(array $device): array
    {
        $set = $this->app->people->take((int) $device['user_id']);
        $trees = [];
        foreach ($set['entries'] as $e) {
            if ($e['install'] !== null) {
                $trees[$e['install']['tree']] ??= $this->app->store->files($e['install']['tree']);
            }
        }
        return $set + ['trees' => (object) $trees, 'user' => $this->app->service->username((int) $device['user_id']), 'device' => $device['name'], 'every' => self::EVERY, 'waiting_url' => $this->app->link('waiting'), 'client' => ClientFile::version()];
    }

    /** Contents by hash, only of files in its own set. It may answer fewer than asked; the computer asks for the rest again. */
    public function files(array $device, mixed $hashes): array
    {
        if (!is_array($hashes) || $hashes === [] || count($hashes) > 500 || array_filter($hashes, static fn (mixed $h): bool => !is_string($h) || strlen($h) !== 64) !== []) {
            throw new InvalidArgumentException('hashes must be a list of up to 500 SHA-256 hashes.');
        }
        $mine = [];
        foreach ($this->app->people->set((int) $device['user_id'])['entries'] as $e) {
            if ($e['install'] !== null) {
                $mine += array_column($this->app->store->files($e['install']['tree']), 2, 3);
            }
        }
        $files = [];
        $size = 0;
        foreach (array_unique($hashes) as $hash) {
            $size += $mine[$hash] ?? throw new AccessDeniedException();
            if ($files !== [] && $size > self::FILES_MAX) {
                break;
            }
            $files[$hash] = base64_encode((string) $this->app->store->bytes($hash));
        }
        return ['files' => $files];
    }

    /** What the computer has, by package. The whole report replaces the one before. */
    public function report(array $device, array $report): array
    {
        $list = $report['packages'] ?? null;
        if (!is_array($list) || !array_is_list($list) || count($list) > 500) {
            throw new InvalidArgumentException('packages must be a list.');
        }
        // A computer can only have what its person has, or had before they lost it. Anything else it names is left out,
        // so that a report is no way to ask which packages there are.
        $user = (int) $device['user_id'];
        $mine = array_fill_keys(array_map(static fn (array $e): string => $e['package_id'].':'.$e['project_id'], $this->app->people->set($user)['entries']), true);
        $rows = [];
        foreach ($list as $p) {
            $tree = is_array($p) ? $p['tree'] ?? '' : null;
            if (!is_array($p) || !in_array($p['state'] ?? null, self::STATES, true) || !is_string($tree) || !preg_match('/\A(?:[0-9a-f]{64})?\z/', $tree)) {
                throw new InvalidArgumentException('Each package needs a package_id, a state and the tree it has.');
            }
            $id = Input::number($p['package_id'] ?? null, 'package_id', 1);
            $project = Input::number($p['project_id'] ?? 0, 'project_id');
            if (isset($mine[$id.':'.$project]) || $this->app->people->had($user, $id)) {
                $rows[] = ['package_id' => $id, 'project_id' => $project, 'state' => $p['state'], 'tree' => $tree, 'note' => Packages::cut(Input::text($p['note'] ?? '', 'note', 2000), 500), 'places' => $this->places($p['places'] ?? [])];
            }
        }
        $facts = [
            'number' => Input::number($report['number'] ?? 0, 'number'), 'client' => Input::text($report['client'] ?? '', 'client', 40), 'platform' => Input::text($report['platform'] ?? '', 'platform', 40),
            'agents' => Store::json($this->rows($report['agents'] ?? [], ['agent', 'home', 'version', 'note'])),
            'warnings' => Store::json(array_slice(array_map(static fn (mixed $w): string => Input::text($w, 'warning', 500), array_values((array) ($report['warnings'] ?? []))), 0, 20)), 'seen_at' => $this->app->now(),
        ];
        if (strlen(Store::json([$rows, $facts])) > self::REPORT_MAX) {
            throw new InvalidArgumentException('This report is longer than 1 MB.');
        }
        $this->app->db->write(function () use ($device, $rows, $facts): void {
            $id = (int) $device['id'];
            $this->app->db->update('qm_devices', $facts, $id);
            $this->app->db->change('DELETE FROM qm_reports WHERE device_id = ?', [$id]);
            foreach (array_column($rows, null) as $row) {
                $this->app->db->insertOnce('qm_reports', ['device_id' => $id, 'at' => $this->app->now()] + $row, 'device_id');
            }
        });
        return ['ok' => true];
    }

    private function places(mixed $places): string
    {
        return Store::json($this->rows($places, ['agent', 'folder', 'state', 'hash', 'converter', 'note', 'next']));
    }

    /** Short text fields only. Nothing a computer sends is trusted further than that. */
    private function rows(mixed $rows, array $fields): array
    {
        $out = [];
        foreach (array_slice(is_array($rows) ? array_values($rows) : [], 0, 200) as $row) {
            $clean = [];
            foreach ($fields as $field) {
                if (is_string($row[$field] ?? null) && $row[$field] !== '') {
                    $clean[$field] = Packages::cut(mb_scrub($row[$field], 'UTF-8'), 300);
                }
            }
            $out[] = $clean;
        }
        return $out;
    }
}
