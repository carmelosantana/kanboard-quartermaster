<?php

namespace Kanboard\Plugin\Quartermaster\Controller;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Plugin\Quartermaster\Model\Archive;
use Kanboard\Plugin\Quartermaster\Model\Quartermaster;

/** What the pages share. Every rule about who may do what is in the models, which every action goes through. */
trait PageTrait
{
    private function qm(): Quartermaster
    {
        return $this->container['quartermaster'];
    }

    /** Turns a refusal into Kanboard's own page. */
    private function guarded(callable $work): mixed
    {
        try {
            return $work();
        } catch (AccessDeniedException) {
            throw new AccessForbiddenException();
        }
    }

    private function requirePost(): void
    {
        if (!$this->request->isPost()) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();
    }

    /** A form field as it was sent. */
    private function raw(string $name): string
    {
        $value = $this->request->getRawValue($name);
        return is_string($value) ? $value : '';
    }

    private function field(string $name): string
    {
        return trim($this->raw($name));
    }

    /** @return array<string> */
    private function strings(string $name): array
    {
        $value = $this->request->getRawValue($name);
        return is_array($value) ? array_filter($value, is_string(...)) : [];
    }

    private function query(string $name): string
    {
        $value = $this->request->getStringParam($name);
        return is_string($value) ? $value : '';
    }

    /** Runs a change. Says what went wrong in place of $done when a value is not right. */
    private function change(callable $work, string $done = ''): mixed
    {
        try {
            $result = $this->guarded($work);
        } catch (InvalidArgumentException $e) {
            $this->flash->failure($e->getMessage());
            return null;
        }
        $done !== '' && $this->flash->success($done);
        return $result ?? true;
    }

    private function page(string $page, string $title, array $params = [], string $tab = ''): void
    {
        $qm = $this->qm();
        $user = $qm->access->id();
        $this->response->html($this->helper->layout->app('Quartermaster:'.$page, ['title' => $title, 'page' => $page, 'tab' => $tab, 'waits' => $user > 0 ? $qm->people->waits($user) : 0] + $params));
    }

    private function to(string $action, array $params = [], string $anchor = ''): void
    {
        $this->response->redirect($this->helper->url->to('QuartermasterController', $action, ['plugin' => 'Quartermaster'] + $params, $anchor));
    }

    /** Where this person may put a package: 0 is the site. @return array<int, string> */
    private function places(): array
    {
        $access = $this->qm()->access;
        $user = $access->user();
        $places = $access->mayAdd($user, 0) ? [0 => t('Everyone on this Kanboard')] : [];
        foreach ($access->projects($user) as $id => $name) {
            $access->mayAdd($user, (int) $id) && $places[(int) $id] = $name;
        }
        return $places;
    }

    /** Adding skills, also with what GitHub has or with what could not be used. */
    private function addPage(array $params = []): void
    {
        $this->page('add', t('Add skills'), $params + ['places' => $this->places(), 'found' => null, 'address' => '', 'ref' => '', 'values' => []], 'index');
    }

    /** My computers, with the code of a new computer when there is one: it is shown once. */
    private function computersPage(?array $invite = null): void
    {
        $qm = $this->qm();
        $user = $qm->access->user();
        $this->page('computers', t('My computers'), $qm->devices->mine() + ['invite' => $invite, 'agent' => $qm->access->isAgent($user), 'admin' => $qm->access->admin($user), 'base' => $qm->base()], 'computers');
    }

    /**
     * One file in the editor. $draft holds what someone typed when it could not be saved: it is always given back.
     *
     * @param array{path?: string, text?: string, executable?: bool, note?: string, problem?: string, since?: array} $draft
     */
    private function filePage(mixed $package, mixed $number, string $path, array $draft = []): void
    {
        $qm = $this->qm();
        $package = $qm->service->package($package);
        $version = $qm->service->version($package['id'], $number);
        $there = in_array($path, array_column($version['files'], 'path'), true);
        if ($path !== '' && !$there && $draft === []) {
            throw new InvalidArgumentException('There is no such file in this version.');
        }
        $file = $there ? $qm->service->file($package['id'], $path, $version['number']) : ['path' => '', 'text' => '', 'executable' => false, 'size' => 0, 'sha256' => ''];
        $this->page('file', $path === '' ? t('New file') : $path, [
            'package' => $package, 'version' => $version, 'file' => $file, 'draft' => $draft,
            'saves' => $package['owner'] === 'board' && $package['may_edit'],
        ], 'index');
    }

    /** What an upload brought, in the form the API takes. @return list<array{path: string, content_base64: string, executable: ?bool}> */
    private function uploaded(): array
    {
        $files = [];
        $archive = $this->request->getFileInfo('archive');
        if (($archive['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $this->arrived($archive['error']);
            foreach (Archive::zip($archive['tmp_name']) as $path => [$bytes, $executable]) {
                $files[] = ['path' => (string) $path, 'content_base64' => base64_encode($bytes), 'executable' => $executable];
            }
        }
        $sent = $this->request->getFileInfo('files');
        $most = (int) ini_get('max_file_uploads');
        $names = is_array($sent['name'] ?? null) ? $sent['name'] : [];
        if ($most > 0 && count($names) >= $most) {
            throw new InvalidArgumentException('This server takes fewer than '.$most.' files at a time and drops the rest without a word, so nothing was saved. Send them as one zip file.');
        }
        foreach ($names as $i => $name) {
            if (($sent['error'][$i] ?? 0) === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $this->arrived($sent['error'][$i]);
            $bytes = (string) file_get_contents($sent['tmp_name'][$i]);
            // A browser does not say which files may run. A new one that begins like a script does; a known one keeps what it had.
            $files[] = ['path' => ltrim((string) ($sent['full_path'][$i] ?? $name), '/'), 'content_base64' => base64_encode($bytes), 'executable' => str_starts_with($bytes, '#!') ? true : null];
        }
        return $files !== [] ? $files : throw new InvalidArgumentException('Choose files, a folder or a zip first.');
    }

    private function arrived(int $error): void
    {
        if ($error !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException(in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'That is larger than this server takes ('.ini_get('upload_max_filesize').').' : 'The upload did not arrive whole. Try again.');
        }
    }
}
