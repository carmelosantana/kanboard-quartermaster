<?php

namespace Kanboard\Plugin\Quartermaster\Model;

use RuntimeException;

/**
 * What in a package can run or widen what an agent may do, and what its text tells an agent to run, fetch or open. A
 * version that brings something new here asks people again, also when they let the package update by itself. An edit to
 * a program counts as something new. Everything is only read. When in doubt, it is on the list: a kind of file, a header
 * or a text that is not plainly harmless counts as something that can run.
 *
 * A command can choose the file it starts while it runs, so no list of names is ever whole. That is why every other
 * file of a package counts as well, once something in it can run. Only the texts an agent reads stay words, and also
 * they count when something that starts by itself is not a plain line that says which files it takes.
 */
final class Risks
{
    /** Kinds that run or give access. The rest are words: they still ask, but a person may accept them from anywhere. */
    public const RUNNING = ['program', 'hook', 'server', 'tools', 'command', 'setting', 'file'];
    public const WORDS = ['shell', 'address', 'secret', 'folder'];
    /** More than this is not looked at piece by piece. Then all of it counts, so that a small file cannot fill the memory. */
    private const MOST = 5000;
    private const MOST_MATCHES = 50_000;
    private const HEADER_MAX = 65_536;
    /** Bytes of settings, in all files together, that are searched for what they start. */
    private const STARTS_MAX = 1_000_000;

