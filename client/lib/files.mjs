// Folders of files: reading, hashing, writing. A tree is a Map from path to {bytes, x}. The hash is the board's own:
// one line "path NUL mode NUL size NUL sha256 LF" for each file, sorted by the bytes of the path.
import {createHash, randomBytes} from 'node:crypto';
import {constants, copyFileSync, existsSync, mkdirSync, readFileSync, readdirSync, readlinkSync, renameSync, rmSync, symlinkSync, writeFileSync, fchmodSync, openSync, fsyncSync, closeSync, lstatSync} from 'node:fs';
import {dirname, join} from 'node:path';

export const sha = bytes => createHash('sha256').update(bytes).digest('hex');
const byBytes = (a, b) => Buffer.compare(Buffer.from(a), Buffer.from(b));

/** @param list [[path, executable, size, sha256]] */
export function listHash(list) {
  const h = createHash('sha256');
  for (const [path, x, size, hash] of [...list].sort((a, b) => byBytes(a[0], b[0]))) h.update(`${path}\0${x ? 'x' : '-'}\0${size}\0${hash}\n`);
  return h.digest('hex');
}

export const listOf = files => [...files].map(([path, f]) => [path, Boolean(f.x), f.bytes.length, sha(f.bytes)]).sort((a, b) => byBytes(a[0], b[0]));
export const treeHash = files => listHash(listOf(files));

/** Files that programs leave behind. They are never part of a package and never count as an edit. */
const LITTER = /(?:^|\/)(?:\.DS_Store|Thumbs\.db|desktop\.ini|__pycache__|\.orphaned_at|\.in_use|\.marketplace-managed|\.git|node_modules)(?:\/|$)|\.py[co]$|~$|\.sw[op]$/;
export const isLitter = path => LITTER.test(path);

/** The paths a board may name. Anything that could leave the folder, or be two files on one disk and one on another, is refused. */
export function checkPaths(paths) {
  const seen = new Set();
  for (const path of paths) {
    const bad = typeof path !== 'string' || path === '' || path.length > 260 || /[\\:*?"<>|\x00-\x1f\x7f]/.test(path) || path.startsWith('/') || path.split('/').some(p => p === '' || p === '.' || p === '..' || /[. ]$/.test(p));
    if (bad) throw new Error('Kanboard named a path this computer does not write: ' + JSON.stringify(path));
    const folded = path.normalize('NFC').toLowerCase();
    if (seen.has(folded)) throw new Error('Kanboard named two paths that differ only by their letters\' case: ' + path);
    seen.add(folded);
  }
  for (const path of seen) for (let at = path.lastIndexOf('/'); at > 0; at = path.lastIndexOf('/', at - 1)) if (seen.has(path.slice(0, at))) throw new Error('Kanboard named a file and a folder alike: ' + path);
}

/**
 * Everything in a folder, or null when there is none. A link is kept as what it is, so it never equals a file.
 * @param known paths that count even if they look like litter, because a package brought them
 */
export function readTree(folder, known = []) {
  if (!existsSync(folder)) return null;
  const files = new Map(), ours = new Set(known.filter(isLitter).flatMap(p => p.split('/').map((_, i, a) => a.slice(0, i + 1).join('/'))));
  const walk = prefix => {
    for (const entry of readdirSync(join(folder, prefix), {withFileTypes: true})) {
      const path = prefix ? prefix + '/' + entry.name : entry.name;
      if (isLitter(path) && !ours.has(path)) continue;
      if (entry.isDirectory()) walk(path);
      else if (entry.isSymbolicLink()) files.set(path, {bytes: Buffer.from('link to ' + readlinkSync(join(folder, path))), x: false, link: true});
      else if (entry.isFile()) files.set(path, {bytes: readFileSync(join(folder, path)), x: executable(join(folder, path))});
    }
  };
  walk('');
  return files;
}

const executable = path => process.platform !== 'win32' && (lstatSync(path).mode & 0o100) !== 0;

/** Writes a folder and waits until it is on the disk. After a power cut a file that was only written is there, but empty. */
export function writeTree(folder, files) {
  mkdirSync(folder, {recursive: true});
  const made = new Set([folder]);
  for (const [path, f] of files) {
    const to = join(folder, path);
    if (!made.has(dirname(to))) mkdirSync(dirname(to), {recursive: true});
    for (let up = dirname(to); !made.has(up); up = dirname(up)) made.add(up);
    const handle = openSync(to, 'w');
    try { writeFileSync(handle, f.bytes); fchmodSync(handle, f.x ? 0o755 : 0o644); fsyncSync(handle); } finally { closeSync(handle); }
  }
  for (const each of made) flush(each);
}

/** Waits until a file, or the list of names in a folder, is on the disk. Where that cannot be asked, as for a folder on Windows, it goes on. */
export function flush(path) {
  let handle;
  try { handle = openSync(path, 'r'); fsyncSync(handle); } catch { /* not possible here */ } finally { if (handle !== undefined) closeSync(handle); }
}
/** The same for a whole folder that another program wrote. */
export function flushTree(folder) {
  for (const entry of readdirSync(folder, {withFileTypes: true})) if (entry.isDirectory()) flushTree(join(folder, entry.name)); else if (entry.isFile()) flush(join(folder, entry.name));
  flush(folder);
}

/** Writes beside the file and puts it in place in one step, so a crash leaves the old file or the new one. */
export function writeFile(file, text, mode = 0o600) {
  mkdirSync(dirname(file), {recursive: true, mode: 0o700});
  const temporary = `${file}.${process.pid}.${randomBytes(4).toString('hex')}`;
  const handle = openSync(temporary, 'w', mode);
  try { writeFileSync(handle, text); fsyncSync(handle); } finally { closeSync(handle); }
  try { rename(temporary, file); } catch (e) { rmSync(temporary, {force: true}); throw e; }
}

/** On Windows a file someone reads cannot be moved for a moment. */
export function rename(from, to) {
  for (let i = 0; ; i++) {
    try { return renameSync(from, to); } catch (e) {
      if (i >= 8 || !['EPERM', 'EACCES', 'EBUSY'].includes(e.code) || process.platform !== 'win32') throw e;
      Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, 25 * 2 ** i);
    }
  }
}

