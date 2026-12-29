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
 * file of a package counts as well, once something in it can run or a text gives a command. Only the texts an agent
 * reads stay words. When something starts by itself, they stay words only if it has one of the few shapes that say which
 * file starts: see shaped(). Nothing here tries to find out what any other line would do.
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
    /** Manifest entries that name texts for the agent, or folders with them. */
    private const LISTS = ['agents', 'commands', 'outputStyles', 'contextFileName'];
    /** Entries of a file with hooks or servers that start nothing. */
    private const SAID = ['$schema', 'name', 'title', 'type', 'transport', 'matcher', 'if', 'description', 'statusMessage'];
    private const ADDRESSES = ['url', 'serverUrl', 'httpUrl'];
    /** Where an agent says the package is, and other folders it knows. */
    private const HERE = 'CLAUDE_PLUGIN_ROOT|PLUGIN_ROOT|extensionPath';
    private const WORD = '(?:\$(?:\{(?:'.self::HERE.'|CLAUDE_PROJECT_DIR|HOME)\}|(?:'.self::HERE.'|CLAUDE_PROJECT_DIR|HOME))/)?[\w@%+=:,./-]*[\w@%+=:,-]/?';
    /** Programs that run the file that is named behind them. */
    private const READERS = ['sh', 'bash', 'zsh', 'dash', 'ksh', 'node', 'bun', 'python', 'python3', 'ruby', 'perl', 'php'];
    /** Programs that start no file of a package unless it is named. What they fetch is another matter, for the person who decides. */
    private const OTHERS = ['npx', 'bunx', 'uvx', 'pipx', 'git', 'gh', 'ls', 'cat', 'head', 'tail', 'wc', 'pwd', 'date', 'echo', 'which', 'jq'];
    private const TOOLS = ['allowed-tools', 'allowed_tools', 'allowedtools', 'tools', 'permissionmode', 'permission-mode', 'permissions'];
    /** Entries of a header that start something by themselves. */
    private const HEADER_SERVERS = ['mcpservers', 'mcp-servers', 'mcp_servers'];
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
        // Something that starts by itself may take any file; a text gives a command.
        $any = $told = false;
        $left = self::STARTS_MAX;
        $open = static function (string $bytes) use (&$left, $contents): bool {
            $left -= strlen($bytes);
            return $left < 0 || !self::settled(Shape::json($bytes), $contents, $left);
        };
        try {
            $named = self::named($contents);
        } catch (RuntimeException) {
            $named = $contents; // then any of them may be
        }
        foreach ($contents as $path => [$bytes, $executable]) {
            $path = (string) $path;
            // Where a program lies counts: another place can mean another moment to run it.
            $add = static function (string $kind, string $what, string $shown = '', bool $open = false) use (&$found, &$whole, &$any, &$told, $path, $bytes): void {
                $words = in_array($kind, self::WORDS, true);
                $any = $any || $open;
                $told = $told || $kind === 'shell';
                // Only what holds every byte of the file speaks for the file. A part of it can be longer than the whole.
                $whole[$path] = ($whole[$path] ?? false) || (!$words && str_ends_with($what, $bytes));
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
                self::manifest($bytes, $contents, $left, $add);
                // To a shell the line that describes a package is a command like any other.
                isset($named[$path]) && $add('program', '-'.$bytes);
            } elseif (preg_match(self::SETTINGS, $path)) {
                $add(isset(Shape::json($bytes)['hooks']) ? 'hook' : 'setting', $bytes, self::starts($bytes), $open($bytes));
            } elseif (preg_match(self::BUILDS, $path) || $executable || preg_match(self::PROGRAMS, $path) || preg_match(self::FOLDERS, $path) || preg_match(self::MAGIC, $bytes)) {
                $add('program', ($executable ? 'x' : '-').$bytes);
            } elseif (isset($named[$path]) || ($bytes !== '' && !self::calm($path, $bytes))) {
                preg_match(self::DATA, $path) ? $add('setting', $bytes, '', $open($bytes)) : $add('program', '-'.$bytes);
            }
            if (preg_match(self::TEXTS, $path)) {
                try {
                    self::text($path, $bytes, $contents, $add);
                } catch (RuntimeException) {
                    $add('setting', $bytes, 'This text could not be searched, so all of it counts.', true);
                }
            }
        }
        if ($any || $told || self::running(array_values($found)) !== []) {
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
     * Files that a hook, a server, a setting, a manifest or a load command names, or that the text tells an agent to run. Each text is read
     * once, whatever the number of files. A file counts when its path, the end of it or only its name is there, because a
     * command can change the folder first.
     *
     * @return array<string, true>
     */
    private static function named(array $contents): array
    {
        $starts = $lists = $says = '';
        $size = 0;
        $settings = [];
        foreach ($contents as $path => [$bytes]) {
            $path = (string) $path;
            if (preg_match(self::HOOKS, $path) || preg_match(self::SERVERS, $path) || preg_match(self::SETTINGS, $path) || preg_match(self::MANIFESTS, $path) || (preg_match(self::DATA, $path) && !self::calm($path, $bytes))) {
                $settings[$path] = true;
            }
            $says .= preg_match('/\.(?:md|mdc|markdown|txt)$/i', $path) ? $bytes."\n" : '';
            $loads = preg_match(self::TEXTS, $path) ? implode("\n", self::loading($path, $bytes)) : '';
            if ($loads !== '') {
                if (($size += strlen($loads)) > self::STARTS_MAX) {
                    throw new RuntimeException('There is too much to start.');
                }
                $starts .= "\n".$loads;
            }
        }
        // Settings can name more files with settings, whatever these are called.
        for ($next = array_map(strval(...), array_keys($settings)); $next !== [];) {
            $path = array_pop($next);
            $bytes = $contents[$path][0];
            if (($size += strlen($bytes)) > self::STARTS_MAX) {
                throw new RuntimeException('There is too much to start.');
            }
            $data = Shape::json($bytes);
            if ($data === null) {
                $starts .= "\n".str_replace('\\/', '/', $bytes);
                continue;
            }
            if (preg_match(self::MANIFESTS, $path)) {
                $lists .= "\n".implode("\n", self::strings(array_intersect_key($data, array_flip(self::LISTS))));
                $data = array_diff_key($data, array_flip([...self::CALM, ...self::LISTS]));
            }
            foreach (self::strings($data) as $string) {
                $starts .= "\n".$string;
                $more = self::here($string);
                if (isset($contents[$more]) && !isset($settings[$more])) {
                    $settings[$more] = true;
                    Shape::json($contents[$more][0]) !== null && $next[] = $more;
                }
            }
        }
        $starts = strtolower(self::tidyPaths($starts));
        $lists = strtolower(self::tidyPaths($lists));
        $says = strtolower($says);
        $piece = '~[^\s"\'`=:;|&<>(),]+~';
        $word = '["\'`]?([^\s"\'`;|&<>()]+)';
        $started = self::all($piece, $starts);
        foreach ($started as $option) {
            // "-fnotes.md" and "@notes.md" name a file too.
            array_push($started, ltrim($option, '-@+%'), preg_replace('~\A-\w[@+%]?~', '', $option));
        }
        // What a shell or an interpreter starts is a program, also a text: "bash notes.md". A dot does the same where a command begins.
        $shell = self::lasts([...$started, ...self::all('~(?:(?:^[ \t>$]*|[;&|(]\s*|(?<![^\s(\[])`)\.|\b(?:source|bash|sh|zsh|python3?|node|deno|ruby|perl|php))\s+(?:-\w+\s+)*'.$word.'~m', $says, 1)]);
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
            $words = preg_match(self::READ, $path) === 1 || preg_match(self::MANIFESTS, $path) === 1;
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

    /**
     * Do these settings say plainly which files they take? Every entry has to be one that is known here, in the one way it
     * is known. An entry or a value nobody here knows is no. When it names a file, that file holds settings too, whatever
     * it is called, and has to say it as plainly.
     *
     * @param int $left bytes that may still be read
     */
    private static function settled(?array $data, array $contents, int &$left, int $deep = 0): bool
    {
        if ($data === null || $deep > 3) {
            return false;
        }
        if (isset($data['command']) || isset($data['args'])) {
            [$line, $more] = [$data['command'] ?? null, $data['args'] ?? []];
            if (!is_array($more) || !array_is_list($more)) {
                return false;
            }
            [$line, $more] = is_array($line) && array_is_list($line) ? ['', [...$line, ...$more]] : [$line, $more];
            if (!is_string($line) || !self::shaped($line, $more, $contents)) {
                return false;
            }
            unset($data['command'], $data['args']);
        }
        foreach ($data as $key => $value) {
            $fine = match (true) {
                !is_string($value) && !is_array($value) => true,
                in_array($key, ['env', 'headers', 'http_headers'], true) => is_array($value) && self::given($value),
                is_array($value) => self::settled($value, $contents, $left, $deep),
                in_array($key, self::SAID, true) => true,
                in_array($key, self::ADDRESSES, true) => preg_match('~\A(?:https?|wss?)://[\w@%+=:,./?&#\~-]+\z~', $value) === 1,
                $key === 'cwd' => preg_match('~\A(?:\./?|\$\{?(?:'.self::HERE.')\}?/?|'.self::WORD.')\z~', $value) === 1,
                default => ($left -= strlen($contents[self::here($value)][0] ?? '')) >= 0 && self::settled(Shape::json($contents[self::here($value)][0] ?? ''), $contents, $left, $deep + 1),
            };
            if (!$fine) {
                return false;
            }
        }
        return true;
    }

    /** Values for a program: plain words, or something the computer of a person has under a name. */
    private static function given(array $values): bool
    {
        return array_filter($values, static fn (mixed $v): bool => is_array($v) || (is_string($v) && $v !== '' && preg_match('~\A(?:'.self::WORD.'|(?:[A-Za-z]+ )?\$\{\w+\})\z~', $v) !== 1)) === [];
    }

    /**
     * Does this command have a shape that says which file starts? There are three: a file of the package that is no text,
     * such a file behind a program that runs it, and a program that takes no file it is not told. Behind them come plain
     * words on the same line. A star, a variable, a quote in the middle or a second command is in none of them.
     */
    private static function shaped(string $line, array $more, array $contents): bool
    {
        if (preg_match('~\A *+(?:(?:"'.self::WORD.'"|'.self::WORD.')(?: ++|\z))*+\z~', $line) !== 1) {
            return false;
        }
        $words = preg_split('~[ "]+~', $line, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($more as $word) {
            if (is_array($word) || preg_match('~\A'.self::WORD.'\z~', (string) $word) !== 1) {
                return false;
            }
            $words[] = (string) $word;
        }
        $first = array_shift($words) ?? '';
        if (in_array($first, self::OTHERS, true)) {
            return true;
        }
        if (in_array($first, self::READERS, true)) {
            do {
                $first = array_shift($words) ?? '';
            } while (preg_match('~\A--?[a-z][a-z-]*\z~i', $first) === 1);
        }
        $first = self::here($first);
        return isset($contents[$first]) && !preg_match(self::READ, $first) && !preg_match(self::PLAIN, $first) && !preg_match(self::MANIFESTS, $first);
    }

    /** The path in the package that a word stands for. */
    private static function here(string $word): string
    {
        return (string) preg_replace('~\A(?:\$\{(?:'.self::HERE.')\}/|\$(?:'.self::HERE.')/|\./)~', '', $word);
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

    private static function manifest(string $bytes, array $contents, int &$left, callable $add): void
    {
        $data = Shape::json($bytes);
        if ($data === null) {
            $add('setting', $bytes, '', true);
            return;
        }
        $rest = array_diff_key($data, array_flip(self::CALM));
        if ($rest !== []) {
            ksort($rest);
            $lists = array_intersect_key($rest, array_flip(self::LISTS));
            $add('setting', (string) json_encode($rest), implode(', ', array_keys($rest)), !self::settled(array_diff_key($rest, $lists), $contents, $left) || !self::given(array_merge(...array_map(static fn (mixed $v): array => is_array($v) && array_is_list($v) ? $v : [$v], array_values($lists)))));
        }
    }

    private static function text(string $path, string $bytes, array $contents, callable $add): void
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
            $servers = array_values(array_intersect($all, self::HEADER_SERVERS));
            $rest = array_values(array_diff($all, self::TOOLS, self::HEADER_SERVERS, self::CALM_KEYS, ['hooks']));
            $header === null && $add('setting', $m[1] ?? $bytes, 'This header is written in an unusual way: '.trim(substr($m[1] ?? $bytes, 0, 2000)), true);
            isset($header['hooks']) && $add('hook', $header['hooks'], trim($header['hooks']), true);
            $servers !== [] && $add('server', $said($servers), $said($servers), true);
            $tools !== [] && $add('tools', $said($tools), $said($tools));
            $rest !== [] && $add('setting', $said($rest), $said($rest), true);
        }
        $loads = self::loading($path, $bytes);
        $loads !== [] && $add('command', implode("\n", $loads), implode(' ', array_slice($loads, 0, 20)), array_filter($loads, static fn (string $l): bool => !self::shaped(trim($l, "!`~{} \t\n"), [], $contents)) !== []);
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
                    $line === '' || $line[0] === '#' || $line === '{' || $line === '}' || $add('shell', $line, $line);
                }
            }
            return "\n".$m[4]."\n";
        }, $body) ?? throw new RuntimeException('The search gave up: '.preg_last_error_msg());
        foreach (self::all('/(?<!!)`([^`\n]+)`/', $prose, 1) as $code) {
            if (preg_match('/^(?:[A-Z_]+=\S* )*'.self::COMMANDS.'(?:\.exe)? \S/', $tidy($code)) !== 0) {
                $add('shell', $tidy($code), $tidy($code));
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
