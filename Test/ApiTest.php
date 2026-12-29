<?php

namespace Kanboard\Plugin\Quartermaster\Test;

use Kanboard\Plugin\Quartermaster\Api\Tools;
use Kanboard\Plugin\Quartermaster\Plugin;

require_once __DIR__.'/QuartermasterTestCase.php';

/** The JSON-RPC names, called the way a client calls them. */
final class ApiTest extends QuartermasterTestCase
{
    private function call(string $method, array $params = []): array
    {
        $server = new \JsonRPC\Server(json_encode(['jsonrpc' => '2.0', 'method' => $method, 'id' => 1, 'params' => $params]));
        unset($this->container['api']);
        $this->container['api'] = $server;
        foreach (Tools::procedures($this->qm) as $name => $work) {
            $server->getProcedureHandler()->withCallback($name, $work);
        }
        return json_decode($server->execute(), true);
    }

    public function testAPackageGoesRoundOverJsonRpc(): void
    {
        $made = $this->call('createQuartermasterPackage', ['name' => 'apples', 'files' => ['SKILL.md' => self::skill()]]);
        $id = $made['result']['package']['id'];
        $this->assertSame(1, $made['result']['version']['number']);
        $this->call('saveQuartermasterVersion', ['package_id' => $id, 'base' => 1, 'files' => ['skills/prune/more.md' => 'x'], 'note' => 'More']);
        $late = $this->call('saveQuartermasterVersion', ['package_id' => $id, 'base' => 1, 'files' => ['skills/prune/more.md' => 'y']]);
        $this->assertStringContainsString('version 2 is the newest', $late['error']['data'] ?? $late['error']['message']);
        $this->assertSame('x', $this->call('getQuartermasterFile', ['package_id' => $id, 'path' => 'skills/prune/more.md'])['result']['text']);
        $this->assertSame(2, $this->call('releaseQuartermasterVersion', ['package_id' => $id, 'version' => 2])['result']['released']);
        $this->assertArrayHasKey('error', $this->call('getQuartermasterPackage', ['package_id' => 99]));
    }

    /** Beige Code asks this way whether Quartermaster is here, where no ModMenu announces it. */
    public function testWhatWaitsRefusesAParameterItDoesNotKnow(): void
    {
        $this->assertSame(['packages' => []], $this->call('getQuartermasterWaiting')['result']);
        $this->assertSame(-32602, $this->call('getQuartermasterWaiting', ['beige' => true])['error']['code']);
    }

    public function testEveryNameOfTheApiSaysWhatItIsAbout(): void
    {
        foreach (array_keys(Tools::procedures($this->qm)) as $name) {
            $this->assertMatchesRegularExpression('/\A[a-z]+Quartermaster[A-Z][A-Za-z]+\z/', $name);
        }
    }

    public function testVersionMatchesPluginJson(): void
    {
        $json = json_decode((string) file_get_contents(__DIR__.'/../plugin.json'), true);
        $this->assertSame($json['version'], (new Plugin($this->container))->getPluginVersion());
        $this->assertSame(['Harbor', 'Foreman', 'McpServer', 'Agents'], array_column($json['recommends'], 'plugin'));
    }
}