    private const PROGRAMS = '/\.(?:sh|bash|zsh|fish|ksh|command|py|pyw|rb|pl|pm|php|phar|js|mjs|cjs|jsx|ts|mts|cts|tsx|lua|tcl|r|jl|go|rs|java|kts?|swift|applescript|scpt|ps1|psm1|bat|cmd|vbs|wsf|exe|dll|so|dylib|bin|app|msi|deb|rpm|jar|war|class|wasm|node|whl|egg|gem|crx|vsix|mcpb|dxt|zip|tar|t?gz|tgz|bz2|xz|zst|7z|rar|make|mk|gradle|awk|sql)$|(?:^|\/)(?:makefile|dockerfile|justfile|rakefile|procfile)$/i';
    /** Words, pictures, sounds and fonts. Every other kind of file can run, or be read by something that runs. */
    private const CALM_FILES = '/\.(?:md|markdown|mdc|txt|rst|adoc|html?|css|svg|png|jpe?g|gif|webp|avif|ico|bmp|pdf|csv|tsv|woff2?|ttf|otf|mp3|wav|ogg|flac|m4a|mp4|webm|diff|patch|tex|bib|docx|xlsx|pptx|epub)$|(?:^|\/)\.(?:gitignore|gitattributes|gitkeep|editorconfig)$/i';
    /** Data. It is calm in a folder for data, where no agent looks for settings of its own. */
    private const DATA = '/\.(?:json|jsonc|json5|jsonl|ndjson|ya?ml|toml|xml|ini)$/i';
    private const DATA_FOLDERS = '/^(?!(?:.*\/)?\.)(?:.*\/)?(?:assets|references|examples|evals|data|schemas?|templates|fixtures|resources)\//i';
    /** What a package manager, a build or a container reads and runs. */
    private const BUILDS = '/(?:^|\/)(?:(?:package|package-lock|npm-shrinkwrap|composer|deno|pnpm-workspace|pnpm-lock|docker-compose|compose|pyproject|cargo|bunfig)(?:\.[\w-]+)?\.(?:jsonc?|ya?ml|toml)|(?:[\w.]+-)?(?:requirements|constraints)[\w.-]*\.txt|cmakelists\.txt)$/i';
    private const TEXTS = '/\.(?:md|mdc|markdown|txt|toml|rst|adoc)$/i';
    /** Files without an ending that are words. Any other file without one can be a program, so it counts as one. */
    private const PLAIN = '/(?:^|\/)(?:licen[cs]e(?:-[\w.]+)?|copying|notice|readme|upstream|changelog|changes|version|authors|contributors|codeowners|todo)$/i';
    /** What an agent reads. In every other text it only finds what one of these sends it to. */
    private const READ = '/\.(?:md|mdc|markdown)$/i';
    /** Agents read hooks and permissions from files with these names. */
    private const SETTINGS = '/(?:^|\/)settings(?:\.local)?\.json$|^(?:\.[a-z]+\/)?config\.(?:json|toml)$/i';
    private const FOLDERS = '/(?:^|\/)(?:bin|scripts|hooks|monitors)\/(?!.*\.(?:md|markdown|txt|png|jpe?g|webp|gif|svg)$)/i';
    /** The first bytes of scripts and of programs for Linux, Windows and macOS. */
    private const MAGIC = '/\A(?:#!|\x7fELF|MZ|\xcf\xfa\xed\xfe|\xce\xfa\xed\xfe|\xca\xfe\xba\xbe|\xfe\xed\xfa)/';
    private const HOOKS = '/(?:^|\/)(?:hooks|monitors)(?:\/[^\/]+)?\.json$/i';
    private const SERVERS = '/(?:^|[\/._-])(?:mcp|lsp|mcp_config)\.json$/i';
    private const MANIFESTS = '/(?:^|\/)(?:\.[a-z]+-plugin\/[^\/]+|plugin|gemini-extension)\.json$/i';
    /** Manifest entries that only name or describe. */
    private const CALM = ['$schema', 'name', 'displayName', 'version', 'description', 'author', 'homepage', 'repository', 'license', 'keywords', 'category', 'tags', 'icon', 'skills', 'interface'];
    /** Manifest entries that name folders with texts for the agent. */
    private const LISTS = ['agents', 'commands', 'outputStyles'];
    /** Entries of a file with hooks or servers that start nothing. */
    private const SAID = ['$schema', 'name', 'title', 'type', 'matcher', 'description', 'statusMessage'];
    /** Where an agent says a folder is. */
    private const ROOTS = 'CLAUDE_PLUGIN_ROOT|PLUGIN_ROOT|extensionPath|CLAUDE_PROJECT_DIR|HOME';
    private const STARTERS = '(?:\.|source|eval|exec|(?:ba|z|da|k|fi)?sh|python3?|node|deno|bun|ruby|perl|php|make|xargs|parallel|chmod|osascript|pwsh|powershell)';
    /** Code blocks in these are lines for a shell. In any other language they are a program. */
    private const SHELLS = ['', 'sh', 'bash', 'zsh', 'shell', 'console', 'terminal', 'shell-session', 'fish', 'dotenv', 'env'];
    private const TOOLS = ['allowed-tools', 'allowed_tools', 'allowedtools', 'tools', 'permissionmode', 'permission-mode', 'permissions', 'mcpservers', 'mcp-servers', 'mcp_servers'];
    /** Entries of a header that only name, describe or sort. */
    private const CALM_KEYS = ['name', 'title', 'description', 'version', 'author', 'authors', 'license', 'licence', 'homepage', 'repository', 'metadata', 'category', 'tags', 'keywords', 'compatibility', 'icon', 'color', 'model', 'effort',
        'argument-hint', 'when_to_use', 'when-to-use', 'user-invocable', 'disable-model-invocation', 'paths', 'globs', 'alwaysapply'];
    /** Code blocks in these languages are data or prose. */
    private const CALM_CODE = ['json', 'jsonc', 'json5', 'yaml', 'yml', 'toml', 'md', 'markdown', 'text', 'txt', 'html', 'css', 'diff', 'csv', 'tsv', 'xml', 'ini', 'mermaid', 'svg', 'tree', 'log', 'output'];
    private const COMMANDS = '(?:sudo|curl|wget|npm|npx|pnpm|yarn|bunx?|pip3?|pipx|uvx?|cargo|go|gem|brew|apt|apt-get|dnf|git|gh|ssh|scp|rsync|rm|mv|cp|chmod|chown|ln|dd|kill|pkill|docker|podman|kubectl|systemctl|launchctl|crontab|node|deno|python3?|perl|ruby|php|bash|sh|zsh|eval|source|export|osascript|powershell|pwsh|nc|openssl|base64|mkfs|make|claude|codex|agy|grok|muse|opencode|pi)';
    private const SECRET = '~(?<![\w/.])(?:[\w./\~$-]{0,200}/)?(?:\.env(?:\.[\w-]+)?|\.netrc|\.npmrc|\.pypirc|\.git-credentials|\.ssh(?:/[\w.*-]+)?|\.aws(?:/[\w.*-]+)?|\.gnupg(?:/[\w.*-]+)?|\.kube(?:/[\w.*-]+)?|id_(?:rsa|dsa|ecdsa|ed25519)(?:\.\w+)?|(?:auth|credentials?|secrets?|tokens?|cookies)\.(?:json|ya?ml|toml|txt|sqlite|db)|[\w-]{1,100}\.(?:pem|p12|pfx|kdbx|keychain(?:-db)?))(?![\w])~i';
    private const FOLDER = '~(?<![\w./:>\-}])(?:\~/|\$\{?HOME\}?/|(?:\.\./)+|/(?:home|Users|etc|var|usr|opt|root|tmp|private|Library|Applications|mnt|srv|dev|proc|sys|boot|bin|sbin)/)[\w.@/+*-]*~';

