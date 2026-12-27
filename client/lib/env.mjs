// Where things are on this computer: the home folder, the client's own folders and the agents' command line tools.
import {execFile} from 'node:child_process';
import {accessSync, constants, existsSync, realpathSync, statSync} from 'node:fs';
import {homedir, userInfo} from 'node:os';
import {delimiter, isAbsolute, join, relative, resolve, sep} from 'node:path';

/** Variables that move an agent's folder. In a test every one of them has to stay inside the test's own HOME. */
export const HOME_VARIABLES = ['CLAUDE_CONFIG_DIR', 'CODEX_HOME', 'ANTIGRAVITY_HOME', 'CURSOR_HOME', 'GROK_HOME', 'MUSE_HOME', 'PI_CODING_AGENT_DIR', 'OPENCODE_CONFIG_DIR',
  'T3_USERDATA', 'BEIGE_USERDATA', 'XDG_CONFIG_HOME', 'XDG_DATA_HOME', 'XDG_CACHE_HOME', 'XDG_STATE_HOME', 'QUARTERMASTER_CONFIG_DIR', 'QUARTERMASTER_DATA_DIR'];
/** What an agent's own tool gets to see. No tokens and no keys: installing a skill needs none. */
const PASSED = ['PATH', 'USER', 'LOGNAME', 'LANG', 'LC_ALL', 'TMPDIR', 'TEMP', 'TMP', 'SHELL', 'SystemRoot', 'ComSpec', 'PATHEXT', 'APPDATA', 'LOCALAPPDATA', 'USERPROFILE', 'HTTPS_PROXY', 'HTTP_PROXY', 'NO_PROXY', 'NODE_EXTRA_CA_CERTS'];

export const real = path => { try { return realpathSync(path); } catch { return resolve(path); } };
export const inside = (path, folder) => { const r = relative(real(folder), real(path)); return r === '' || (!r.startsWith('..' + sep) && r !== '..' && !isAbsolute(r)); };

export class Env {
  constructor({env = process.env, platform = process.platform, realHome = userInfo().homedir} = {}) {
    this.env = env;
    this.platform = platform;
    this.home = env.HOME || env.USERPROFILE || homedir();
    this.testing = Boolean(env.NODE_TEST_CONTEXT || env.QM_TEST);
    this.config = env.QUARTERMASTER_CONFIG_DIR || join(env.XDG_CONFIG_HOME || join(this.home, '.config'), 'quartermaster');
    this.data = env.QUARTERMASTER_DATA_DIR || join(env.XDG_DATA_HOME || join(this.home, '.local', 'share'), 'quartermaster');
    if (this.testing) this.#guard(realHome);
  }

  /** A test that would touch the real home folder stops here, before anything is read or written. */
  #guard(realHome) {
    if (real(this.home) === real(realHome)) throw new Error('This is a test and HOME is the real home folder. Give it a HOME of its own.');
    for (const name of HOME_VARIABLES) {
      const value = this.env[name];
      if (value && !inside(value, this.home)) throw new Error(`This is a test and ${name} lies outside its HOME.`);
    }
  }

  /** ~/x for people to read. */
  short(path) {
    const r = relative(this.home, path);
    return r === '' ? '~' : r.startsWith('..') || isAbsolute(r) ? path : '~/' + r.split(sep).join('/');
  }

  expand(path) {
    return path === '~' ? this.home : resolve(path.startsWith('~/') ? join(this.home, path.slice(2)) : path);
  }

  /** The tool of an agent, or null. A profile wrapper on the PATH is passed over for the real one in ~/.local/bin. */
  tool(name) {
    const said = this.env[`QM_${name.toUpperCase()}_BIN`];
    if (said !== undefined) return said && runs(said) ? said : null;
    if (this.testing) return null;
    const names = this.platform === 'win32' ? [name + '.exe', name + '.cmd'] : [name];
    const folders = [join(this.home, '.local', 'bin'), ...(this.env.PATH || '').split(delimiter), '/opt/homebrew/bin', '/usr/local/bin'];
    for (const folder of folders) for (const n of names) if (folder && runs(join(folder, n))) return join(folder, n);
    return null;
  }

  /** Runs a tool and answers {ok, out, err}. It never throws and never asks anything. */
  run(file, args, {extra = {}, cwd = this.home, timeout = 120000} = {}) {
    const env = {HOME: this.home, TERM: 'dumb', NO_COLOR: '1'};
    for (const name of [...PASSED, ...HOME_VARIABLES]) if (this.env[name]) env[name] = this.env[name];
    return new Promise(done => {
      const child = execFile(file, args, {env: {...env, ...extra}, cwd, timeout, maxBuffer: 32 * 1024 * 1024}, (error, out, err) =>
        done({ok: !error, out: String(out), err: (String(err) || String(out) || error?.message || '').trim(), command: [file, ...args].join(' ')}));
      child.stdin?.end();
    });
  }
}

function runs(path) {
  try { accessSync(path, constants.X_OK); return statSync(path).isFile(); } catch { return false; }
}

export const isDir = path => { try { return statSync(path).isDirectory(); } catch { return false; } };
export const isThere = existsSync;
