<?php

namespace Kanboard\Plugin\Quartermaster\Controller;

use InvalidArgumentException;
use Kanboard\Controller\BaseController;
use Kanboard\Plugin\Quartermaster\Model\Input;
use Kanboard\Plugin\Quartermaster\Model\Stale;
use Kanboard\Plugin\Quartermaster\Model\Tree;

/** Everything on the pages that changes something: POST and a token, always. */
final class QuartermasterSaveController extends BaseController
{
    use PageTrait;

    private function package(): string
    {
        return $this->field('package_id');
    }

    /** Back to where the form was. */
    private function back(string $action, array $params = [], string $anchor = ''): void
    {
        match ($this->field('back')) {
            'project' => $this->to('project', ['project_id' => (int) $this->field('target')]),
            'waiting' => $this->to('waiting'),
            default => $this->to($action, $params, $anchor),
        };
    }

    // Adding

    /** A new package from files, a folder or a zip, or one skill that was typed. */
    public function add(): void
    {
        $this->requirePost();
        $values = ['name' => $this->field('name'), 'about' => $this->field('about'), 'text' => $this->raw('text'), 'project_id' => $this->field('project_id'), 'note' => $this->field('note')];
        try {
            $files = $this->field('how') === 'text' ? [['path' => 'SKILL.md', 'content' => self::skill($values)]] : $this->uploaded();
            $made = $this->guarded(fn (): array => $this->qm()->service->create($values['name'], $files, $values['project_id'] ?: 0, $values['note']));
        } catch (InvalidArgumentException $e) {
            $this->flash->failure($e->getMessage());
            $this->addPage(['values' => $values]);
            return;
        }
        $this->flash->success(t('Saved. Release it when people should get it.'));
        $this->to('package', ['package_id' => $made['package']['id']]);
    }

