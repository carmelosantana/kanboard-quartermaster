<?php

namespace Kanboard\Plugin\Quartermaster\Model;

/**
 * What in a package can run or widen what an agent may do, and what its text tells an agent to run, fetch or open. A
 * version that brings something new here asks people again, also when they let the package update by itself. An edit to
 * a program counts as something new. Everything is only read. When in doubt, it is on the list.
 */
final class Risks
{
    /** Kinds that run or give access. The rest are words: they still ask, but a person may accept them from anywhere. */
    public const RUNNING = ['program', 'hook', 'server', 'tools', 'command', 'setting'];
    public const WORDS = ['shell', 'address', 'secret', 'folder'];

    private const PROGRAMS = '/\.(?:sh|bash|zsh|fish|ksh|command|py|pyw|rb|pl|pm|php|phar|js|mjs|cjs|jsx|ts|mts|cts|tsx|lua|tcl|r|jl|go|rs|java|kts?|swift|applescript|scpt|ps1|psm1|bat|cmd|vbs|wsf|exe|dll|so|dylib|bin|app|msi|deb|rpm|jar|war|class|wasm|node|whl|egg|gem|crx|vsix|mcpb|dxt|zip|tar|t?gz|tgz|bz2|xz|zst|7z|rar|make|mk|gradle|awk|sql)$|(?:^|\/)(?:makefile|dockerfile|justfile|rakefile|procfile)$/i';
    /** Files without an ending that are words. Any other file without one can be a program, so it counts as one. */
    private const PLAIN = '/(?:^|\/)(?:licen[cs]e|copying|notice|readme|upstream|changelog|changes|version|authors|contributors|codeowners|todo)$/i';
    /** Agents read hooks and permissions from files with these names. */
    private const SETTINGS = '/(?:^|\/)settings(?:\.local)?\.json$|^(?:\.[a-z]+\/)?config\.(?:json|toml)$/i';
    private const FOLDERS = '/(?:^|\/)(?:bin|scripts|hooks|monitors)\/(?!.*\.(?:md|markdown|txt|png|jpe?g|webp|gif|svg)$)/i';
    /** The first bytes of scripts and of programs for Linux, Windows and macOS. */
    private const MAGIC = '/\A(?:#!|\x7fELF|MZ|\xcf\xfa\xed\xfe|\xce\xfa\xed\xfe|\xca\xfe\xba\xbe|\xfe\xed\xfa)/';
    private const HOOKS = '/(?:^|\/)(?:hooks|monitors)(?:\/[^\/]+)?\.json$/i';
    private const SERVERS = '/(?:^|[\/._-])(?:mcp|lsp|mcp_config)\.json$/i';
    private const MANIFESTS = '/(?:^|\/)(?:\.[a-z]+-plugin\/plugin|plugin|gemini-extension)\.json$/i';
    /** Manifest entries that only name or describe. */
    private const CALM = ['$schema', 'name', 'displayName', 'version', 'description', 'author', 'homepage', 'repository', 'license', 'keywords', 'category', 'tags', 'icon', 'skills', 'interface'];
    private const TOOLS = ['allowed-tools', 'allowed_tools', 'allowedtools', 'tools', 'permissionmode', 'permission-mode', 'permissions', 'mcpservers', 'mcp-servers', 'mcp_servers'];
    /** Entries of a header that only name, describe or sort. */
    private const CALM_KEYS = ['name', 'title', 'description', 'version', 'author', 'authors', 'license', 'licence', 'homepage', 'repository', 'metadata', 'category', 'tags', 'keywords', 'compatibility', 'icon', 'color', 'model', 'effort',
        'argument-hint', 'when_to_use', 'when-to-use', 'user-invocable', 'disable-model-invocation', 'paths', 'globs', 'alwaysapply'];
    /** Code blocks in these languages are data or prose. */
    private const CALM_CODE = ['json', 'jsonc', 'json5', 'yaml', 'yml', 'toml', 'md', 'markdown', 'text', 'txt', 'html', 'css', 'diff', 'csv', 'tsv', 'xml', 'ini', 'mermaid', 'svg', 'tree', 'log', 'output'];
    private const COMMANDS = '(?:sudo|curl|wget|npm|npx|pnpm|yarn|bunx?|pip3?|pipx|uvx?|cargo|go|gem|brew|apt|apt-get|dnf|git|gh|ssh|scp|rsync|rm|mv|cp|chmod|chown|ln|dd|kill|pkill|docker|podman|kubectl|systemctl|launchctl|crontab|node|deno|python3?|perl|ruby|php|bash|sh|zsh|eval|source|export|osascript|powershell|pwsh|nc|openssl|base64|mkfs|make|claude|codex|agy|grok|muse|opencode|pi)';
    private const SECRET = '~(?<![\w/.])(?:[\w./\~$-]*/)?(?:\.env(?:\.[\w-]+)?|\.netrc|\.npmrc|\.pypirc|\.git-credentials|\.ssh(?:/[\w.*-]+)?|\.aws(?:/[\w.*-]+)?|\.gnupg(?:/[\w.*-]+)?|\.kube(?:/[\w.*-]+)?|id_(?:rsa|dsa|ecdsa|ed25519)(?:\.\w+)?|(?:auth|credentials?|secrets?|tokens?|cookies)\.(?:json|ya?ml|toml|txt|sqlite|db)|[\w-]+\.(?:pem|p12|pfx|kdbx|keychain(?:-db)?))(?![\w])~i';
    private const FOLDER = '~(?<![\w./:>\-}])(?:\~/|\$\{?HOME\}?/|(?:\.\./)+|/(?:home|Users|etc|var|usr|opt|root|tmp|private|Library|Applications|mnt|srv|dev|proc|sys|boot|bin|sbin)/)[\w.@/+*-]*~';

