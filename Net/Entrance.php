<?php

namespace Kanboard\Plugin\Quartermaster\Net;

use Kanboard\Core\Http\Router;
use Pimple\Container;

/**
 * Stands in front of Kanboard's router, whose dispatch() is the first thing index.php does once all plugins are loaded
 * and before a session opens. A device is answered there and the request ends: no session, no cookie, no page. Every
 * other request goes on to the router that was there before, which can be another plugin's.
 */
final class Entrance extends Router
{
    private static bool $asked = false;

    public function __construct(Container $container, private readonly Router $before)
    {
        parent::__construct($container);
    }

    public function dispatch()
    {
        self::receive($this->container);
        $this->before->dispatch();
    }

    /** Answers and ends the request if a device asks. A second call in one request does nothing. */
    public static function receive(Container $container): void
    {
        if (self::$asked || PHP_SAPI === 'cli' || !isset($_GET['quartermaster'])) {
            return;
        }
        self::$asked = true;
        ini_set('display_errors', '0');
        ignore_user_abort(true);
        set_time_limit(120);
        $answer = $container['quartermaster']->door->answer($_SERVER, $_GET, static fn (int $most): string => (string) file_get_contents('php://input', length: $most + 1));
        header_remove();
        http_response_code($answer['status']);
        foreach ($answer['headers'] as $name => $value) {
            header($name.': '.$value);
        }
        echo $answer['body'];
        exit;
    }

    public function getPlugin() { return $this->before->getPlugin(); }
    public function getController() { return $this->before->getController(); }
    public function getAction() { return $this->before->getAction(); }
    public function getPath() { return $this->before->getPath(); }
    public function sanitize($value, $default = '') { return $this->before->sanitize($value, $default); }
}
