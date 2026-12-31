// What the tests stand on: a home folder of its own, a board in memory, and stand-ins for the claude and codex commands
// that write the same files as the real ones.
import {createServer} from 'node:http';
import {chmodSync, existsSync, mkdirSync, mkdtempSync, readFileSync, writeFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {dirname, join} from 'node:path';
import {Client} from '../../client/lib/client.mjs';
import {Env} from '../../client/lib/env.mjs';
import {listOf, listHash, sha} from '../../client/lib/files.mjs';

export const temp = (name = 'home') => mkdtempSync(join(tmpdir(), `qm-${name}-`));
export const skill = (name, text = 'Do it well.', front = '') => `---\nname: ${name}\ndescription: How to ${name}.\n${front}---\n${text}\n`;
export const put = (root, files) => { for (const [path, text] of Object.entries(files)) { const to = join(root, path); mkdirSync(dirname(to), {recursive: true}); writeFileSync(to, text); } };
export const get = (...path) => { const p = join(...path); return existsSync(p) ? readFileSync(p, 'utf8') : null; };

/** A board that answers what the test puts into it. */
export async function fakeBoard(t) {
  const board = {number: 0, entries: [], contents: new Map(), trees: {}, reports: [], asked: [], down: false, spoil: null, token: 'qmd_test', partial: false};
  const file = f => Array.isArray(f) ? {bytes: Buffer.from(f[0]), x: f[1]} : {bytes: Buffer.from(f), x: false};
  board.tree = files => {
    const list = listOf(new Map(Object.entries(files).map(([p, f]) => [p, file(f)])));
    for (const [p, f] of Object.entries(files)) board.contents.set(sha(file(f).bytes), file(f).bytes);
    const hash = listHash(list);
    board.trees[hash] = list;
    return hash;
  };
  /** Offers and installs a version, as if the person had said yes. */
  board.give = (name, files, {id = 1, version = 1, project = 0, projectName = '', agents = {only: [], not: []}, yes = true, no = false, install} = {}) => {
    const tree = board.tree(files);
    const entry = {package_id: id, name, project_id: project, project: projectName, required: false, agents, offered: {version, tree}, decision: yes ? 'yes' : no ? 'no' : '', install: yes ? {version, tree, owner: 'board', source: '', commit: '', ...install} : board.entries.find(e => e.package_id === id && e.project_id === project)?.install ?? null, recalled: []};
    board.entries = [...board.entries.filter(e => e.package_id !== id || e.project_id !== project), entry];
    board.number++;
    return tree;
  };
  board.take = (id, project = 0) => { board.entries = board.entries.filter(e => e.package_id !== id || e.project_id !== project); board.number++; };
  const hashNow = () => sha(JSON.stringify([board.number, board.entries, board.salt]));
  const server = createServer(async (q, a) => {
    const url = new URL(q.url, 'http://x'), what = url.searchParams.get('quartermaster');
    let body = '';
    for await (const part of q) body += part;
    board.asked.push(what);
    const say = (status, json) => { a.writeHead(status, {'Content-Type': 'application/json'}); a.end(JSON.stringify(json)); };
    if (board.down) return q.socket.destroy();
    if (board.sends) { a.writeHead(302, {Location: board.sends}); return a.end(); }
    if (what === 'enrol') { const e = board.enrolled = JSON.parse(body); return e.code === 'GOOD' ? say(200, {token: board.token, device_id: 1, user: 'tom', ...(board.called === undefined || board.called === null ? {} : {name: e.named ? e.name : board.called})}) : say(403, {error: 'This code is wrong, used or too old.'}); }
    if (q.headers['x-quartermaster-token'] !== board.token) return say(401, {error: 'This computer is not signed in to this board.'});
    if (what === 'leave') { board.token = 'qmd_gone'; return say(200, {ok: true}); }
    if (what === 'check') return say(200, {n: board.number, same: url.searchParams.get('n') === String(board.number) && url.searchParams.get('h') === hashNow().slice(0, 16), every: 900});
    if (what === 'set') return say(200, {number: board.number, hash: hashNow(), complete: !board.partial, count: board.entries.length, entries: board.entries, trees: board.trees, waiting_url: 'http://board/waiting', every: 900});
    if (what === 'files') return say(200, {files: Object.fromEntries(JSON.parse(body).hashes.map(h => { let b = board.contents.get(h); if (h === board.spoil) { b = Buffer.from(b); b[0] ^= 1; } return [h, b.toString('base64')]; }))});
    if (what === 'report') { board.reports.push(JSON.parse(body)); return say(200, {ok: true}); }
    return say(404, {error: 'no'});
  });
  await new Promise(go => server.listen(0, '127.0.0.1', go));
  t.after(() => new Promise(go => { server.closeAllConnections(); server.close(go); }));
  board.url = `http://127.0.0.1:${server.address().port}/`;
  board.last = () => board.reports.at(-1);
  board.state = name => { const e = board.entries.find(x => x.name === name); return board.last()?.packages.find(p => p.package_id === (e?.package_id ?? name)); };
  return board;
}

const FAKE = {
  claude: `
const home = process.env.CLAUDE_CONFIG_DIR || join(process.env.HOME, '.claude'), dir = join(home, 'plugins');
const [, verb, ...rest] = process.argv.slice(2);
const known = json(join(dir, 'known_marketplaces.json')), installed = json(join(dir, 'installed_plugins.json')); installed.plugins ??= {};
const settings = json(join(home, 'settings.json')); settings.enabledPlugins ??= {};
const version = id => json(join(known.quartermaster.source.path, 'plugins', id.split('@')[0], '.claude-plugin', 'plugin.json')).version;
const save = () => { put(join(dir, 'known_marketplaces.json'), known); put(join(dir, 'installed_plugins.json'), {version: 2, ...installed}); put(join(home, 'settings.json'), settings); };
if (verb === 'marketplace' && rest[0] === 'add') { known.quartermaster = {source: {source: 'directory', path: rest[1]}}; save(); }
else if (verb === 'install') { if (!json(join(known.quartermaster.source.path, '.claude-plugin/marketplace.json')).plugins.some(p => rest[0] === p.name + '@quartermaster')) fail('no such plugin ' + rest[0]); installed.plugins[rest[0]] = [{scope: 'user', version: version(rest[0])}]; settings.enabledPlugins[rest[0]] = true; save(); }
else if (verb === 'update') { installed.plugins[rest[0]][0].version = version(rest[0]); save(); }
else if (verb === 'uninstall') { delete installed.plugins[rest[0]]; delete settings.enabledPlugins[rest[0]]; save(); }
else fail('unknown ' + process.argv.slice(2).join(' '));`,
  codex: `
const home = process.env.CODEX_HOME || join(process.env.HOME, '.codex'), toml = join(home, 'config.toml');
const [, verb, ...rest] = process.argv.slice(2);
let text = existsSync(toml) ? readFileSync(toml, 'utf8') : '';
mkdirSync(home, {recursive: true});
if (verb === 'marketplace' && rest[0] === 'add') writeFileSync(toml, text + '[marketplaces.quartermaster]\\nsource = "' + rest[1] + '"\\n');
else if (verb === 'add') { const n = rest[0].split('@')[0], from = /source = "(.*)"/.exec(text)[1]; const to = join(home, 'plugins/cache/quartermaster', n, 'local'); rmSync(to, {recursive: true, force: true}); cpSync(join(from, 'plugins', n), to, {recursive: true}); if (!text.includes('[plugins."' + rest[0])) writeFileSync(toml, text + '\\n[plugins."' + rest[0] + '"]\\nenabled = true\\n'); }
else if (verb === 'remove') { const n = rest[0].split('@')[0]; rmSync(join(home, 'plugins/cache/quartermaster', n), {recursive: true}); writeFileSync(toml, text.replace('[plugins."' + rest[0] + '"]\\nenabled = true\\n', '')); }
else fail('unknown');`,
};

export function fakeTool(folder, name) {
  const file = join(folder, name);
  mkdirSync(folder, {recursive: true});
  writeFileSync(file, `#!${process.execPath}
const {existsSync, readFileSync, writeFileSync, mkdirSync, rmSync, cpSync, appendFileSync} = require('node:fs'), {join, dirname} = require('node:path');
const json = f => existsSync(f) ? JSON.parse(readFileSync(f, 'utf8')) : {}, put = (f, v) => { mkdirSync(dirname(f), {recursive: true}); writeFileSync(f, JSON.stringify(v)); };
const fail = m => { console.error(m); process.exit(1); };
appendFileSync(join(process.env.HOME, 'calls.log'), '${name} ' + process.argv.slice(2).join(' ') + '\\n');
${FAKE[name]}`);
  chmodSync(file, 0o755);
  return file;
}

/** A computer: its own HOME, the agents named, and a client that is enrolled. */
export async function computer(board, {agents = ['claude', 'codex'], home = temp(), env = {}, enrol = true} = {}) {
  for (const a of agents) mkdirSync(join(home, {claude: '.claude', codex: '.codex', cursor: '.cursor', opencode: '.config/opencode', pi: '.pi/agent', grok: '.grok', muse: '.local/share/muse', antigravity: '.gemini/config'}[a]), {recursive: true});
  const vars = {QM_TEST: '1', HOME: home, PATH: process.env.PATH, ...Object.fromEntries(agents.filter(a => FAKE[a]).map(a => [`QM_${a.toUpperCase()}_BIN`, fakeTool(join(home, 'bin'), a)])), ...env};
  const said = [];
  const client = new Client({env: new Env({env: vars}), say: m => said.push(m)});
  if (enrol && !client.enrolled()) await client.enrol({url: board.url, code: 'GOOD', name: 'Laptop'});
  return {home, client, vars, said, calls: () => get(home, 'calls.log') ?? '', again: () => computer(board, {agents, home, env, enrol})};
}