/**
 * Moves a folder of ours out of the way, to be deleted later. On an overlay (a USB stick that forgets, a container) a folder
 * that came with the image cannot be renamed. It is deleted in place then: nobody reads the moved one, and what someone
 * wrote was copied before.
 */
export function clearAway(from, to) {
  try { rename(from, to); } catch (e) { if (e.code !== 'EXDEV') throw e; remove(from); }
}

/**
 * Keeps what someone wrote before its place is taken: everything in it, also what never counts as an edit, in a folder
 * of its own. It throws when the copy is not the same, and then nothing may be taken away.
 * @returns {string} where the copy is
 */
export function keepCopy(from, parent, name) {
  mkdirSync(parent, {recursive: true});
  for (let i = 1; ; i++) {
    const to = join(parent, i === 1 ? name : `${name}-${i}`);
    try { start(from, to); } catch (e) { if (e.code === 'EEXIST') continue; throw e; }
    if (lstatSync(from).isDirectory()) fill(from, to);
    if (picture(from) !== picture(to)) throw new Error(`The copy of ${from} could not be kept, so it was not touched.`);
    if (lstatSync(to).isDirectory()) flushTree(to); else flush(to);
    flush(parent);
    return to;
  }
}
/** Makes a file, a link or an empty folder where there is nothing yet. */
function start(from, to) {
  const at = lstatSync(from);
  if (at.isDirectory()) mkdirSync(to);
  else if (at.isSymbolicLink()) symlinkSync(readlinkSync(from), to);
  else if (at.isFile()) copyFileSync(from, to, constants.COPYFILE_EXCL);
  else throw new Error(`${from} is not a file, a folder or a link, so it was not touched.`);
}
function fill(from, to) {
  for (const name of readdirSync(from)) {
    start(join(from, name), join(to, name));
    if (lstatSync(join(from, name)).isDirectory()) fill(join(from, name), join(to, name));
  }
}
/** Everything about a file, a link or a folder that a copy must have, as one hash. */
function picture(path) {
  const at = lstatSync(path);
  if (at.isSymbolicLink()) return sha('link ' + readlinkSync(path));
  if (!at.isDirectory()) return sha(`file ${executable(path)} ${sha(readFileSync(path))}`);
  return sha('folder ' + JSON.stringify(readdirSync(path).sort().map(name => [name, picture(join(path, name))])));
}

export const remove = path => rmSync(path, {recursive: true, force: true, maxRetries: 3});
export function readJson(file, fallback = null) {
  let text;
  try { text = readFileSync(file, 'utf8'); } catch (e) { if (e.code === 'ENOENT' || e.code === 'ENOTDIR') return fallback; throw e; }
  try { return JSON.parse(text); } catch { throw new Error(`${file} is not readable as JSON. Repair it or move it away.`); }
}
/** For files that belong to others: whatever is wrong with them is not ours to complain about. */
export function peekJson(file, fallback = {}) {
  try { return readJson(file, fallback) ?? fallback; } catch { return fallback; }
}

/** Which files of two lists differ. */
export function differences(was, now) {
  const a = new Map(was.map(f => [f[0], f])), b = new Map(now.map(f => [f[0], f]));
  return [...new Set([...a.keys(), ...b.keys()])].filter(p => { const x = a.get(p), y = b.get(p); return !x || !y || x[3] !== y[3] || (process.platform !== 'win32' && Boolean(x[1]) !== Boolean(y[1])); }).sort(byBytes);
}
