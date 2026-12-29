// What this computer takes from a board. A board can be wrong or taken over, so nothing it names becomes a folder, a
// file or a word of a command before it looks like what it should be.
import {checkPaths, listHash} from './files.mjs';

/** The board's own limits for one package, and what one computer takes in all. */
export const MOST = {files: 1000, file: 2_000_000, package: 10_000_000, packages: 500, all: 500_000_000};

const whole = (n, least) => Number.isInteger(n) && n >= least && n <= 2147483647;
const text = (s, most = 1000) => typeof s === 'string' && s.length <= most;
const NAME = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;
export const isHash = h => typeof h === 'string' && /^[0-9a-f]{64}$/.test(h);
export const isCommit = c => typeof c === 'string' && /^(?:[0-9a-f]{40}|[0-9a-f]{64})$/.test(c);
export const isName = n => text(n, 48) && NAME.test(n);

/** Words of a board for a person. A terminal obeys control characters, so they go. */
export const plain = (s, most = 1000) => typeof s === 'string' ? s.replace(/[\x00-\x1f\x7f-\x9f]/g, ' ').slice(0, most) : '';

const isVersion = v => v !== null && typeof v === 'object' && whole(v.version, 1) && isHash(v.tree);
const isNames = l => Array.isArray(l) && l.length <= 50 && l.every(a => text(a, 40));
/** What is wrong with an entry of the list, or ''. */
function wrong(e) {
  if (e === null || typeof e !== 'object') return 'an entry';
  if (!whole(e.package_id, 1) || !whole(e.project_id, 0)) return 'a number';
  if (!isName(e.name)) return 'a name';
  if (!text(e.project) || !text(e.decision, 10)) return 'a text';
  if (!e.agents || !isNames(e.agents.only) || !isNames(e.agents.not)) return 'the agents';
  if (e.offered !== null && !isVersion(e.offered)) return 'a version';
  const i = e.install;
  if (i === null) return '';
  if (!isVersion(i)) return 'a version';
  return ['board', 'git'].includes(i.owner) && text(i.source) && plain(i.source) === i.source && (i.commit === '' || isCommit(i.commit)) ? '' : 'where a version is from';
}

const isFile = f => Array.isArray(f) && f.length === 4 && typeof f[0] === 'string' && typeof f[1] === 'boolean' && whole(f[2], 0) && isHash(f[3]);

/** The whole answer to "set", or an error that says what in it is wrong. */
export function takeSet(set) {
  const no = what => { throw new Error(`Kanboard sent a list this computer does not accept, because of ${what}. Nothing was changed.`); };
  if (set.entries.length > MOST.packages) no('its length');
  const seen = new Set();
  for (const e of set.entries) {
    const what = wrong(e), key = `${e?.package_id}:${e?.project_id}`;
    if (what) no(what);
    if (seen.has(key)) no('a package that is there twice');
    seen.add(key);
  }
  // A list of files that is none fails its own package later, and no other.
  const trees = Object.fromEntries(Object.entries(set.trees ?? {}).filter(([hash, list]) => isHash(hash) && Array.isArray(list) && list.every(isFile)));
  const all = Object.values(trees).reduce((sum, list) => sum + list.reduce((n, f) => n + f[2], 0), 0);
  if (all > MOST.all) no('its size');
  return {
    number: set.number, hash: text(set.hash, 64) ? set.hash : no('its hash'), trees, waiting_url: page(set.waiting_url), client: text(set.client, 40) && /^[\w.+-]+$/.test(set.client) ? set.client : '', every: whole(set.every, 60) ? set.every : 900,
    entries: set.entries.map(e => ({...e, project: plain(e.project)})),
  };
}

function page(url) {
  try { const u = new URL(url); return ['http:', 'https:'].includes(u.protocol) ? u.toString() : ''; } catch { return ''; }
}

/** The files of one version. */
export function checkList(list, tree) {
  if (!Array.isArray(list) || !list.every(isFile) || listHash(list) !== tree) throw new Error('The list of files does not match the version Kanboard named. Nothing was installed from it.');
  checkPaths(list.map(f => f[0]));
  if (list.length > MOST.files) throw new Error('This package has more than 1,000 files. Nothing was installed from it.');
  if (list.some(f => f[2] > MOST.file)) throw new Error('A file in this package is larger than 2 MB. Nothing was installed from it.');
  if (list.reduce((n, f) => n + f[2], 0) > MOST.package) throw new Error('This package is larger than 10 MB. Nothing was installed from it.');
}
