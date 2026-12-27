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
            $found = $this->qm()->service->packages(null, $search);
            $this->page('index', t('Skills'), ['packages' => $found['packages'], 'search' => $search, 'places' => $this->places()], 'index');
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
            $this->page('package', $package['name'], [
                'package' => $package, 'version' => $qm->service->version($id), 'versions' => $qm->service->versions($id)['versions'],
                'assignments' => $qm->people->assignments($id)['assignments'], 'proposals' => $qm->proposals->proposals($id)['proposals'],
                'people' => $manages ? $qm->devices->overview($id)['people'] : null, 'targets' => $this->targets($package),
                'mine' => array_values(array_filter($qm->people->set($user)['entries'], static fn (array $e): bool => $e['package_id'] === $id)), 'auto' => $qm->people->updatesByItself($user, $id),
                'site' => $qm->access->siteManager($user),
            ], 'index');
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
            $this->page('compare', $package['name'], ['package' => $package, 'version' => $version, 'difference' => $difference, 'versions' => $qm->service->versions($package['id'])['versions']], 'index');
        });
    }

    public function history(): void
    {
        $this->show(function (): void {
            $package = $this->qm()->service->package($this->query('package_id'));
            $this->page('history', $package['name'], ['package' => $package] + $this->qm()->service->history($package['id'], $this->query('before') ?: 0), 'index');
        });
    }

    /** What this person is asked to say yes to, what they may release, and suggestions they may decide on. */
    public function waiting(): void
    {
        $this->show(function (): void {
            $qm = $this->qm();
            $user = $qm->access->user();
            $proposals = array_filter($qm->proposals->proposals()['proposals'], fn (array $p): bool => $qm->access->manages($user, (int) $qm->packages->find($p['package_id'])['project_id']));
            $this->page('waiting', t('Waiting for me'), ['packages' => $qm->people->waitingFor($user), 'releases' => $qm->service->toRelease()['versions'], 'proposals' => array_values($proposals), 'agent' => $qm->access->isAgent($user)], 'waiting');
        });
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
                'difference' => $ask === null ? null : $qm->service->difference($package['id'], $ask['compared_to'], $ask['version'])], 'waiting');
        });
    }

    public function proposal(): void
    {
        $this->show(function (): void {
            $proposal = $this->qm()->proposals->proposal($this->query('proposal_id'));
            $this->page('proposal', $proposal['title'], ['proposal' => $proposal, 'package' => $this->qm()->service->package($proposal['package_id'])], 'waiting');
        });
    }

    public function computers(): void
    {
        $this->show(fn () => $this->computersPage());
    }

    /** What a project gives its people. */
    public function project(): void
    {
        $this->show(function (): void {
            $project = $this->getProject();
            $qm = $this->qm();
            $given = $qm->people->projectPackages((int) $project['id']);
            $ids = array_column($given['packages'], 'id');
            $only = static fn (array $rows): array => array_values(array_filter($rows, static fn (array $r): bool => in_array($r['package_id'], $ids, true)));
            $more = array_filter($qm->service->packages()['packages'], static fn (array $p): bool => !in_array($p['id'], $ids, true) && in_array($p['project_id'], [0, (int) $project['id']], true));
            $this->response->html($this->helper->layout->project('Quartermaster:project', $given + [
                'title' => t('Skills'), 'page' => 'project', 'project' => $project, 'more' => array_values($more),
                'releases' => $only($qm->service->toRelease()['versions']), 'proposals' => $only($qm->proposals->proposals()['proposals']),
                'may_add' => $qm->access->mayAdd($qm->access->user(), (int) $project['id']), 'agent' => $qm->access->isAgent($qm->access->user()),
            ]));
        });
    }
}
