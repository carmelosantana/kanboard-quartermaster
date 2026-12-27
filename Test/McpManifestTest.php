<?php

namespace Kanboard\Plugin\Quartermaster\Test;

use Kanboard\Plugin\Quartermaster\Plugin;

require_once __DIR__.'/QuartermasterTestCase.php';

/** Checks mcp-tools.json against the suite's MCP description rules. */
final class McpManifestTest extends QuartermasterTestCase
{
    public function testVersionAndHandlersMatchThePlugin(): void
    {
        $manifest = self::manifest();
        $plugin = json_decode((string) file_get_contents(__DIR__.'/../plugin.json'), true);
        $this->assertSame('Quartermaster', $manifest['plugin']);
        $this->assertSame($plugin['version'], $manifest['version']);
        $this->assertSame([], $manifest['errors']);

        $declared = array_merge(...array_map(
            static fn (array $tool): array => array_column($tool['actions'], 'handler'),
            $manifest['tools']
        ));
        $instance = new Plugin($this->container);
        $handlers = $instance->getMcpHandlers();
        $this->assertEqualsCanonicalizing($declared, array_keys($handlers));
        $this->assertContainsOnlyInstancesOf(\Closure::class, $handlers);
    }

    public function testToolTextFollowsTheDescriptionRules(): void
    {
        foreach (self::manifest()['tools'] as $tool) {
            $name = $tool['name'];
            $this->assertMatchesRegularExpression('/\Aquartermaster_[a-z_]+\z/', $name);
            $this->assertLessThanOrEqual(32, strlen($name), $name);
            $this->assertMatchesRegularExpression('/\AQuartermaster [a-z ]+\z/', $tool['title'], $name);
            $this->assertLessThanOrEqual(64, strlen($tool['title']), $name);

            $description = $tool['description'];
            $this->assertGreaterThanOrEqual(200, strlen($description), $name);
            $this->assertLessThanOrEqual(600, strlen($description), $name);
            $this->assertStringContainsString('Quartermaster', $description, $name);
            $this->assertStringNotContainsString('—', $description, $name);
            $sentences = preg_split('/(?<=\.) /', $description);
            $this->assertGreaterThanOrEqual(2, count($sentences), $name);
            $this->assertLessThanOrEqual(5, count($sentences), $name);
            $this->assertLessThan(250, strlen($sentences[0]), $name);
            $this->assertLessThanOrEqual(8, count($tool['actions']), $name);
            foreach ($tool['actions'] as $action) {
                $this->assertMatchesRegularExpression('/\b'.$action['name'].'/i', $description, $name.' '.$action['name']);
            }
            foreach ($tool['argumentSchemas'] ?? [] as $argument => $schema) {
                $this->assertLessThanOrEqual(160, strlen($schema['description'] ?? ''), $name.' '.$argument);
            }
            $this->assertLessThan(5000, strlen(json_encode(self::publishedSchema($tool))), $name);
        }
    }

    public function testEveryArgumentHasASchema(): void
    {
        foreach (self::manifest()['tools'] as $tool) {
            $schemas = $tool['argumentSchemas'] ?? [];
            $used = [];
            foreach ($tool['actions'] as $action) {
                $used = [...$used, ...$action['params']['required'], ...$action['params']['optional']];
            }
            $this->assertEqualsCanonicalizing(array_values(array_unique($used)), array_keys($schemas), $tool['name']);
            foreach ($schemas as $argument => $schema) {
                $this->assertArrayHasKey('type', $schema, $argument);
            }
        }
    }

