<?php

namespace Kanboard\Plugin\Quartermaster\Model;

/** The client as one file that unpacks itself, so that a computer needs only Node to begin. */
final class ClientFile
{
    private const FOLDER = __DIR__.'/../client/';

    public static function version(): string
    {
        return preg_match("/VERSION = '([^']+)'/", (string) file_get_contents(self::FOLDER.'lib/client.mjs'), $m) === 1 ? $m[1] : '';
    }

    /** @return array<string, string> path => text */
    private static function files(): array
    {
        $files = ['quartermaster.mjs' => (string) file_get_contents(self::FOLDER.'quartermaster.mjs')];
        foreach (glob(self::FOLDER.'lib/*.mjs') ?: [] as $file) {
            $files['lib/'.basename($file)] = (string) file_get_contents($file);
        }
        ksort($files);
        return $files;
    }

    public static function source(): string
    {
        $files = Store::json(self::files());
        $version = Store::json([self::version()]);
        return <<<JS
            // Quartermaster's client. Run it with Node 20 or newer: it unpacks itself into ~/.local/share/quartermaster/client,
            // adds the command ~/.local/bin/quartermaster, and passes on what stands behind it. It installs nothing else.
            import {chmodSync, existsSync, mkdirSync, readFileSync, renameSync, rmSync, writeFileSync} from 'node:fs';
            import {homedir} from 'node:os';
            import {dirname, join} from 'node:path';
            import {pathToFileURL} from 'node:url';
            const [version] = $version, files = $files;
            const home = process.env.HOME || homedir(), data = process.env.QUARTERMASTER_DATA_DIR || join(process.env.XDG_DATA_HOME || join(home, '.local', 'share'), 'quartermaster');
            const to = join(data, 'client'), next = to + '.' + process.pid;
            if (Number(process.versions.node.split('.')[0]) < 20) { console.error('Quartermaster needs Node 20 or newer. This is ' + process.version + '.'); process.exit(2); }
            for (const [path, text] of Object.entries(files)) { mkdirSync(dirname(join(next, path)), {recursive: true, mode: 0o700}); writeFileSync(join(next, path), text); }
            rmSync(to, {recursive: true, force: true});
            renameSync(next, to);
            const main = join(to, 'quartermaster.mjs'), command = join(home, '.local', 'bin', 'quartermaster'), mark = '# Quartermaster client';
            chmodSync(main, 0o755);
            if (process.platform !== 'win32' && (!existsSync(command) || readFileSync(command, 'utf8').includes(mark))) {
              const {lasting, launcher} = await import(pathToFileURL(join(to, 'lib', 'node.mjs')));
              mkdirSync(dirname(command), {recursive: true});
              writeFileSync(command, launcher({node: lasting(), main}));
              chmodSync(command, 0o755);
            }
            console.log('Quartermaster ' + version + ' is in ' + to);
            if (process.argv.length > 2) await import(pathToFileURL(main));

            JS;
    }
}