    /**
     * @param array<string, array{string, bool}> $contents path => [bytes, executable]
     * @return list<array{key: string, kind: string, path: string, what: string}>
     */
    public static function of(array $contents): array
    {
        $found = [];
        $named = self::named($contents);
        foreach ($contents as $path => [$bytes, $executable]) {
            $path = (string) $path;
            // Where a program lies counts: another place can mean another moment to run it.
            $add = static function (string $kind, string $what, string $shown = '') use (&$found, $path): void {
                $key = $kind.':'.(in_array($kind, self::WORDS, true) ? '' : $path).':'.substr(hash('sha256', $what), 0, 32);
                $found[$key] ??= ['key' => $key, 'kind' => $kind, 'path' => $path, 'what' => mb_strimwidth(mb_scrub($shown, 'UTF-8'), 0, 200, '…')];
            };
            if (preg_match(self::HOOKS, $path)) {
                $add('hook', $bytes, self::starts($bytes));
            } elseif (preg_match(self::SERVERS, $path)) {
                $add('server', $bytes, self::starts($bytes));
            } elseif (preg_match(self::MANIFESTS, $path)) {
                self::manifest($bytes, $add);
            } elseif (preg_match(self::SETTINGS, $path)) {
                $add(isset((json_decode($bytes, true) ?: [])['hooks']) ? 'hook' : 'setting', $bytes, self::starts($bytes));
            } elseif ($executable || isset($named[$path]) || preg_match(self::PROGRAMS, $path) || preg_match(self::FOLDERS, $path) || preg_match(self::MAGIC, $bytes)
                || ($bytes !== '' && !str_contains(basename($path), '.') && !preg_match(self::PLAIN, $path))) {
                $add('program', ($executable ? 'x' : '-').$bytes);
            }
            if (preg_match('/\.(?:md|mdc|markdown|txt|toml)$/i', $path)) {
                self::text($bytes, $add);
            }
        }
        ksort($found, SORT_STRING);
        return array_values($found);
    }

    /** What $new has that $approved does not. */
    public static function fresh(array $new, array $approved): array
    {
        $known = array_column($approved, null, 'key');
        return array_values(array_filter($new, static fn (array $risk): bool => !isset($known[$risk['key']])));
    }

    /** Only what runs or gives access. */
    public static function running(array $risks): array
    {
        return array_values(array_filter($risks, static fn (array $risk): bool => in_array($risk['kind'], self::RUNNING, true)));
    }