    /**
     * @param array<string, array{string, bool}> $contents path => [bytes, executable]
     * @return list<array{key: string, kind: string, path: string, what: string}>
     */
    public static function of(array $contents): array
    {
        $found = $whole = [];
        // Something that starts by itself takes files it does not name; a text tells an agent to start such files.
        $any = $opens = false;
        $left = self::STARTS_MAX;
        $open = static function (string $bytes) use (&$left): bool {
            $left -= strlen($bytes);
            return $left < 0 || !self::says($bytes);
        };
        try {
            $named = self::named($contents);
        } catch (RuntimeException) {
            $named = $contents; // then any of them may be
        }
        foreach ($contents as $path => [$bytes, $executable]) {
            $path = (string) $path;
            // Where a program lies counts: another place can mean another moment to run it.
            $add = static function (string $kind, string $what, string $shown = '', bool $open = false) use (&$found, &$whole, &$any, &$opens, $path, $bytes): void {
                $words = in_array($kind, self::WORDS, true);
                $words ? $opens = $opens || $open : $any = $any || $open;
                $whole[$path] = ($whole[$path] ?? false) || (!$words && strlen($what) >= strlen($bytes));
                $key = $kind.':'.($words ? '' : $path).':'.substr(hash('sha256', $what), 0, 32);
                if ($words && !isset($found[$key]) && count($found) >= self::MOST) {
                    throw new RuntimeException('There is too much in it to name.');
                }
                $found[$key] ??= ['key' => $key, 'kind' => $kind, 'path' => $path, 'what' => mb_strimwidth(mb_scrub(substr($shown, 0, 2000), 'UTF-8'), 0, 200, '…')];
            };
            if (preg_match(self::HOOKS, $path)) {
                $add('hook', $bytes, self::starts($bytes), $open($bytes));
            } elseif (preg_match(self::SERVERS, $path)) {
                $add('server', $bytes, self::starts($bytes), $open($bytes));
            } elseif (preg_match(self::MANIFESTS, $path)) {
                self::manifest($bytes, $add);
            } elseif (preg_match(self::SETTINGS, $path)) {
                $add(isset(Shape::json($bytes)['hooks']) ? 'hook' : 'setting', $bytes, self::starts($bytes), $open($bytes));
            } elseif (preg_match(self::BUILDS, $path) || $executable || preg_match(self::PROGRAMS, $path) || preg_match(self::FOLDERS, $path) || preg_match(self::MAGIC, $bytes)) {
                $add('program', ($executable ? 'x' : '-').$bytes);
            } elseif (isset($named[$path]) || ($bytes !== '' && !self::calm($path, $bytes))) {
                preg_match(self::DATA, $path) ? $add('setting', $bytes, '', $open($bytes)) : $add('program', '-'.$bytes);
            }
            if (preg_match(self::TEXTS, $path)) {
                try {
                    self::text($path, $bytes, $add);
                } catch (RuntimeException) {
                    $add('setting', $bytes, 'This text could not be searched, so all of it counts.', true);
                }
            }
        }
        if ($any || $opens || self::running(array_values($found)) !== []) {
            foreach ($contents as $path => [$bytes]) {
                $path = (string) $path;
                if (!($whole[$path] ?? false) && ($any || !preg_match(self::READ, $path) && !preg_match(self::PLAIN, $path) && !preg_match(self::MANIFESTS, $path))) {
                    $key = 'file:'.$path.':'.substr(hash('sha256', $bytes), 0, 32);
                    $found[$key] = ['key' => $key, 'kind' => 'file', 'path' => $path, 'what' => ''];
                }
            }
        }
        ksort($found, SORT_STRING);
        return array_values($found);
    }

