<?php

namespace Kanboard\Plugin\Quartermaster\Test;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Core\Plugin\SchemaHandler;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Quartermaster\Model\Quartermaster;
use Kanboard\Plugin\Quartermaster\Model\Service;
use Kanboard\Plugin\Quartermaster\Plugin;
use KanboardTests\units\Base;

final class Meanwhile extends \PDOStatement
{
    public static string $after = '';
    public static ?\Closure $do = null;

    protected function __construct()
    {
    }

    public function execute(?array $params = null): bool
    {
        $done = parent::execute($params);
        if (self::$do !== null && str_contains($this->queryString, self::$after)) {
            $do = self::$do;
            self::$do = null;
            $do();
        }
        return $done;
    }
}

/**
 * One Kanboard with a clock that stands still. root (1) is the site admin. mia manages Orchard, tom is a member there,
 * vera only looks on, otto is on no project, and bot is an agent with the role of a manager in Orchard.
 */
abstract class QuartermasterTestCase extends Base
{
    protected int $now = 1_800_000_000;
    protected Quartermaster $qm;
    protected Service $s;
    protected int $orchard;
    protected int $harbour;
    protected int $root = 1;
    protected int $mia;
    protected int $tom;
    protected int $vera;
    protected int $otto;
    protected int $bot;

    protected function setUp(): void
    {
        parent::setUp();
        (new SchemaHandler($this->container))->loadSchema('Quartermaster');
        foreach (['mia', 'tom', 'vera', 'otto', 'bot'] as $name) {
            $this->$name = (int) $this->container['userModel']->create(['username' => $name]);
        }
        $bot = $this->bot;
        $this->container['quartermasterClock'] = $this->container->protect(fn (): int => $this->now);
        $this->container['quartermasterRoster'] = static fn (): object => new class($bot) {
            public function __construct(private readonly int $bot) {}
            public function isAgent(int $id): bool { return $id === $this->bot; }
        };
        (new Plugin($this->container))->initialize();
        $this->qm = $this->container['quartermaster'];
        $this->s = $this->qm->service;
        $this->orchard = (int) $this->container['projectModel']->create(['name' => 'Orchard']);
        $this->harbour = (int) $this->container['projectModel']->create(['name' => 'Harbour']);
        foreach ([[$this->mia, Role::PROJECT_MANAGER], [$this->tom, Role::PROJECT_MEMBER], [$this->vera, Role::PROJECT_VIEWER], [$this->bot, Role::PROJECT_MANAGER]] as [$user, $role]) {
            $this->container['projectUserRoleModel']->addUser($this->orchard, $user, $role);
        }
        $this->as($this->root);
    }

    protected function tearDown(): void
    {
        // Postgres drops the database only when nobody holds the connection any more.
        // The dispatcher keeps the plugin's listener, and the test case would keep the dispatcher.
        Meanwhile::$do = null;
        unset($this->qm, $this->s, $this->dispatcher);
        parent::tearDown();
        gc_collect_cycles();
    }

    protected function as(int $user): Service
    {
        $this->container['userSession']->initialize($this->container['userModel']->getById($user));
        $this->container['memoryCache']->flush();
        return $this->s;
    }

    /**
     * Lets something happen in the middle of a request: right after its next question to the database that holds these
     * words. Two people at the same moment, without waiting for luck.
     */
    protected function meanwhile(string $after, callable $do): void
    {
        Meanwhile::$after = $after;
        Meanwhile::$do = $do(...);
        $this->container['db']->getConnection()->setAttribute(\PDO::ATTR_STATEMENT_CLASS, [Meanwhile::class, []]);
    }

    /** Files as the API takes them. */
    protected static function files(array $files): array
    {
        $out = [];
        foreach ($files as $path => $file) {
            [$bytes, $executable] = is_array($file) ? $file : [$file, false];
            $out[] = ['path' => $path, 'content_base64' => base64_encode($bytes), 'executable' => $executable];
        }
        return $out;
    }

    protected static function skill(string $name = 'prune', string $text = 'Cut the dead wood first.', string $front = ''): string
    {
        return "---\nname: $name\ndescription: How to $name an apple tree.\n$front---\n$text\n";
    }

    /** A package for everyone, or for one project, that is not released yet. */
    protected function make(string $name = 'apples', int $project = 0, array $files = [], ?int $as = null): array
    {
        return $this->as($as ?? $this->root)->create($name, self::files($files ?: ['skills/prune/SKILL.md' => self::skill()]), $project);
    }

    protected function refused(callable $work, string $says = ''): string
    {
        try {
            $work();
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString($says, $e->getMessage());
            return $e->getMessage();
        }
        $this->fail('That was not refused: '.$says);
    }

    protected function denied(callable $work): void
    {
        try {
            $work();
        } catch (AccessDeniedException) {
            $this->addToAssertionCount(1);
            return;
        }
        $this->fail('That was allowed.');
    }
}
