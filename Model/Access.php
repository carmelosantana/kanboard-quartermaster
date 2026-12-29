<?php

namespace Kanboard\Plugin\Quartermaster\Model;

use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Security\Role;

/**
 * Who may do what. "No such thing" and "not for you" are one answer.
 *
 *  - A package without a project belongs to the site: everyone sees it, site managers change and release it.
 *  - A package with a project belongs to its people: everyone on it sees it and may suggest, project managers save and
 *    release.
 *  - An agent has the rights of its role, but it never releases, approves or accepts. Only a person does. Who is an agent
 *    is known from the Agents plugin. Without it every account counts as a person.
 *  - A computer suggests, and that is all, whatever its person may do. When its person allowed it, it may also send
 *    packages from Git, which then wait for a release.
 */
final class Access
{
    private int $acting = 0;
    private bool $pushes = false;

    public function __construct(private readonly Quartermaster $app)
    {
    }

    /** A computer with a good token acts for its person until the request ends. 0 stops that. */
    public function act(int $user, bool $pushes = false): void
    {
        $this->acting = $user;
        $this->pushes = $pushes;
    }

    /** The account that asks, or 0. The application token has no person behind it. */
    public function id(): int
    {
        if ($this->acting > 0) {
            return $this->acting;
        }
        $c = $this->app->container;
        return isset($c['api']) && $c['api']->getUsername() === 'jsonrpc' ? 0 : (int) $c['userSession']->getId();
    }

    public function user(): int
    {
        $id = $this->id();
        return $id > 0 && $this->active($id) ? $id : throw new AccessDeniedException();
    }

    /** The same, and it is a person who asks, not an agent and not a computer on its own. */
    public function person(): int
    {
        $id = $this->user();
        return $this->acting > 0 || $this->isAgent($id) ? throw new AccessDeniedException() : $id;
    }

    public function active(int $user): bool
    {
        $row = $this->app->container['userModel']->getById($user);
        return !empty($row) && (int) $row['is_active'] === 1;
    }

    public function isAgent(int $user): bool
    {
        $c = $this->app->container;
        $roster = isset($c['quartermasterRoster']) ? $c['quartermasterRoster'] : (isset($c['pluginLoader'], $c['pluginLoader']->getPlugins()['Agents']) ? new \Kanboard\Plugin\Agents\Model\AgentTable($c) : null);
        return $roster?->isAgent($user) ?? false;
    }

    public function admin(int $user): bool
    {
        return ($this->app->container['userModel']->getById($user)['role'] ?? '') === Role::APP_ADMIN;
    }

    public function siteManager(int $user): bool
    {
        return in_array($this->app->container['userModel']->getById($user)['role'] ?? '', [Role::APP_ADMIN, Role::APP_MANAGER], true);
    }

    public function role(int $user, int $project): string
    {
        $c = $this->app->container;
        if ($project < 1 || empty($c['projectModel']->getById($project))) {
            return '';
        }
        $role = $this->admin($user) ? Role::PROJECT_MANAGER : (string) $c['projectUserRoleModel']->getUserRole($project, $user);
        return $c['role']->isCustomProjectRole($role) ? Role::PROJECT_MEMBER : $role;
    }

    /** @return array<int, string> active projects the person is on, by name */
    public function projects(int $user): array
    {
        return $this->app->container['projectUserRoleModel']->getActiveProjectsByUser($user);
    }

    public function sees(int $user, array $package): bool
    {
        return $package['project_id'] === null || $this->role($user, (int) $package['project_id']) !== '';
    }

    public function edits(int $user, array $package): bool
    {
        return $this->mayAdd($user, (int) $package['project_id']);
    }

    /** May this account make packages here? 0 is the site. */
    public function mayAdd(int $user, int $project): bool
    {
        return ($this->acting === 0 || $this->pushes) && $this->leads($user, $project);
    }

    /** May this account make packages anywhere here? */
    public function addsSomewhere(int $user): bool
    {
        return $this->mayAdd($user, 0) || array_filter(array_keys($this->projects($user)), fn (int $project): bool => $this->mayAdd($user, $project)) !== [];
    }

    /** Nobody manages anything through a computer's token. */
    public function manages(int $user, int $project): bool
    {
        return $this->acting === 0 && $this->leads($user, $project);
    }

    /** What the role of an account allows, whoever asks. */
    public function leads(int $user, int $project): bool
    {
        return $project === 0 ? $this->siteManager($user) : $this->role($user, $project) === Role::PROJECT_MANAGER;
    }
}
