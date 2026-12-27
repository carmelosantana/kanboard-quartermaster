<?php

namespace Kanboard\Plugin\Quartermaster;

use Kanboard\Core\Plugin\Base;
use Kanboard\Plugin\Quartermaster\Api\Tools;
use Kanboard\Plugin\Quartermaster\Model\Quartermaster;
use Pimple\Container;

final class Plugin extends Base
{
    public function initialize()
    {
        $this->container['quartermaster'] = static fn (Container $container): Quartermaster => new Quartermaster($container);
        if (isset($this->container['api'])) {
            foreach (Tools::procedures($this->container['quartermaster']) as $name => $work) {
                $this->api->getProcedureHandler()->withCallback($name, $work);
            }
        }
    }

    public function getPluginName() { return 'Quartermaster'; }
    public function getPluginAuthor() { return 'Carmelo Santana'; }
    public function getPluginVersion() { return json_decode((string) file_get_contents(__DIR__.'/plugin.json'), true)['version']; }
    public function getCompatibleVersion() { return '>=1.2.47'; }
    public function getPluginDescription() { return t('Keeps agent skills on your Kanboard, and every computer in step with them.'); }
    public function getPluginHomepage() { return 'https://github.com/carmelosantana/kanboard-quartermaster'; }
    public function getPluginLicense() { return 'MIT'; }
}
