// The skills the old ./install put into a computer's agents, taken over. Its own functions make them, in a temporary HOME.
// Needs MARKETPLACE: a folder with the files of the repository (git archive), never the repository itself.
import {existsSync, readdirSync} from 'node:fs';
import {join} from 'node:path';
import {ALL, Computer, check, finish, git, inside, people, qm, run} from './kit.mjs';

const source = process.env.MARKETPLACE;
if (!source || !existsSync(join(source, 'install'))) throw new Error('Set MARKETPLACE to a copy of the marketplace.');
const ids = await people();
if (!existsSync(join(source, '.git'))) { await git(source, 'init', '-q', '-b', 'main'); await git(source, 'remote', 'add', 'origin', 'https://git.example.org/ada/marketplace.git'); await git(source, 'add', '-A'); await git(source, 'commit', '-qm', 'Copy'); }

const c = new Computer('old', ALL);
const bins = ['CLAUDE', 'CODEX', 'AGY', 'GROK', 'MUSE'].map(n => c.env[`QM_${n}_BIN`]).filter(Boolean);
await run('sh', ['-c', 'mkdir -p "$HOME/bin" && for b in "$@"; do ln -sf "$b" "$HOME/bin/"; done', 'sh', ...bins], {env: c.env});
const env = {HOME: c.home, PATH: `${c.path('bin')}:/usr/local/bin:/usr/bin:/bin`, TERM: 'dumb', LANG: 'C.UTF-8', BOOTSTRAP_MARKETPLACE_DIR: source};
const old = await run('bash', ['-c', '. ./install; export BOOTSTRAP_MARKETPLACE_DIR; bootstrap_install_marketplace; bootstrap_project_codex; bootstrap_project_antigravity; bootstrap_install_muse; bootstrap_install_grok; bootstrap_install_cursor'], {cwd: source, env});
const flat = folder => existsSync(c.path(folder)) ? readdirSync(c.path(folder)).filter(n => !n.startsWith('.')).length : 0;
const plugins = async () => JSON.parse((await run(c.env.QM_CLAUDE_BIN, ['plugin', 'list', '--json'], {env, cwd: c.home})).out).map(p => p.id).filter(id => !id.endsWith('@builtin'));
const had = await plugins();
check('the old installer filled the agents of this computer', had.length > 8 && flat('.codex/skills') > 40, `Claude Code: ${had.length} plugins; flat skills in Codex: ${flat('.codex/skills')}, Cursor: ${flat('.cursor/skills')}; plugins in Antigravity: ${flat('.gemini/config/plugins')}`);

const sender = new Computer('sender', []);
await sender.enrol('admin', {push: true});
for (const p of (await sender.json('push', source)).packages) {
  await qm('admin', 'release*Version', {package_id: p.package_id, version: p.version});
  await qm('admin', 'assign*Package', {package_id: p.package_id, scope: 'user', target: ids.ben});
}
for (const w of (await qm('ben', 'get*Waiting')).packages) await inside('php', '/var/www/app/plugins/Quartermaster/Test/e2e/accept.php', String(ids.ben), String(w.package_id), String(w.version), w.tree);
await c.enrol('ben');
const lack = r => r.packages.flatMap(p => p.places.filter(x => x.state !== 'current').map(x => `${p.name} ${x.agent}: ${x.state}, ${x.note}`));
const before = await c.json('sync');
check('what the old installer put there is left alone at first, and said', lack(before).length > 0 && flat('.codex/skills') > 40, `${lack(before).length} places, such as: ${lack(before)[0]}`);
const list = await c.json('takeover');
check('takeover first only lists', list.applied.length === 0 && list.rows.length > 0 && list.rows.some(r => r.take), `${list.rows.length} in the way, ${list.rows.filter(r => r.take).length} would be taken over, ${list.rows.filter(r => !r.take).length} left: ${list.rows.filter(r => !r.take).slice(0, 4).map(r => r.agent + ' ' + r.what.replace(c.home, '~')).join(', ')}`);
const done = await c.json('takeover', '--apply');
const after = await c.json('sync'), now = await plugins();
const twice = now.filter(id => now.some(o => o !== id && o.split('@')[0] === id.split('@')[0]));
check('takeover --apply leaves one copy of each package, from Quartermaster', done.applied.length > 0 && twice.length === 0 && now.length >= had.length && now.every(id => id.endsWith('@quartermaster')), `${done.applied.length} taken over; Claude Code: ${now.length} plugins, ${now.filter(id => id.endsWith('@quartermaster')).length} from Quartermaster, ${twice.length} twice; Codex: ${flat('.codex/skills')} flat skills`);
check('every agent has every package afterwards', lack(after).length === 0, lack(after).slice(0, 12).join('\n') || `${after.packages.length} packages current in ${new Set(after.packages.flatMap(p => p.places.map(x => x.agent))).size} agents; the second sync changed ${after.changed.length}`);
if (old.code) console.log('the old installer ended with', old.code, old.err.slice(-600));
finish();