    private static function calm(string $path, string $bytes): bool
    {
        if (preg_match('/(?:^|\/)agents\/openai\.ya?ml$/i', $path)) {
            // Codex reads the name of a skill here, and also servers it should start.
            $keys = self::header($bytes);
            return $keys !== null && array_diff(array_keys($keys), ['interface', 'policy']) === [];
        }
        return preg_match(self::CALM_FILES, $path) === 1 || preg_match(self::PLAIN, $path) === 1 || (preg_match(self::DATA, $path) === 1 && preg_match(self::DATA_FOLDERS, $path) === 1);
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

    /** The same without the files that count only because of them. This is what a person reads as "can run". */
    public static function programs(array $risks): array
    {
        return array_values(array_filter(self::running($risks), static fn (array $risk): bool => $risk['kind'] !== 'file'));
    }

    /**
     * Files that a hook, a server, a setting or a manifest names, or that the text tells an agent to run. Each text is read
     * once, whatever the number of files. A file counts when its path, the end of it or only its name is there, because a
     * command can change the folder first.
     *
     * @return array<string, true>
     */
    private static function named(array $contents): array
    {
        $starts = $lists = $says = '';
        $size = 0;
        foreach ($contents as $path => [$bytes]) {
            $path = (string) $path;
            if (preg_match(self::HOOKS, $path) || preg_match(self::SERVERS, $path) || preg_match(self::SETTINGS, $path) || preg_match(self::MANIFESTS, $path)) {
                if (($size += strlen($bytes)) > self::STARTS_MAX) {
                    throw new RuntimeException('There is too much to start.');
                }
                $data = Shape::json($bytes);
                if ($data === null) {
                    $starts .= "\n".str_replace('\\/', '/', $bytes);
                } else {
                    if (preg_match(self::MANIFESTS, $path)) {
                        $lists .= "\n".implode("\n", self::strings(array_intersect_key($data, array_flip(self::LISTS))));
                        $data = array_diff_key($data, array_flip([...self::CALM, ...self::LISTS]));
                    }
                    $starts .= "\n".implode("\n", self::strings($data));
                }
            }
            $says .= preg_match('/\.(?:md|mdc|markdown|txt)$/i', $path) ? $bytes."\n" : '';
        }
        $starts = strtolower(self::tidyPaths($starts));
        $lists = strtolower(self::tidyPaths($lists));
        $says = strtolower($says);
        $piece = '~[^\s"\'`=:;|&<>(),]+~';
        $word = '["\'`]?([^\s"\'`;|&<>()]+)';
        $started = self::all($piece, $starts);
        // What a shell or an interpreter starts is a program, also a text: "bash notes.md".
        $shell = self::lasts([...$started, ...self::all('~(?:(?<![\w.])\.|\b(?:source|bash|sh|zsh|python3?|node|deno|ruby|perl|php))\s+(?:-\w+\s+)*'.$word.'~', $says, 1)]);
        // Of anything else than a text it is enough that the words say "run", or that a line of code begins with it.
        $run = $shell + self::lasts([...self::all('~\b(?:run|runs|running|execute|start|launch|invoke|call)\s+(?:(?:the|a)\s+)?(?:(?:script|file|program)\s+)?'.$word.'~', $says, 1), ...self::all('~^[ \t]*(?:\$[ \t]+)?((?:\./|\$)[^\s"\'`;|&<>()]+)~m', $says, 1)]);
        $folders = self::ends(array_filter([...$started, ...self::all($piece, $lists)], static fn (string $p): bool => str_contains($p, '/')));
        $startedFolders = self::lasts($started);
        $odd = array_filter(array_map(strval(...), array_keys($contents)), static fn (string $path): bool => preg_match('~[\s"\'`=:;|&<>(),$]~', $path) === 1);
        if (count($odd) * strlen($says) > 200_000_000) {
            throw new RuntimeException('There are too many unusual names to look for.');
        }
        $odd = array_fill_keys($odd, true);
        $named = [];
        foreach ($contents as $path => $_) {
            $path = (string) $path;
            $words = preg_match(self::READ, $path) === 1;
            $name = strtolower(basename($path));
            // A name with a space or a quote in it is not found as one word.
            $in = isset($odd[$path]) && (str_contains($starts, $name) || (!$words && str_contains($says, $name)));
            // Texts in a folder that a manifest names stay words. In a folder that something starts with, they do not.
            for ($up = dirname($path); $up !== '.' && !$in; $up = dirname($up)) {
                $in = $words ? isset($startedFolders[strtolower(basename($up))]) : isset($folders[strtolower($up)]);
            }
            if ($in || isset(($words ? $shell : $run)[$name])) {
                $named[$path] = true;
            }
        }
        return $named;
    }

    /** The last part of each path, so the name of a file or a folder. @return array<string, true> */
    private static function lasts(array $paths): array
    {
        $lasts = [];
        foreach ($paths as $path) {
            $lasts[basename(rtrim($path, '/.'))] = true;
        }
        return $lasts;
    }

    /** Every text in it, whatever it stands under. @return list<string> */
    private static function strings(array $data): array
    {
        $strings = [];
        array_walk_recursive($data, static function (mixed $value) use (&$strings): void { is_string($value) && $strings[] = $value; });
        return $strings;
    }

    /** Does every line in these settings plainly say what it starts? When not, any file of the package may be meant. */
    private static function says(string|array $settings): bool
    {
        $data = is_array($settings) ? $settings : Shape::json($settings);
        if ($data === null) {
            return false;
        }
        foreach ($data as $key => $value) {
            $given = in_array(strtolower((string) $key), ['env', 'headers', 'http_headers'], true) && is_array($value);
            if (is_array($value) && !self::says($given ? array_filter($value, static fn (mixed $v): bool => !is_string($v) || preg_match('~\A(?:[A-Za-z]+ )?\$\{\w+\}\z~', $v) !== 1) : $value)) {
                return false;
            }
            if (is_string($value) && !in_array($key, self::SAID, true) && !self::plain($value)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Is this a line of plain words? Then the files it takes are the ones it names. Anything a shell reads in its own way,
     * such as a star, a quote in the middle, a variable or a second command, is not plain. Neither is a folder as a whole.
     */
    private static function plain(string $line, string $roots = self::ROOTS): bool
    {
        $word = '(?:\$(?:\{(?:'.$roots.')\}|(?:'.$roots.'))/)?[\w@%+=:,./-]*[\w@%+=:,-]/?';
        return preg_match('~\A\s*+(?:(?:"'.$word.'"|'.$word.')(?:\s++|\z))*+\z~', $line) === 1 || preg_match('~\A(?:https?|wss?)://[^\s"\'`\\\\<>]++\z~', $line) === 1;
    }

    /** Does this line of a text start something without plainly saying what? */
    private static function opens(string $line): bool
    {
        return !self::plain($line, '\w+') && preg_match('~(?:^|[\s;|&(\["\'`])'.self::STARTERS.'(?![\w.=-])|(?:^|[;|&(]|\b(?:do|then|else|sudo|nohup|time)\b)\s*["\']?\$[\w{(]~', $line) !== 0;
    }

    /** Every end of these paths that begins behind a slash: a/b/c, b/c and c. @return array<string, true> */
    private static function ends(array $paths): array
    {
        $ends = [];
        foreach (array_unique($paths) as $path) {
            $path = rtrim($path, '/.');
            for ($at = 0, $n = 0; $n < 20 && $path !== ''; $n++) {
                $ends[substr($path, $at)] = true;
                $next = strpos($path, '/', $at);
                if ($next === false) {
                    break;
                }
                $at = $next + 1;
            }
        }
        return $ends;
    }

    /** One spelling for a path: without "./", "//" and "x/../". */
    private static function tidyPaths(string $text): string
    {
        for ($before = null, $n = 0; $text !== $before; $n++) {
            $before = $text;
            $text = preg_replace(['~(?<=/)(?:\./|/+)~', '~(?<![^/\s"\'=])(?!\.\.?/)[^/\s"\'=]+/\.\./~'], '', $text) ?? throw new RuntimeException('A path could not be read.');
            if ($n > 50) {
                throw new RuntimeException('A path goes up and down too often.');
            }
        }
        return $text;
    }

    private static function manifest(string $bytes, callable $add): void
    {
        $data = Shape::json($bytes);
        if ($data === null) {
            $add('setting', $bytes, '', true);
            return;
        }
        $rest = array_diff_key($data, array_flip(self::CALM));
        if ($rest !== []) {
            ksort($rest);
            $add('setting', (string) json_encode($rest), implode(', ', array_keys($rest)), !self::says(array_diff_key($rest, array_flip(self::LISTS))));
        }
    }

    private static function text(string $path, string $bytes, callable $add): void
    {
        if (!mb_check_encoding($bytes, 'UTF-8') || str_contains($bytes, "\0")) {
            $add('setting', $bytes, 'This file is not plain text.', true);
            return;
        }
        $body = $bytes = str_replace(["\r\n", "\r", "\xEF\xBB\xBF"], ["\n", "\n", ''], $bytes);
        if (preg_match('/\A\s*---/', $bytes) !== 0) {
            $header = null;
            if (preg_match('/\A\s*---[ \t]*\n(.*?)(?<=\n)---[ \t]*(?:\n|\z)/s', $bytes, $m) === 1) {
                $body = substr($bytes, strlen($m[0]));
                $header = self::header($m[1]);
            }
            $said = static fn (array $keys): string => implode("\n", array_map(static fn (string $k): string => $k.': '.trim($header[$k]), $keys));
            $all = array_keys(array_filter($header ?? [], static fn (string $value): bool => trim($value) !== ''));
            $tools = array_values(array_intersect($all, self::TOOLS));
            $rest = array_values(array_diff($all, self::TOOLS, self::CALM_KEYS, ['hooks']));
            $header === null && $add('setting', $m[1] ?? $bytes, 'This header is written in an unusual way: '.trim(substr($m[1] ?? $bytes, 0, 2000)), true);
            isset($header['hooks']) && $add('hook', $header['hooks'], trim($header['hooks']), true);
            $tools !== [] && $add('tools', $said($tools), $said($tools));
            $rest !== [] && $add('setting', $said($rest), $said($rest), true);
        }
        $loads = self::loading($path, $bytes);
        $loads !== [] && $add('command', implode("\n", $loads), implode(' ', array_slice($loads, 0, 20)), array_filter($loads, static fn (string $l): bool => !self::plain(trim($l, "!`~{} \t\n"))) !== []);
        self::words($body, $add);
    }

    /**
     * Commands an agent runs while it loads the text: !`command` and ```! blocks, and !{command} in a command file of
     * Antigravity. Each agent reads them a little differently, so this takes more than any of them: from the mark to where
     * it closes, or to the end of the text. In words, "`format!`" is no command.
     *
     * @return list<string>
     */
    private static function loading(string $path, string $bytes): array
    {
        $found = [];
        $anywhere = preg_match('~(?:^|/)commands/~i', $path) === 1;
        $marks = '/(?:(?:\G|(?<!`))`{3,}+|(?:\G|(?<!\~))\~{3,}+)[ \t]*+!|'.($anywhere ? '' : '(?<!\w)').'!`+'.(str_ends_with(strtolower($path), '.toml') ? '|!\{' : '').'/';
        for ($from = 0; ($hit = preg_match($marks, $bytes, $m, PREG_OFFSET_CAPTURE, $from)) === 1; $from = $end) {
            [$mark, $at] = $m[0];
            $close = $mark[0] !== '!' ? str_repeat($mark[0], 3) : ($mark === '!{' ? "\n" : '`');
            $end = strpos($bytes, $close, $at + strlen($mark));
            $end = $end === false ? strlen($bytes) : $end + strlen($close);
            $found[] = substr($bytes, $at, $end - $at);
            if (count($found) > self::MOST) {
                throw new RuntimeException('There is too much in it to name.');
            }
        }
        if ($hit === false) {
            throw new RuntimeException('The search gave up: '.preg_last_error_msg());
        }
        return $found;
    }

    /** Every different match, one at a time to spare the memory. A search that gives up is not the same as one that finds nothing. @return list<string> */
    private static function all(string $pattern, string $text, int $group = 0): array
    {
        $found = [];
        $done = preg_replace_callback($pattern, static function (array $m) use (&$found, $group): string {
            $found[$m[$group]] = true;
            return count($found) > self::MOST_MATCHES ? throw new RuntimeException('There is too much in it to name.') : '';
        }, $text);
        return $done === null ? throw new RuntimeException('The search gave up: '.preg_last_error_msg()) : array_map(strval(...), array_keys($found));
    }

    private static function replaced(string $pattern, string $by, string $text): string
    {
        return preg_replace($pattern, $by, $text) ?? throw new RuntimeException('The search gave up: '.preg_last_error_msg());
    }

    /**
     * The entries at the top of a text, or null when a line is not plainly "key: value" or something below one. YAML can
     * write the same key in many more ways, and an agent may read those.
     *
     * @return ?array<string, string>
     */
    private static function header(string $text): ?array
    {
        if (strlen($text) > self::HEADER_MAX || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f\x{85}\x{2028}\x{2029}\x{feff}]/u', $text) !== 0) {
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
        $walk(Shape::json($json));
        $found = array_values(array_unique($found));
        return (count($found) > 1 ? '('.count($found).') ' : '').implode('; ', $found);
    }

    /** What the text tells an agent. Known by the words alone, so moving them to another file is not news. */
    private static function words(string $body, callable $add): void
    {
        $tidy = static fn (string $line): string => trim(self::replaced('/\s+/', ' ', $line));
        $prose = preg_replace_callback('/^([ \t]*+)(```++|~~~++)([^\n]*+)\n(.*?)(?:^[ \t]*\2[ \t]*$|\z)/ms', static function (array $m) use ($add, $tidy): string {
            $language = strtolower((string) preg_split('/[\s{,]/', trim($m[3], " \t!{."))[0]);
            if (!in_array($language, self::CALM_CODE, true) && !str_starts_with($m[3], '!')) {
                for ($at = 0, $length = strlen($m[4]); $at < $length; $at = $end + 1) {
                    $end = strpos($m[4], "\n", $at);
                    $end = $end === false ? $length : $end;
                    $line = $tidy(substr($m[4], $at, $end - $at));
                    $line === '' || $line[0] === '#' || $line === '{' || $line === '}' || $add('shell', $line, $line, self::opens($line) || (!in_array($language, self::SHELLS, true) && !self::plain($line, '\w+')));
                }
            }
            return "\n".$m[4]."\n";
        }, $body) ?? throw new RuntimeException('The search gave up: '.preg_last_error_msg());
        foreach (self::all('/(?<!!)`([^`\n]+)`/', $prose, 1) as $code) {
            if (preg_match('/^(?:[A-Z_]+=\S* )*'.self::COMMANDS.'(?:\.exe)? \S/', $tidy($code)) !== 0) {
                $add('shell', $tidy($code), $tidy($code), self::opens($tidy($code)));
            }
        }
        foreach (self::all('~\b(?:https?|wss?|ftp|ssh|git)://[^\s<>"\'`)\]}|\\\\]+~i', $prose) as $address) {
            $address = rtrim($address, '.,;:!?*_');
            $add('address', $address, $address);
        }
        $prose = self::replaced('~\b[a-z]+://\S+~i', ' ', $prose);
        $secrets = self::all(self::SECRET, $prose);
        foreach ($secrets as $secret) {
            $add('secret', $secret, $secret);
        }
        foreach (array_diff(self::all(self::FOLDER, $prose), $secrets) as $folder) {
            $folder = rtrim($folder, '.,;:');
            $add('folder', $folder, $folder);
        }
    }
}
