<?php

namespace Kanboard\Plugin\Quartermaster\Net;

use Closure;
use InvalidArgumentException;

/**
 * Reads public repositories on GitHub: two fixed hosts, over HTTPS, no redirects, no account. What someone types only
 * ever becomes an owner, a name, a branch and a folder; the address itself is never fetched. A branch or tag is turned
 * into the full id of a commit first, and only that commit is downloaded.
 */
final class GitHub
{
    private const API = 'https://api.github.com';
    private const CODE = 'https://codeload.github.com';
    private const ARCHIVE_MAX = 60_000_000;
    private const ANSWER_MAX = 2_000_000;

    /** @param ?Closure $http for tests: fn (string $url, ?string $to): array{int, string} */
    public function __construct(private readonly ?Closure $http = null)
    {
    }

    /** @return array{owner: string, name: string, ref: string, path: string} */
    public static function address(mixed $address): array
    {
        $a = is_string($address) ? trim($address) : '';
        $a = (string) preg_replace('~^(?:https?://)?(?:www\.)?github\.com/|^git@github\.com:|^ssh://git@github\.com/~i', '', $a, 1, $found);
        if (!preg_match('~\A([A-Za-z0-9](?:[A-Za-z0-9-]{0,38}))/([A-Za-z0-9._-]{1,100}?)(?:\.git)?(?:/(?:tree|blob)/([^/?#]+)(?:/([^?#]*?))?)?/?(?:[?#].*)?\z~', $a, $m) || in_array($m[2], ['.', '..'], true)
            || (!$found && str_contains($a, '://'))) {
            throw new InvalidArgumentException('Give a public repository on GitHub, for example: github.com/anthropics/skills');
        }
        $path = rawurldecode($m[4] ?? '');
        return ['owner' => $m[1], 'name' => $m[2], 'ref' => rawurldecode($m[3] ?? ''), 'path' => str_ends_with($path, '/SKILL.md') ? dirname($path) : $path];
    }

    /** @return array{id: int, name: string, default: string, licence: string} */
    public function repository(string $owner, string $name): array
    {
        $r = $this->ask("/repos/$owner/$name") ?? throw new InvalidArgumentException("GitHub has no public repository $owner/$name.");
        if (!is_int($r['id'] ?? null) || ($r['private'] ?? true) !== false || !is_string($r['full_name'] ?? null) || !is_string($r['default_branch'] ?? null)) {
            throw new InvalidArgumentException('Only public repositories can be read from here. Push a private one from a checkout.');
        }
        return ['id' => $r['id'], 'name' => $r['full_name'], 'default' => $r['default_branch'], 'licence' => is_string($r['license']['spdx_id'] ?? null) ? $r['license']['spdx_id'] : ''];
    }

    /** The full id of the commit a branch, a tag or a full id means now. Branches and tags are asked for by kind, so one that is named like a commit fools nobody. */
    public function commit(string $repo, string $ref): string
    {
        if (preg_match('/\A[0-9a-f]{40}\z/', $ref)) {
            $sha = $this->ask("/repos/$repo/git/commits/$ref")['sha'] ?? null;
            return $sha === $ref ? $sha : throw new InvalidArgumentException('GitHub has no such commit there.');
        }
        $name = implode('/', array_map(rawurlencode(...), explode('/', $ref)));
        $object = $this->ask("/repos/$repo/git/ref/heads/$name")['object'] ?? $this->ask("/repos/$repo/git/ref/tags/$name")['object'] ?? null;
        for ($i = 0; $i < 3 && ($object['type'] ?? '') === 'tag'; $i++) {
            $object = $this->ask("/repos/$repo/git/tags/".rawurlencode((string) $object['sha']))['object'] ?? null;
        }
        $sha = $object['sha'] ?? null;
        return ($object['type'] ?? '') === 'commit' && is_string($sha) && preg_match('/\A[0-9a-f]{40}\z/', $sha) ? $sha : throw new InvalidArgumentException('There is no branch or tag "'.$ref.'" in '.$repo.'.');
    }

    /**
     * Downloads one commit into a temporary file and hands it to $read. The file is gone afterwards.
     *
     * @template T
     * @param callable(string): T $read
     * @return T
     */
    public function archive(string $repo, string $commit, callable $read): mixed
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'qm');
        try {
            [$status] = $this->get(self::CODE."/$repo/tar.gz/$commit", $file);
            if ($status !== 200) {
                throw new InvalidArgumentException("GitHub did not send the files (status $status).");
            }
            return $read($file);
        } finally {
            @unlink($file);
        }
    }

    private function ask(string $path): ?array
    {
        [$status, $body] = $this->get(self::API.$path, null);
        if ($status === 404 || $status === 422) {
            return null;
        }
        if ($status === 403 || $status === 429) {
            throw new InvalidArgumentException('GitHub answers no more questions for now. Without an account it takes 60 in an hour. Try again later, or push from a checkout.');
        }
        $data = $status === 200 ? json_decode($body, true) : null;
        return is_array($data) ? $data : throw new InvalidArgumentException($status >= 300 && $status < 400 ? 'This repository has moved. Use its new address.' : "GitHub could not answer (status $status).");
    }

    /** @return array{int, string} status and body; with $to the body goes into that file */
    private function get(string $url, ?string $to): array
    {
        if ($this->http !== null) {
            return ($this->http)($url, $to);
        }
        if (defined('QUARTERMASTER_GITHUB_FIXTURE')) {
            return self::fixture($url, $to, (string) constant('QUARTERMASTER_GITHUB_FIXTURE'));
        }
        if (!function_exists('curl_init')) {
            throw new InvalidArgumentException('This Kanboard cannot reach GitHub, because PHP has no curl. Push from a checkout.');
        }
        $curl = curl_init($url);
        $max = $to === null ? self::ANSWER_MAX : self::ARCHIVE_MAX;
        $out = $to === null ? null : fopen($to, 'wb');
        $body = '';
        $size = 0;
        curl_setopt_array($curl, [
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => $to === null ? 20 : 90, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT => 'kanboard-plugin', CURLOPT_HTTPHEADER => $to === null ? ['Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28'] : [],
            CURLOPT_WRITEFUNCTION => static function ($_, string $part) use (&$body, &$size, $max, $out): int {
                $size += strlen($part);
                if ($size > $max) {
                    return 0;
                }
                $out === null ? $body .= $part : fwrite($out, $part);
                return strlen($part);
            },
        ]);
        curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_errno($curl);
        $out === null || fclose($out);
        if ($size > $max) {
            throw new InvalidArgumentException('This repository is too large to read from here. Push it from a checkout.');
        }
        if ($error !== 0) {
            throw new InvalidArgumentException('GitHub does not answer. Try again later.');
        }
        return [$status, $body];
    }

    /** Answers from files, for the test stack. Only a constant in Kanboard's own config.php switches this on. */
    private static function fixture(string $url, ?string $to, string $folder): array
    {
        $file = $folder.'/'.str_replace('https://', '', $url).($to === null ? '.json' : '');
        if (str_contains($file, '..') || !is_file($file)) {
            return [404, ''];
        }
        if ($to === null) {
            return [200, (string) file_get_contents($file)];
        }
        copy($file, $to);
        return [200, ''];
    }
}