    /** Files that a hook, a server or a manifest names, or that the text tells an agent to run. @return array<string, true> */
    private static function named(array $contents): array
    {
        $text = '';
        foreach ($contents as $path => [$bytes]) {
            if (preg_match(self::HOOKS, (string) $path) || preg_match(self::SERVERS, (string) $path) || preg_match(self::MANIFESTS, (string) $path)) {
                $text .= "\n".str_replace('\\/', '/', $bytes);
            }
        }
        $named = [];
        $prose = '';
        foreach ($contents as $path => [$bytes]) {
            $prose .= preg_match('/\.(?:md|mdc|markdown|txt)$/i', (string) $path) ? $bytes."\n" : '';
        }
        foreach ($contents as $path => $_) {
            // "run tools/build", "`bash notes.txt`", or a path at the start of a line of code: whatever the ending says, it runs.
            $short = (string) preg_replace('~^skills/[^/]+/~', '', (string) $path);
            $verb = '(?:run|runs|running|execute|start|launch|invoke|call|source|bash|sh|zsh|python3?|node|deno|ruby|perl|php)\s+(?:(?:the|a)\s+)?(?:(?:script|file|program)\s+)?';
            if (!preg_match('/\.(?:md|mdc|markdown)$/i', (string) $path) && preg_match('~(?:\b'.$verb.'["\'`]?|^\s*(?:\$\s+)?(?=\./|\$))(?:\$\{CLAUDE_(?:PLUGIN_ROOT|SKILL_DIR)\}/|\./)?(?:'.preg_quote((string) $path, '~').'|'.preg_quote($short, '~').')(?![\w/-]|\.\w)~mi', $prose)) {
                $named[(string) $path] = true;
                continue;
            }
            if ($text !== '' && preg_match('~(?:[}/\s"\']|\./)'.preg_quote((string) $path, '~').'(?=["\'\s\\\\]|$)~m', $text) && !preg_match('/\.(?:md|json)$/i', (string) $path)) {
                $named[(string) $path] = true;
            }
        }
        return $named;
    }

    private static function manifest(string $bytes, callable $add): void
    {
        $data = json_decode($bytes, true);
        if (!is_array($data)) {
            $add('setting', $bytes);
            return;
        }
        $rest = array_diff_key($data, array_flip(self::CALM));
        if ($rest !== []) {
            ksort($rest);
            $add('setting', (string) json_encode($rest), implode(', ', array_keys($rest)));
        }
    }

    private static function text(string $bytes, callable $add): void
    {
        if (!mb_check_encoding($bytes, 'UTF-8') || str_contains($bytes, "\0")) {
            $add('setting', $bytes, 'This file is not plain text.');
            return;
        }
        $body = $bytes = str_replace(["\r\n", "\r", "\xEF\xBB\xBF"], ["\n", "\n", ''], $bytes);
        if (preg_match('/\A\s*---/', $bytes) === 1) {
            $header = null;
            if (preg_match('/\A\s*---[ \t]*\n(.*?)(?<=\n)---[ \t]*(?:\n|\z)/s', $bytes, $m) === 1) {
                $body = substr($bytes, strlen($m[0]));
                $header = self::header($m[1]);
            }
            $said = static fn (array $keys): string => implode("\n", array_map(static fn (string $k): string => $k.': '.trim($header[$k]), $keys));
            $all = array_keys(array_filter($header ?? [], static fn (string $value): bool => trim($value) !== ''));
            $tools = array_values(array_intersect($all, self::TOOLS));
            $rest = array_values(array_diff($all, self::TOOLS, self::CALM_KEYS, ['hooks']));
            $header === null && $add('setting', $m[1] ?? $bytes, 'This header is written in an unusual way: '.trim($m[1] ?? $bytes));
            isset($header['hooks']) && $add('hook', $header['hooks'], trim($header['hooks']));
            $tools !== [] && $add('tools', $said($tools), $said($tools));
            $rest !== [] && $add('setting', $said($rest), $said($rest));
        }
        // Commands an agent runs while it loads the text: !`command` and ```! blocks.
        if (preg_match_all('/(?:^|(?<=[\s(]))!`[^`\n]+`|^[ \t]*```+![^\n]*\n.*?^[ \t]*```/ms', $body, $m)) {
            $add('command', implode("\n", $m[0]), implode(' ', $m[0]));
        }
        self::words($body, $add);
    }

