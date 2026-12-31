<?php

namespace Kanboard\Plugin\Quartermaster\Controller;

use InvalidArgumentException;
use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\PageNotFoundException;

/** The pages. They only read. */
final class QuartermasterController extends BaseController
{
    use PageTrait;

    /** Reads for a page. Something that is not there is Kanboard's own "not found". */
    private function show(callable $work): void
    {
        try {
            $this->guarded($work);
        } catch (InvalidArgumentException) {
            throw new PageNotFoundException();
        }
    }

    public function index(): void
    {
        $this->show(function (): void {
            $search = trim($this->query('search'));
            $owner = $this->query('owner');
            $all = $this->qm()->service->packages(null, $search)['packages'];
            $found = in_array($owner, ['board', 'git'], true) ? array_values(array_filter($all, static fn (array $p): bool => $p['owner'] === $owner)) : $all;
            $this->page('index', t('Skills'), ['packages' => $found, 'search' => $search, 'owner' => $owner, 'places' => $this->places(), 'most' => $this->most()]);
        });
    }

    public function add(): void
    {
        $this->show(fn () => $this->addPage());
    }

    public function package(): void
    {
        $this->show(function (): void {
            $qm = $this->qm();
            $package = $qm->service->package($this->query('package_id'));
            $id = $package['id'];
            $user = $qm->access->user();
            $manages = $package['may_manage'];
            $version = $qm->service->version($id);
            $paths = array_column($version['files'], 'path');
            // The file that was asked for, else the first text an agent reads.
            $path = in_array($this->query('path'), $paths, true) ? $this->query('path') : 'skills/'.($version['skills'][0]['name'] ?? '').'/SKILL.md';
            $path = in_array($path, $paths, true) ? $path : ($paths[0] ?? '');
            $this->page('package', $package['name'], [
                'package' => $package, 'version' => $version, 'versions' => $qm->service->versions($id)['versions'], 'file' => $path === '' ? null : $qm->service->file($id, $path), 'most' => $this->most(),
                'assignments' => $qm->people->assignments($id)['assignments'], 'proposals' => $qm->proposals->proposals($id)['proposals'],
                'people' => $manages ? $qm->devices->overview($id)['people'] : null, 'targets' => $this->targets($package),
                'mine' => array_values(array_filter($qm->people->set($user)['entries'], static fn (array $e): bool => $e['package_id'] === $id)), 'auto' => $qm->people->updatesByItself($user, $id),
                'site' => $qm->access->siteManager($user),
            ]);
        });
    }

    /** Projects and people this package can be given to. @return array{projects: array<int, string>, people: array<int, string>} */
    private function targets(array $package): array
    {
        $qm = $this->qm();
        $user = $qm->access->user();
        $projects = $people = [];
        foreach ($qm->access->projects($user) as $id => $name) {
            if (($package['project_id'] === 0 || $package['project_id'] === (int) $id) && $qm->access->manages($user, (int) $id)) {
                $projects[(int) $id] = $name;
            }
        }
        if ($package['may_manage']) {
            $row = $qm->packages->find($package['id']);
            foreach ($this->userModel->getActiveUsersList() as $id => $name) {
                if (!$qm->access->isAgent((int) $id) && $qm->access->sees((int) $id, $row)) {
                    $people[(int) $id] = $name;
                }
            }
        }
        return ['projects' => $projects, 'people' => $people];
    }

    public function file(): void
    {
        $this->show(fn () => $this->filePage($this->query('package_id'), $this->query('version') ?: 0, $this->query('path')));
    }

    /** For the editor, as JSON: the files of a version, or one of them with its text. */
    public function read(): void
    {
        $this->show(function (): void {
            $service = $this->qm()->service;
            $id = $this->query('package_id');
            $number = $this->query('version') ?: 0;
            $this->response->json($this->query('path') !== ''
                ? array_diff_key($service->file($id, $this->query('path'), $number), ['content_base64' => 1])
                : array_intersect_key($service->version($id, $number), array_flip(['number', 'author', 'by_agent', 'files'])));
        });
    }