    private static function skill(array $v): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
        $about = $v['about'] !== '' && mb_check_encoding($v['about'], 'UTF-8') ? preg_replace('/\s+/u', ' ', $v['about']) : throw new InvalidArgumentException('Say when an agent should use this skill.');
        return "---\nname: ".preg_replace('/[^a-z0-9-]/', '', $v['name'])."\ndescription: ".json_encode($about, $flags)."\n---\n\n".rtrim(Input::lines($v['text']))."\n";
    }

    /** Looks at a repository on GitHub. Nothing is saved. */
    public function look(): void
    {
        $this->requirePost();
        $address = $this->field('address');
        $ref = $this->field('ref');
        $found = $this->change(fn (): array => $this->qm()->sources->look($address, $ref));
        $this->addPage(['address' => $address, 'ref' => $ref, 'found' => $found]);
    }

    public function import(): void
    {
        $this->requirePost();
        $done = $this->change(fn (): array => $this->qm()->sources->import($this->field('address'), $this->field('commit'), $this->strings('paths'), $this->field('ref'), $this->field('project_id') ?: 0));
        if ($done === null) {
            $this->to('add');
            return;
        }
        $bad = array_filter($done['packages'], static fn (array $p): bool => $p['state'] === 'refused');
        $good = count($done['packages']) - count($bad);
        $good > 0 && $this->flash->success($good === 1 ? t('1 package is here. Nothing is released yet.') : t('%d packages are here. Nothing is released yet.', $good));
        $bad !== [] && $this->flash->failure(implode(' ', array_map(static fn (array $p): string => $p['name'].': '.$p['problem'], $bad)));
        $this->to('index');
    }

    // Files

    /** One file from the editor: a new version when the board owns the package, else a suggestion. */
    public function save(): void
    {
        $this->requirePost();
        $qm = $this->qm();
        $path = $this->field('path');
        $was = $this->field('was');
        $base = $this->field('base');
        $text = $this->raw('text');
        $draft = ['path' => $path, 'text' => $text, 'executable' => $this->field('executable') === '1', 'note' => $this->field('note')];
        try {
            $this->guarded(function () use ($qm, $path, $was, $base, $text, $draft): void {
                $old = $was === '' ? '' : (string) $qm->service->file($this->package(), $was, $base)['text'];
                $file = [['path' => $path, 'content' => Input::lines($text, $old), 'executable' => $draft['executable']]];
                $this->put($file, $was !== '' && $was !== $path ? [$was] : [], $base, $draft['note'], $path);
            });
        } catch (Stale $e) {
            $draft['problem'] = $e->getMessage();
            $this->guarded(function () use ($qm, $e, $was, $draft): void {
                $all = $qm->service->difference($this->package(), $e->base, $e->newest);
                $draft['since'] = ['from' => $e->base, 'to' => $e->newest, 'files' => array_values(array_filter($all['files'], static fn (array $f): bool => $f['path'] === $was || $f['path'] === $draft['path'])), 'others' => count($all['files'])];
                $this->filePage($this->package(), $e->newest, $was, $draft);
            });
        } catch (InvalidArgumentException $e) {
            $this->guarded(fn () => $this->filePage($this->package(), $base, $was, ['problem' => $e->getMessage()] + $draft));
        }
    }

    /** @return array{list<array>, list<string>} what the editor changed: files, and paths that are gone */
    private function changes(): array
    {
        // A file has up to four entries here, and a path to leave out is one.
        $changes = Input::json($this->raw('changes'), 8 * Tree::FILES_MAX, 'A package can have up to 1,000 files.') ?? throw new InvalidArgumentException('The changes did not arrive whole. Try again.');
        return [$this->qm()->service->filled($this->package(), $this->field('base'), $changes['files'] ?? []), Input::paths($changes['leave_out'] ?? [])];
    }

    /** For the editor: JSON, also when something is wrong, so that the page with the typed text stays where it is. */
    private function answer(callable $work): void
    {
        $this->requirePost();
        try {
            $this->response->json($this->guarded($work));
        } catch (Stale $e) {
            $by = $this->guarded(fn (): array => $this->qm()->service->version($this->package(), $e->newest));
            $this->response->json(['problem' => $e->getMessage(), 'stale' => ['base' => $e->base, 'newest' => $e->newest, 'by' => $by['author']]], 409);
        } catch (InvalidArgumentException $e) {
            $this->response->json(['problem' => $e->getMessage()], 400);
        }
    }

    /** Every change of the editor in one new version, or one suggestion. */
    public function saveAll(): void
    {
        $this->answer(function (): array {
            [$files, $leaveOut] = $this->changes();
            [$action, $params] = $this->keep($files, $leaveOut, $this->field('base'), $this->field('note'));
            return ['to' => $this->helper->url->to('QuartermasterController', $action, ['plugin' => 'Quartermaster'] + $params)];
        });
    }

    /** What the changes of the editor would do. Nothing is saved. */
    public function preview(): void
    {
        $this->answer(function (): array {
            [$files, $leaveOut] = $this->changes();
            $look = $this->qm()->service->lookOver($this->package(), $this->field('base'), $files, $leaveOut);
            return ['files' => count($look['files']), 'html' => $this->template->render('Quartermaster:parts/news', ['files' => $look['files'], 'risks' => $look['new_risks']])];
        });
    }

    /** Takes one file out. */
    public function leaveOut(): void
    {
        $this->requirePost();
        $path = $this->field('path');
        $done = $this->change(function () use ($path): bool {
            $this->put([], [$path], $this->field('base'), $this->field('note') ?: 'Without '.$path, $path);
            return true;
        });
        $done === null && $this->to('file', ['package_id' => $this->package(), 'path' => $path]);
    }

    /** Files, a folder or a zip on top of a package, or in place of everything in it. */
    public function upload(): void
    {
        $this->requirePost();
        $done = $this->change(function (): bool {
            $files = $this->uploaded();
            if ($this->field('whole') === '1') {
                $package = $this->qm()->service->package($this->package());
                $version = $this->qm()->service->replace($package['id'], $this->field('base'), $files, $this->field('note'));
                $this->said($version);
                $this->to('package', ['package_id' => $package['id']]);
                return true;
            }
            $folder = trim($this->field('folder'), '/');
            // A folder with a SKILL.md is a skill, so it goes where skills are.
            $skills = array_map(static fn (string $p): string => dirname($p).'/', array_filter(array_column($files, 'path'), static fn (string $p): bool => preg_match('~\A[^/]+/SKILL\.md\z~', $p) === 1));
            foreach ($files as &$file) {
                $isSkill = $folder === '' && array_filter($skills, static fn (string $s): bool => str_starts_with($file['path'], $s)) !== [];
                $file['path'] = ($isSkill ? 'skills/' : ($folder === '' ? '' : $folder.'/')).$file['path'];
            }
            unset($file);
            $this->put($files, [], $this->field('base'), $this->field('note'), '');
            return true;
        });
        $done === null && $this->to('package', ['package_id' => $this->package()]);
    }

    /** Saves where this person may, else suggests, and goes on to the result. */
    private function put(array $files, array $leaveOut, string $base, string $note, string $path): void
    {
        [$action, $params] = $this->keep($files, $leaveOut, $base, $note);
        $this->to($action, $params + ($action === 'package' && $path !== '' && $leaveOut !== [$path] ? ['path' => $path] : []));
    }

    /** @return array{string, array} the page with the result */
    private function keep(array $files, array $leaveOut, string $base, string $note): array
    {
        $qm = $this->qm();
        $package = $qm->service->package($this->package());
        if ($package['owner'] === 'board' && $package['may_edit']) {
            $this->said($qm->service->save($package['id'], $base, $files, $leaveOut, $note));
            return ['package', ['package_id' => $package['id']]];
        }
        $paths = array_values(array_unique([...array_column($files, 'path'), ...$leaveOut]));
        $title = $note !== '' ? mb_strimwidth($note, 0, 120, '…') : (count($paths) === 1 && is_string($paths[0]) ? mb_strimwidth('Change to '.$paths[0], 0, 180, '…') : 'Changes to '.count($paths).' files');
        $made = $qm->proposals->propose($package['id'], $base, $title, $files, $leaveOut);
        $this->flash->success(t('Your proposal is sent. The package itself did not change.'));
        return ['proposal', ['proposal_id' => $made['id']]];
    }

    private function said(array $saved): void
    {
        $saved['unchanged'] ? $this->flash->success(t('Nothing was different, so there is no new version.')) : $this->flash->success(t('Saved as version %d.', $saved['version']['number']).($saved['version']['state'] === 'released' ? '' : ' '.t('It is not released yet.')));
        $saved['warnings'] !== [] && $this->flash->failure(implode(' ', array_slice(array_map(static fn (mixed $w): string => is_array($w) ? implode(': ', array_filter([$w['path'] ?? '', $w['text'] ?? ''])) : (string) $w, $saved['warnings']), 0, 4)));
    }

    // Versions

    public function release(): void
    {
        $this->requirePost();
        $number = $this->field('version');
        $this->change(fn (): array => $this->qm()->service->release($this->package(), $number), t('Version %s is released. Everyone who has this package is asked.', $number));
        $this->back('package', ['package_id' => $this->package()]);
    }

    public function recall(): void
    {
        $this->requirePost();
        $this->change(fn (): array => $this->qm()->service->recall($this->package(), $this->field('version'), $this->field('reason')), t('The version is taken back. Computers go back to the one before on their next sync.'));
        $this->back('package', ['package_id' => $this->package()], 'versions');
    }

    public function restore(): void
    {
        $this->requirePost();
        $done = $this->change(function (): array {
            $qm = $this->qm();
            $package = $qm->service->package($this->package());
            if ($package['owner'] === 'board' && $package['may_edit']) {
                $this->said($qm->service->restore($package['id'], $this->field('version')));
                return ['package', ['package_id' => $package['id']], 'versions'];
            }
            $made = $qm->proposals->again($package['id'], $this->field('version'));
            $this->flash->success(t('Your proposal is sent. The package itself did not change.'));
            return ['proposal', ['proposal_id' => $made['id']]];
        });
        $done === null ? $this->to('package', ['package_id' => $this->package()], 'versions') : $this->to(...$done);
    }

    // Who gets it

    public function give(): void
    {
        $this->requirePost();
        [$scope, $target] = str_contains($this->field('scope'), ':') ? explode(':', $this->field('scope'), 2) : [$this->field('scope'), $this->field('target')];
        $this->change(fn (): array => $this->qm()->people->assign($this->package(), $scope, $target ?: 0, $this->field('version') ?: 0, $this->field('required') === '1'), t('Done. Each person is asked before anything is installed.'));
        $this->back('package', ['package_id' => $this->package()], 'who');
    }

    public function takeBack(): void
    {
        $this->requirePost();
        $this->change(fn (): array => $this->qm()->people->unassign($this->field('assignment_id')), t('Done. Computers remove it on their next sync.'));
        $this->back('package', ['package_id' => $this->package()], 'who');
    }

    // My yes

    public function decide(): void
    {
        $this->requirePost();
        $yes = $this->field('answer') === 'yes';
        $auto = $this->field('auto_shown') === '1' ? $this->field('auto') === '1' : null;
        $done = $this->change(fn (): array => $this->qm()->people->decideHere($this->package(), $this->field('version'), $this->field('tree'), $yes, $auto, $this->field('reason')), $yes ? t('Your computers get it on their next sync.') : t('Noted. This version is not installed.'));
        $done === null ? $this->to('decide', ['package_id' => $this->package(), 'version' => (int) $this->field('version')]) : $this->to('waiting');
    }

    /** Plain text only, several at once. Whether a package updates by itself stays as it is. */
    public function accept(): void
    {
        $this->requirePost();
        $chosen = array_map(static fn (string|int $which, string $tree): array => [...explode('-', $which.'-', 3), $tree], array_keys($this->strings('yes')), $this->strings('yes'));
        $this->change(fn (): int => $this->qm()->people->takePlain(array_map(static fn (array $c): array => [$c[0], $c[1], $c[3] ?? ''], $chosen)), count($chosen) === 1 ? t('Your computers get it on their next sync.') : t('Your computers get these %d on their next sync.', count($chosen)));
        $this->to('waiting');
    }

    public function byItself(): void
    {
        $this->requirePost();
        $on = $this->field('on') === '1';
        $this->change(fn (): array => $this->qm()->people->byItselfHere($this->package(), $on), $on ? t('It updates by itself now. Anything new that can run still asks.') : t('You are asked for every version now.'));
        $this->back('package', ['package_id' => $this->package()], 'mine');
    }

    // Suggestions

    public function takeSuggestion(): void
    {
        $this->requirePost();
        $done = $this->change(fn (): array => $this->qm()->proposals->accept($this->field('proposal_id')), t('Accepted as a new draft. It is not released yet.'));
        $done === null ? $this->to('proposal', ['proposal_id' => (int) $this->field('proposal_id')]) : $this->to('package', ['package_id' => $done['proposal']['package_id']]);
    }

    public function declineSuggestion(): void
    {
        $this->requirePost();
        $this->change(fn (): array => $this->qm()->proposals->decline($this->field('proposal_id'), $this->field('reason')), t('The proposal is closed.'));
        $this->to('proposal', ['proposal_id' => (int) $this->field('proposal_id')]);
    }

    // Settings of a package

    public function agents(): void
    {
        $this->requirePost();
        $which = $this->field('which');
        $names = array_values($this->strings('agents'));
        $this->change(fn (): array => $this->qm()->service->chooseAgents($this->package(), $which === 'only' ? $names : [], $which === 'not' ? $names : []), t('Saved.'));
        $this->to('package', ['package_id' => $this->package()], 'settings');
    }

    public function owner(): void
    {
        $this->requirePost();
        $this->change(fn (): array => $this->qm()->sources->own($this->package(), $this->field('owner'), $this->field('repo'), trim($this->field('path'), '/'), $this->field('ref')), t('The owner changed. Everyone is asked again for the next version.'));
        $this->to('package', ['package_id' => $this->package()], 'settings');
    }

    /** Looks for a new commit, and takes it as a version that waits for a release. */
    public function check(): void
    {
        $this->requirePost();
        $done = $this->change(fn (): array => $this->qm()->sources->checkPackage($this->package(), true));
        $done === null || $this->flash->success(($done['state'] ?? '') === 'same' || !empty($done['unchanged']) ? t('Nothing new there.') : t('A new version is here. It is not released yet.'));
        $this->to('package', ['package_id' => $this->package()]);
    }

    public function delete(): void
    {
        $this->requirePost();
        $done = $this->change(fn (): array => $this->qm()->service->delete($this->package(), $this->field('name')), t('Deleted. Computers remove it on their next sync.'));
        $done === null ? $this->to('package', ['package_id' => $this->package()], 'settings') : $this->to('index');
    }

    public function agentReview(): void
    {
        $this->requirePost();
        $project = (int) $this->field('project_id');
        $this->change(fn (): array => $this->qm()->service->agentReview($project, $this->field('on') === '1'), t('Saved.'));
        $project > 0 ? $this->to('project', ['project_id' => $project]) : $this->to('index');
    }

    // Computers

    public function invite(): void
    {
        $this->requirePost();
        $invite = $this->change(fn (): array => $this->qm()->devices->invite($this->field('name')));
        $this->minePage($invite);
    }

    public function rename(): void
    {
        $this->requirePost();
        $this->change(fn (): array => $this->qm()->devices->rename($this->field('device_id'), $this->field('name')), t('Saved.'));
        $this->to('waiting', [], 'computers');
    }

    public function letPush(): void
    {
        $this->requirePost();
        $on = $this->field('on') === '1';
        $this->change(fn (): array => $this->qm()->devices->mayPush($this->field('device_id'), $on), $on ? t('That computer may send packages from Git now. Each one waits for a release.') : t('That computer sends nothing any more.'));
        $this->to('waiting', [], 'computers');
    }

    public function revoke(): void
    {
        $this->requirePost();
        $this->change(fn (): array => $this->qm()->devices->revoke($this->field('device_id')), t('That computer is signed out. What is installed there stays.'));
        $this->to('waiting', [], 'computers');
    }

    public function quiet(): void
    {
        $this->requirePost();
        $this->change(fn (): array => $this->qm()->devices->setQuietHours($this->field('hours')), t('Saved.'));
        $this->to('waiting', [], 'computers');
    }
}