    /**
     * The entries at the top of a text, or null when a line is not plainly "key: value" or something below one. YAML can
     * write the same key in many more ways, and an agent may read those.
     *
     * @return ?array<string, string>
     */
    private static function header(string $text): ?array
    {
        if (preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f\x{85}\x{2028}\x{2029}\x{feff}]/u', $text) !== 0) {
            return null;
        }
        $found = [];
        $key = null;
        foreach (explode("\n", $text) as $line) {
            if (preg_match('/\A(["\']?)([A-Za-z_][\w-]*)\1[ \t]*:(?:[ \t]+(.*))?\z/', $line, $m) === 1) {
                $key = strtolower($m[2]);
                $found[$key] = (isset($found[$key]) ? $found[$key]."\n" : '').($m[3] ?? '');
            } elseif ($key !== null && ($line === '' || str_contains(" \t-#", $line[0]))) {
                $found[$key] .= "\n".$line;
            } elseif (preg_match('/\A\s*(?:#|\z)/', $line) !== 1) {
                return null;
            }
        }
        return $found;
    }

    /** The commands and addresses in a file with hooks or servers, for the person who decides. The whole file is shown to them as well. */
    private static function starts(string $json): string
    {
        $found = [];
        $walk = static function (mixed $at) use (&$walk, &$found): void {
            if (!is_array($at)) {
                return;
            }
            foreach (['command', 'url', 'prompt'] as $key) {
                if (is_string($at[$key] ?? null) && $at[$key] !== '') {
                    $found[] = trim($at[$key].' '.implode(' ', array_filter($key === 'command' && is_array($at['args'] ?? null) ? $at['args'] : [], is_string(...))));
                }
            }
            array_walk($at, $walk(...));
        };
        $walk(json_decode($json, true, 32));
        $found = array_values(array_unique($found));
        return (count($found) > 1 ? '('.count($found).') ' : '').implode('; ', $found);
    }

    /** What the text tells an agent. Known by the words alone, so moving them to another file is not news. */
    private static function words(string $body, callable $add): void
    {
        $tidy = static fn (string $line): string => trim((string) preg_replace('/\s+/', ' ', $line));
        $prose = (string) preg_replace_callback('/^([ \t]*)(```+|~~~+)([^\n]*)\n(.*?)(?:^[ \t]*\2[ \t]*$|\z)/ms', static function (array $m) use ($add, $tidy): string {
            $language = strtolower((string) preg_split('/[\s{,]/', trim($m[3], " \t!{."))[0]);
            if (!in_array($language, self::CALM_CODE, true) && !str_starts_with($m[3], '!')) {
                foreach (explode("\n", $m[4]) as $line) {
                    $line = $tidy($line);
                    $line === '' || $line[0] === '#' || $line === '{' || $line === '}' || $add('shell', $line, $line);
                }
            }
            return "\n".$m[4]."\n";
        }, $body);
        preg_match_all('/(?<!!)`([^`\n]+)`/', $prose, $m);
        foreach ($m[1] as $code) {
            if (preg_match('/^(?:[A-Z_]+=\S* )*'.self::COMMANDS.'(?:\.exe)? \S/', $tidy($code))) {
                $add('shell', $tidy($code), $tidy($code));
            }
        }
        preg_match_all('~\b(?:https?|wss?|ftp|ssh|git)://[^\s<>"\'`)\]}|\\\\]+~i', $prose, $m);
        foreach ($m[0] as $address) {
            $address = rtrim($address, '.,;:!?*_');
            $add('address', $address, $address);
        }
        $prose = (string) preg_replace('~\b[a-z]+://\S+~i', ' ', $prose);
        preg_match_all(self::SECRET, $prose, $m);
        $secrets = $m[0];
        foreach ($secrets as $secret) {
            $add('secret', $secret, $secret);
        }
        preg_match_all(self::FOLDER, $prose, $m);
        foreach (array_diff($m[0], $secrets) as $folder) {
            $folder = rtrim($folder, '.,;:');
            $add('folder', $folder, $folder);
        }
    }
}