    public function testReadsWritesAndRemovalAreSeparateTools(): void
    {
        $confirm = ['quartermaster_removal' => 'package_id'];
        $reads = ['quartermaster_library'];
        foreach (self::manifest()['tools'] as $tool) {
            $name = $tool['name'];
            $read = in_array($name, $reads, true);
            $this->assertSame([$read, $read], [$tool['annotations']['readOnlyHint'], $tool['readTokens'] ?? false], $name);
            $this->assertSame(['full', 'admin'], $tool['profiles'], $name);
            $this->assertSame([isset($confirm[$name]), $confirm[$name] ?? null], [$tool['annotations']['destructiveHint'] ?? false, $tool['confirm'] ?? null], $name);
            foreach (isset($confirm[$name]) ? $tool['actions'] : [] as $action) {
                $this->assertContains($confirm[$name], $action['params']['required'], $name);
            }
        }
    }

    public function testAnAgentReadsAndSavesOverMcpButNeverReleasesOrAccepts(): void
    {
        $h = (new Plugin($this->container))->getMcpHandlers();
        $id = $this->make('orchard', $this->orchard, as: $this->mia)['package']['id'];
        $this->s->release($id, 1);
        $this->qm->people->assign($id, 'project', $this->orchard);
        $this->as($this->bot);
        $this->assertSame(['orchard'], array_column($h['list']([])['packages'], 'name'));
        $this->assertSame(self::skill(), $h['file'](['package_id' => $id, 'path' => 'skills/prune/SKILL.md'])['text']);
        $this->assertSame([2, true, 'saved'], array_values(array_intersect_key($h['save'](['package_id' => $id, 'base' => 1, 'files' => ['a.md' => 'By an agent']])['version'], array_flip(['number', 'state', 'by_agent']))));
        $this->refused(fn () => $h['save'](['package_id' => $id, 'base' => 1, 'files' => ['a.md' => 'Late']]), 'is the newest now');
        $w = $h['waitingForYou']()['packages'][0];
        $this->denied(fn () => $h['release'](['package_id' => $id, 'version' => 2]));
        $this->denied(fn () => $h['answer'](['package_id' => $id, 'version' => 1, 'tree' => $w['tree'], 'accept' => true]));
        $this->denied(fn () => $h['owner'](['package_id' => $id, 'owner' => 'git', 'repo' => 'github.com/x/y']));
        $this->denied(fn () => $h['deletePackage'](['package_id' => $id, 'name' => 'orchard']));
        $this->as($this->mia);
        $this->assertSame(2, $h['toRelease']()['versions'][0]['number']);
        $this->assertSame(2, $h['release'](['package_id' => $id, 'version' => 2])['released']);
        $this->as($this->tom);
        $w = $h['waitingForYou']()['packages'][0];
        $this->assertTrue($h['answer'](['package_id' => $id, 'version' => 2, 'tree' => $w['tree'], 'accept' => true])['accepted']);
        $this->as($this->mia);
        $this->assertSame(['deleted' => 'orchard'], $h['deletePackage'](['package_id' => $id, 'name' => 'orchard']));
    }

    /** The schema with the text McpServer adds to it. */
    private static function publishedSchema(array $tool): array
    {
        $properties = ['action' => ['type' => 'string', 'enum' => array_column($tool['actions'], 'name'), 'description' => 'Action to run']];
        foreach ($tool['argumentSchemas'] ?? [] as $argument => $schema) {
            $uses = [];
            foreach ($tool['actions'] as $action) {
                foreach (['required', 'optional'] as $kind) {
                    if (in_array($argument, $action['params'][$kind], true)) {
                        $uses[] = $action['name'].' ('.$kind.')';
                    }
                }
            }
            $schema['description'] = trim(($schema['description'] ?? '').' Used by '.implode(', ', $uses).'.');
            $properties[$argument] = $schema;
        }
        if (isset($tool['confirm'])) {
            $properties['confirm'] = ['type' => 'string', 'description' => 'Repeat the value of '.$tool['confirm'].' to confirm.'];
        }
        return ['type' => 'object', 'properties' => $properties, 'required' => ['action'], 'additionalProperties' => false];
    }

    private static function manifest(): array
    {
        return json_decode((string) file_get_contents(__DIR__.'/../mcp-tools.json'), true, flags: JSON_THROW_ON_ERROR);
    }
}
