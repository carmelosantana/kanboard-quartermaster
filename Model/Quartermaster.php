<?php

namespace Kanboard\Plugin\Quartermaster\Model;

use Kanboard\Plugin\Quartermaster\Net\Door;
use Pimple\Container;

/**
 * The parts of this plugin, each made once.
 *
 * @property-read Db $db
 * @property-read Store $store
 * @property-read Access $access
 * @property-read Packages $packages
 * @property-read Service $service
 * @property-read People $people
 * @property-read Devices $devices
 * @property-read Proposals $proposals
 * @property-read Sources $sources
 * @property-read Door $door
 */
final class Quartermaster
{
    /** The agents the client knows. */
    public const AGENTS = ['claude', 'codex', 'antigravity', 'cursor', 'grok', 'muse', 'opencode', 'pi'];

    private array $made = [];

    public function __construct(public readonly Container $container)
    {
    }

    public function __get(string $name): object
    {
        return $this->made[$name] ??= match ($name) {
            'db' => new Db($this->container['db']->getConnection()),
            'store' => new Store($this->db),
            'access' => new Access($this),
            'packages' => new Packages($this),
            'service' => new Service($this),
            'people' => new People($this),
            'devices' => new Devices($this),
            'proposals' => new Proposals($this),
            'sources' => new Sources($this),
            'door' => new Door($this),
        };
    }

    public function now(): int
    {
        return isset($this->container['quartermasterClock']) ? ($this->container['quartermasterClock'])() : time();
    }

    public function state(string $name): string
    {
        return (string) $this->db->value('SELECT value FROM qm_state WHERE name = ?', [$name]);
    }

    public function remember(string $name, string $value): void
    {
        $this->db->insertOnce('qm_state', ['name' => $name, 'value' => $value], 'name');
        $this->db->change('UPDATE qm_state SET value = ? WHERE name = ?', [$value, $name]);
    }

    /** The address of a page, for messages that leave Kanboard. */
    public function link(string $action, array $params = []): string
    {
        return $this->container['helper']->url->to('QuartermasterController', $action, ['plugin' => 'Quartermaster'] + $params, '', true);
    }
}
