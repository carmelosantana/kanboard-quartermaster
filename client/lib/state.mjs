// What the client remembers: who it is (config.json) and what it installed (lock.json).
import {existsSync, mkdirSync, openSync, readFileSync, closeSync, writeSync, statSync, readdirSync} from 'node:fs';
import {join} from 'node:path';
import {flush, readJson, remove, sha, writeFile} from './files.mjs';
import {isHash} from './trust.mjs';

export class State {
  constructor(env) {
    this.env = env;
    this.configFile = join(env.config, 'config.json');
    this.lockFile = join(env.data, 'lock.json');
    this.journalFile = join(env.data, 'journal.json');
    this.blobs = join(env.data, 'blobs');
  }

  config() { return readJson(this.configFile, {}); }
  saveConfig(config) { writeFile(this.configFile, JSON.stringify(config, null, 2) + '\n'); }

  lock() {
    const lock = readJson(this.lockFile, null) ?? {format: 1, set: {number: 0, hash: ''}, packages: {}};
    if (lock.format !== 1) throw new Error('A newer version of this client wrote the lock file. Update the client.');
    return lock;
  }
  saveLock(lock) { writeFile(this.lockFile, JSON.stringify(lock, null, 1) + '\n'); flush(this.env.data); }

  journal() { return readJson(this.journalFile, null); }
  saveJournal(journal) { if (journal === null) return remove(this.journalFile); writeFile(this.journalFile, JSON.stringify(journal)); flush(this.env.data); }

  // Contents, by hash

  #at(hash) {
    if (!isHash(hash)) throw new Error('That is not a hash: ' + JSON.stringify(hash));
    return join(this.blobs, hash);
  }
  has(hash) { return existsSync(this.#at(hash)); }
  put(hash, bytes) {
    const at = this.#at(hash);
    if (sha(bytes) !== hash) throw new Error('A file arrived with other contents than Kanboard announced. Nothing was installed from it.');
    writeFile(at, bytes);
  }
  get(hash) {
    const at = this.#at(hash), bytes = readFileSync(at);
    if (sha(bytes) !== hash) { remove(at); throw new Error('A stored file was damaged on this computer. It is fetched again on the next run.'); }
    return bytes;
  }
  sweep(keep) {
    if (!existsSync(this.blobs)) return;
    for (const name of readdirSync(this.blobs)) if (!keep.has(name)) remove(join(this.blobs, name));
  }

  /** One run at a time. A lock whose process is gone, that is from before a restart, or that is two hours old, is nobody's. */
  async alone(work, {wait = 0} = {}) {
    const file = join(this.env.data, 'run.lock');
    mkdirSync(this.env.data, {recursive: true, mode: 0o700});
    const until = Date.now() + wait;
    for (;;) {
      try {
        const handle = openSync(file, 'wx', 0o600);
        writeSync(handle, `${process.pid} ${boot()}`.trim());
        closeSync(handle);
        break;
      } catch (e) {
        if (e.code !== 'EEXIST') throw e;
        if (stale(file)) { remove(file); continue; }
        if (Date.now() >= until) throw new Busy();
        await new Promise(go => setTimeout(go, 200));
      }
    }
    try { return await work(); } finally { remove(file); }
  }
}

export class Busy extends Error {
  constructor() { super('Another run of Quartermaster is at work on this computer. Try again in a moment.'); }
}

/** Another one after every start of the computer, so a process number from before means nothing. Only Linux says it in a file. */
function boot() { try { return readFileSync('/proc/sys/kernel/random/boot_id', 'utf8').trim(); } catch { return ''; } }

function stale(file) {
  try {
    const [number, from = ''] = readFileSync(file, 'utf8').split(' '), pid = Number(number), now = boot();
    if (Date.now() - statSync(file).mtimeMs > 7200000 || (from && now && from !== now)) return true;
    if (!pid) return Date.now() - statSync(file).mtimeMs > 5000;
    if (pid === process.pid) return false;
    try { process.kill(pid, 0); return false; } catch (e) { return e.code === 'ESRCH'; }
  } catch { return true; }
}