    /** The bytes of one file. Always a download, so a browser never runs or shows it. */
    public function download(): void
    {
        $this->show(function (): void {
            $file = $this->qm()->service->file($this->query('package_id'), $this->query('path'), $this->query('version') ?: 0);
            $this->response->withFileDownload(basename($file['path']))->withContentType('application/octet-stream')->withHeader('X-Content-Type-Options', 'nosniff')->withBody($file['text'] ?? (string) base64_decode((string) $file['content_base64']))->send();
        });
    }

    public function compare(): void
    {
        $this->show(function (): void {
            $qm = $this->qm();
            $package = $qm->service->package($this->query('package_id'));
            $version = $qm->service->version($package['id'], $this->query('to') ?: 0);
            $difference = $qm->service->difference($package['id'], $this->query('from') !== '' ? $this->query('from') : $version['base'], $version['number']);
            // Where a release was asked for is where it goes back to.
            $back = in_array($this->query('back'), ['project', 'waiting'], true) ? ['back' => $this->query('back'), 'target' => (int) $this->query('target')] : [];
            $this->page('compare', $package['name'], ['package' => $package, 'version' => $version, 'difference' => $difference, 'back' => $back, 'versions' => $qm->service->versions($package['id'])['versions']]);
        });
    }

    public function history(): void
    {
        $this->show(function (): void {
            $package = $this->qm()->service->package($this->query('package_id'));
            $this->page('history', $package['name'], ['package' => $package] + $this->qm()->service->history($package['id'], $this->query('before') ?: 0));
        });
    }

    /** What this person is asked to say yes to, what they may release, suggestions they may decide on, and their computers. */
    public function waiting(): void
    {
        $this->show(fn () => $this->minePage());
    }

    public function decide(): void
    {
        $this->show(function (): void {
            $qm = $this->qm();
            $user = $qm->access->user();
            $package = $qm->service->package($this->query('package_id'));
            $number = (int) $this->query('version');
            $ask = $qm->people->askAbout($user, $package['id'], $number);
            $this->page('decide', $package['name'], ['package' => $package, 'number' => $number, 'ask' => $ask, 'agent' => $qm->access->isAgent($user),
                'difference' => $ask === null ? null : $qm->service->difference($package['id'], $ask['compared_to'], $ask['version'])]);
        });
    }

    public function proposal(): void
    {
        $this->show(function (): void {
            $proposal = $this->qm()->proposals->proposal($this->query('proposal_id'));
            $this->page('proposal', $proposal['title'], ['proposal' => $proposal, 'package' => $this->qm()->service->package($proposal['package_id'])]);
        });
    }

    /** The address computers and older notes name. The list is on My skills. */
    public function computers(): void
    {
        $this->show(fn () => $this->to('waiting', [], 'computers'));
    }

    /** What a project gives its people. */
    public function project(): void
    {
        $this->show(function (): void {
            $project = $this->getProject();
            $qm = $this->qm();
            $user = $qm->access->user();
            $given = $qm->people->projectPackages((int) $project['id']);
            $ids = array_column($given['packages'], 'id');
            $only = static fn (array $rows): array => array_values(array_filter($rows, static fn (array $r): bool => in_array($r['package_id'], $ids, true)));
            // What this project can be given: its own packages and those of the whole Kanboard.
            $could = $given['may_manage'] ? array_values(array_filter($qm->service->packages()['packages'], static fn (array $p): bool => in_array($p['project_id'], [0, (int) $project['id']], true))) : [];
            $people = [];
            foreach ($given['may_manage'] ? $this->projectUserRoleModel->getAllUsers($project['id']) : [] as $id => $name) {
                $qm->access->isAgent((int) $id) || $people[(int) $id] = $name;
            }
            $this->response->html($this->helper->layout->project('Quartermaster:project', $this->common('project', t('Project skills')) + $given + [
                'project' => $project, 'could' => $could, 'people' => $people, 'releases' => $only($qm->service->toRelease()['versions']), 'proposals' => $qm->proposals->among($ids)['proposals'],
                'may_add' => $qm->access->mayAdd($user, (int) $project['id']), 'agent' => $qm->access->isAgent($user), 'site' => $qm->access->siteManager($user),
            ]));
        });
    }
}
