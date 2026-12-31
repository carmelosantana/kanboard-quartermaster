<?php

namespace Kanboard\Plugin\Quartermaster\Net;

use InvalidArgumentException;
use JsonRPC\Exception\AccessDeniedException;
use Kanboard\Plugin\Quartermaster\Model\ClientFile;
use Kanboard\Plugin\Quartermaster\Model\Input;
use Kanboard\Plugin\Quartermaster\Model\Quartermaster;
use Kanboard\Plugin\Quartermaster\Model\Store;
use Throwable;

/**
 * What a computer asks: ?quartermaster=check|set|files|report|push|propose|leave|enrol|client. Each request carries the computer's own token, which
 * acts for its person within these few questions and nothing else. It can never say yes, save or release for them.
 */
final class Door
{
    private const BODY_MAX = 24 * 1024 * 1024;
    /** To enrol nobody has to be known yet, and a code and three names are short. */
    private const ENROL_MAX = 10_000;
    /** Objects, lists and entries in one body. The largest report there may be has fewer. */
    private const THINGS_MAX = 100_000;
    /** Question => the method it comes with. */
    private const ASKS = ['client' => 'GET', 'check' => 'GET', 'set' => 'GET', 'files' => 'POST', 'report' => 'POST', 'push' => 'POST', 'propose' => 'POST', 'leave' => 'POST', 'enrol' => 'POST'];

    public function __construct(private readonly Quartermaster $app)
    {
    }

    /**
     * @param callable(int): string $read reads the body, up to one byte more than allowed
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public function answer(array $server, array $get, callable $read): array
    {
        $what = is_string($get['quartermaster'] ?? null) ? $get['quartermaster'] : '';
        $method = self::ASKS[$what] ?? null;
        if ($method === null) {
            return $this->say(404, ['error' => 'There is no such question.'], $server);
        }
        if (($server['REQUEST_METHOD'] ?? '') !== $method) {
            return $this->say(405, ['error' => "Ask this with $method."], $server);
        }
        if ($what === 'client') {
            // The program itself, for a computer that has none yet. It is the same for everyone and holds nothing secret.
            return ['status' => 200, 'headers' => ['Content-Type' => 'text/javascript; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'], 'body' => ClientFile::source()];
        }
        try {
            $devices = $this->app->devices;
            $device = null;
            if ($what !== 'enrol') {
                $device = $devices->byToken((string) ($server['HTTP_X_QUARTERMASTER_TOKEN'] ?? ''));
                if ($device === null) {
                    return $this->say(401, ['error' => 'This computer is not signed in to this board. Enrol it again.'], $server);
                }
                if (!$this->app->access->active((int) $device['user_id'])) {
                    return $this->say(403, ['error' => 'The account of this computer is switched off.'], $server);
                }
                $pushes = (int) $device['may_push'] === 1;
                $this->app->access->act((int) $device['user_id'], $what === 'push' && $pushes);
                $devices->seen($device);
                if ($what === 'push' && !$pushes) {
                    return $this->say(403, ['error' => 'This computer may not send packages yet. Allow it under My skills: '.$this->app->link('computers'), 'code' => 'may_push'], $server);
                }
            }
            $body = $method === 'POST' ? $this->body($read, $what === 'enrol' ? self::ENROL_MAX : self::BODY_MAX) : [];
            return $this->say(200, match ($what) {
                'check' => $devices->check($device, $get['n'] ?? 0, $get['h'] ?? ''),
                'set' => $devices->set($device),
                'files' => $devices->files($device, $body['hashes'] ?? null),
                'report' => $devices->report($device, $body),
                'push' => $this->app->sources->push($body),
                'propose' => $this->app->proposals->sendBack($body, $device['name']),
                'leave' => $devices->leave($device),
                'enrol' => $devices->redeem($body['code'] ?? '', $body['name'] ?? '', $body['client'] ?? '', $body['platform'] ?? '', $body['named'] ?? true),
            }, $server);
        } catch (AccessDeniedException) {
            return $this->say($what === 'files' ? 404 : 403, ['error' => $what === 'enrol' ? 'This code is wrong, used or too old. Make a new one under My skills.' : 'That is not there, or not yours.'], $server);
        } catch (InvalidArgumentException $e) {
            return $this->say(400, ['error' => $e->getMessage()], $server);
        } catch (Throwable $e) {
            error_log('Quartermaster: '.$e);
            return $this->say(500, ['error' => 'Kanboard could not answer. Its log says why.'], $server);
        } finally {
            $this->app->access->act(0);
        }
    }

    private function body(callable $read, int $most): array
    {
        $raw = $read($most);
        if (strlen($raw) > $most) {
            throw new InvalidArgumentException('This is more than Kanboard takes at once.');
        }
        return Input::json($raw, self::THINGS_MAX, 'This is more than Kanboard takes at once.') ?? throw new InvalidArgumentException('The body must be a JSON object.');
    }

    private function say(int $status, array $answer, array $server): array
    {
        $body = Store::json($answer);
        $headers = ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff'];
        if (strlen($body) > 2000 && function_exists('gzencode') && str_contains((string) ($server['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip')) {
            $body = (string) gzencode($body, 5);
            $headers['Content-Encoding'] = 'gzip';
        }
        return ['status' => $status, 'headers' => $headers + ['Content-Length' => (string) strlen($body)], 'body' => $body];
    }
}
