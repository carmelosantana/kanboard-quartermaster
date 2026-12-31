<?php

namespace Kanboard\Plugin\Quartermaster;

use Kanboard\Core\Plugin\Base;
use Kanboard\Plugin\Quartermaster\Api\Tools;
use Kanboard\Plugin\Quartermaster\Helper\QuartermasterHelper;
use Kanboard\Plugin\Quartermaster\Model\Quartermaster;
use Kanboard\Plugin\Quartermaster\Net\Entrance;
use Pimple\Container;

final class Plugin extends Base
{
    public function initialize()
    {
        $this->container['quartermaster'] = static fn (Container $container): Quartermaster => new Quartermaster($container);
        if (isset($this->container['router'])) {
            $before = $this->container['router'];
            unset($this->container['router']); // another plugin may have used it already, and its own steps are kept
            $this->container['router'] = new Entrance($this->container, $before);
            // A plugin loaded after this one can put its own router in our place. Then this is the last moment to answer.
            $this->dispatcher->addListener('app.bootstrap', fn () => Entrance::receive($this->container), 1000);
        }
        if (isset($this->container['api'])) {
            foreach (Tools::procedures($this->container['quartermaster']) as $name => $work) {
                $this->api->getProcedureHandler()->withCallback($name, $work);
            }
        }
        $this->hook->on('foreman:jobs', fn (): array => [[
            'id' => 'quartermaster.sources',
            'plugin' => 'Quartermaster',
            'title' => t('Look for new commits of skills from GitHub'),
            'interval' => 3600,
            'budget' => 60,
            'run' => function (int $deadline, string $trigger): array {
                ['seen' => $seen, 'new' => $new, 'trouble' => $trouble] = $this->container['quartermaster']->sources->checkAll($deadline);
                return ['status' => $seen > 0 && $trouble === $seen ? 'failed' : 'done', 'summary' => "$seen looked at, $new new, $trouble with trouble"];
            },
        ]]);

        $this->helper->register('quartermaster', QuartermasterHelper::class);
        $this->hook->on('template:header:dropdown', ['template' => 'Quartermaster:parts/dropdown']);
        $this->hook->on('template:project:sidebar', ['template' => 'Quartermaster:parts/project-link']);
        $this->hook->on('template:project:dropdown', ['template' => 'Quartermaster:parts/project-link']);
        $this->hook->on('template:dashboard:sidebar', ['template' => 'Quartermaster:parts/dashboard-link']);
        $this->hook->on('template:dashboard:show:before-filter-box', ['template' => 'Quartermaster:parts/dashboard']);
        $app = static fn (string $id, string $label, string $icon, string $action, array $keywords): array => [
            'id' => "quartermaster.$id", 'label' => $label, 'icon' => $icon, 'keywords' => $keywords,
            'route' => ['QuartermasterController', $action, 'plugin' => 'Quartermaster'], 'can' => static fn (array $user): bool => true,
        ];
        $this->hook->on('kit:apps', static fn (): array => [
            $app('skills', t('Skills'), 'graduation-cap', 'index', ['skills', 'agents', 'packages', 'library']),
            $app('mine', t('My skills'), 'user-o', 'waiting', ['skills', 'computers', 'accept', 'updates']),
        ]);
        // Beige Code asks which of its add-ons this Kanboard can serve.
        $this->hook->on('beige:addons', static fn (): array => [['id' => 'skills', 'api' => 1, 'scope' => 'account']]);
    }

    public function onStartup()
    {
        $controller = strtolower((string) $this->router->getController());
        if (strcasecmp((string) $this->router->getPlugin(), 'Quartermaster') === 0) {
            foreach (['draft', 'quartermaster', 'editor'] as $script) {
                $this->hook->on('template:layout:js', ['template' => "plugins/Quartermaster/Assets/js/$script.js"]);
            }
        } elseif ($controller !== 'dashboardcontroller') {
            return;
        }
        $this->hook->on('template:layout:css', ['template' => 'plugins/Quartermaster/Assets/css/quartermaster.css']);
    }

    /** Local handlers named by mcp-tools.json. McpServer asks for them; nothing else does. */
    public function getMcpHandlers(): array
    {
        return Tools::handlers($this->container['quartermaster']);
    }

    public function getPluginName() { return 'Quartermaster'; }
    public function getPluginAuthor() { return 'Carmelo Santana'; }
    public function getPluginVersion() { return json_decode((string) file_get_contents(__DIR__.'/plugin.json'), true)['version']; }
    public function getCompatibleVersion() { return '>=1.2.47'; }
    public function getPluginDescription() { return t('Keeps agent skills on your Kanboard, and every computer in step with them.'); }
    public function getPluginHomepage() { return 'https://github.com/carmelosantana/kanboard-quartermaster'; }
    public function getPluginLicense() { return 'MIT'; }
}
