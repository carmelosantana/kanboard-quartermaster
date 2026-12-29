// Shared by the end-to-end checks: the board over its API, computers with a HOME of their own, and a list of results.
import {execFile} from 'node:child_process';
import {appendFileSync, mkdirSync, mkdtempSync, readFileSync, writeFileSync, existsSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {dirname, join} from 'node:path';
import {fileURLToPath} from 'node:url';

export const STACK = process.env.QM_STACK ?? 'kb-e2e-quartermaster';
export const URL_BOARD = process.env.QM_BOARD ?? `http://127.0.0.1:${process.env.QM_PORT ?? 18431}/`;
export const here = dirname(fileURLToPath(import.meta.url));
export const client = join(here, '../../client/quartermaster.mjs');
export const out = process.env.OUT ?? join(here, 'out');
mkdirSync(out, {recursive: true});

let n = 0;
/** JSON-RPC as a person, with their name and password. */
export async function rpc(user, method, params = {}) {
  const r = await fetch(URL_BOARD + 'jsonrpc.php', {method: 'POST', headers: {'Content-Type': 'application/json', Authorization: 'Basic ' + Buffer.from(user === 'admin' ? 'admin:admin' : `${user}:${user}-password`).toString('base64')}, body: JSON.stringify({jsonrpc: '2.0', id: ++n, method, params})});
  const text = await r.text();
  let json;
  try { json = JSON.parse(text); } catch { throw new Error(`${method}: ${r.status} ${text.slice(0, 300)}`); }
  if (json.error) throw Object.assign(new Error(`${json.error.message}${json.error.data ? ': ' + json.error.data : ''}`), {code: json.error.code});
  return json.result;
}
export const refused = work => work.then(() => null, e => e.message);
export const qm = (user, method, params) => rpc(user, method.replace('*', 'Quartermaster'), params);

export function run(file, args, options = {}) {
  return new Promise(done => { const child = execFile(file, args, {maxBuffer: 64 * 1024 * 1024, timeout: 600000, ...options}, (e, stdout, stderr) => done({code: e ? e.code ?? 1 : 0, signal: e?.signal ?? null, out: stdout, err: stderr})); options.started?.(child); });
}
export const git = (folder, ...args) => run('git', ['-C', folder, '-c', 'user.name=Test', '-c', 'user.email=test@example.org', '-c', 'commit.gpgsign=false', ...args], {env: {PATH: process.env.PATH, HOME: folder, GIT_CONFIG_NOSYSTEM: '1'}}).then(r => { if (r.code) throw new Error(`git ${args.join(' ')}: ${r.err}`); return r.out.trim(); });

const REAL = {claude: '.local/bin/claude', codex: '.local/bin/codex', antigravity: '.local/bin/agy', grok: '.local/bin/grok', muse: '.local/bin/muse'};
const FOLDERS = {claude: '.claude', codex: '.codex', antigravity: '.gemini/config', grok: '.grok', muse: '.local/share/muse', cursor: '.cursor', opencode: '.config/opencode', pi: '.pi/agent'};
export const ALL = Object.keys(FOLDERS);

/** One computer. Its agents' real commands are used where they are installed, always inside this HOME. */
export class Computer {
  constructor(name, agents, {extra = {}} = {}) {
    this.name = name;
    this.home = mkdtempSync(join(process.env.QM_HOMES ?? tmpdir(), `qm-${name}-`));
    for (const a of agents) mkdirSync(join(this.home, FOLDERS[a]), {recursive: true});
    this.env = {QM_TEST: '1', HOME: this.home, PATH: '/usr/local/bin:/usr/bin:/bin', TERM: 'dumb', LANG: 'C.UTF-8', ...extra};
    for (const [a, path] of Object.entries(REAL)) { const at = join(process.env.HOME, path); if (agents.includes(a) && existsSync(at)) this.env[`QM_${path.split('/').pop().toUpperCase()}_BIN`] = at; }
  }
  qm(...args) { return run(process.execPath, [client, ...args], {env: this.env}); }
  async json(...args) { const r = await this.qm(...args, '--json'); try { return {code: r.code, ...JSON.parse(r.out)}; } catch { throw new Error(`${this.name} ${args.join(' ')}: ${r.code} ${r.err || r.out}`); } }
  path(...p) { return join(this.home, ...p); }
  read(...p) { const at = this.path(...p); return existsSync(at) ? readFileSync(at, 'utf8') : null; }
  write(path, text) { mkdirSync(dirname(this.path(path)), {recursive: true}); writeFileSync(this.path(path), text); }
  async enrol(user, {push = false} = {}) {
    const {code, device_id} = await qm(user, 'invite*Device', {name: this.name});
    const r = await this.qm('enrol', URL_BOARD, code, '--name', this.name);
    if (r.code) throw new Error(r.err);
    if (push) await qm(user, 'set*DevicePush', {device_id, on: true});
    this.user = user;
    return r.out.trim();
  }
}

export const results = [];
export function check(name, yes, line = '') {
  results.push({name, ok: Boolean(yes), line});
  const text = `${yes ? 'pass' : 'FAIL'}  ${name}${line ? `\n      ${String(line).split('\n').join('\n      ')}` : ''}`;
  console.log(text);
  appendFileSync(join(out, 'results.txt'), text + '\n');
}
export function finish() { const bad = results.filter(r => !r.ok).length; console.log(`\n${results.length - bad} of ${results.length} passed`); process.exitCode = bad ? 1 : 0; }

/** Two people, one agent and two projects. ada manages Orchard, ben is a member, robo is an agent there. */
export async function people() {
  const ids = {};
  for (const name of ['ada', 'ben', 'robo']) ids[name] = (await rpc('admin', 'getUserByName', {username: name}))?.id ?? await rpc('admin', 'createUser', {username: name, password: `${name}-password`, name: name[0].toUpperCase() + name.slice(1)});
  for (const name of ['Orchard', 'Harbour']) ids[name] = (await rpc('admin', 'getProjectByName', {name}))?.id || await rpc('admin', 'createProject', {name});
  await rpc('admin', 'addProjectUser', {project_id: ids.Orchard, user_id: ids.ada, role: 'project-manager'});
  await rpc('admin', 'addProjectUser', {project_id: ids.Orchard, user_id: ids.ben, role: 'project-member'});
  await rpc('admin', 'addProjectUser', {project_id: ids.Orchard, user_id: ids.robo, role: 'project-manager'});
  await rpc('admin', 'adoptAgent', {agent_user_id: Number(ids.robo), owner_user_id: Number(ids.ada), kind: 'claude'});
  return Object.fromEntries(Object.entries(ids).map(([k, v]) => [k, Number(v)]));
}

export const inside = (...args) => run('docker', ['exec', STACK, ...args]).then(r => { if (r.code) throw new Error(r.out + r.err); return r.out.trim(); });
export const sql = text => inside('php', '-r', '$d = new PDO("sqlite:/var/www/app/data/db.sqlite"); $d->setAttribute(PDO::ATTR_ERRMODE, 2); echo $d->exec($argv[1]);', text);

/** Kanboard's own pages as a signed-in person sends them: with a session, a form and its token, but no JavaScript. */
export async function pages(user) {
  const jar = new Map();
  const go = async (path, fields) => {
    const r = await fetch(new URL(path, URL_BOARD), {redirect: 'manual', headers: {Cookie: [...jar].map(c => c.join('=')).join('; ')}, ...(fields ? {method: 'POST', body: new URLSearchParams(fields)} : {})});
    for (const c of r.headers.getSetCookie()) { const [k, ...v] = c.split(';')[0].split('='); jar.set(k, v.join('=')); }
    const to = r.headers.get('location'), text = await r.text();
    return to ? go(to) : text;
  };
  const plain = s => s.replaceAll('&amp;', '&').replaceAll('&quot;', '"').replaceAll('&#039;', "'");
  /** Opens a page, fills in its form for this action and presses a button. */
  const submit = async (path, action, more) => {
    const form = [...(await go(path)).matchAll(/<form[^>]*action="([^"]*)"[^>]*>([\s\S]*?)<\/form>/g)].find(f => plain(f[1]).includes(action));
    if (!form) throw new Error(`${path} has no form for ${action}`);
    const hidden = [...form[2].matchAll(/<input type="hidden" name="([^"]*)" value="([^"]*)"/g)].map(m => [plain(m[1]), plain(m[2])]);
    return go(plain(form[1]), {...Object.fromEntries(hidden), ...more});
  };
  await submit('?controller=AuthController&action=login', 'AuthController', {username: user, password: user === 'admin' ? 'admin' : `${user}-password`});
  return {go, submit, page: (action, params = {}) => '?' + new URLSearchParams({controller: 'QuartermasterController', action, plugin: 'Quartermaster', ...params})};
}
