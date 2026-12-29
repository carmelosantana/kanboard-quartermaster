// The whole marketplace, from a copy: pushed, released, accepted, and installed into every agent this computer has.
// Needs MARKETPLACE: a folder with the files of the repository (git archive), never the repository itself.
import {existsSync, readFileSync, readdirSync, writeFileSync} from 'node:fs';
import {join} from 'node:path';
import {readTree} from '../../client/lib/files.mjs';
import {plainHash} from '../../client/lib/check.mjs';
import {ALL, Computer, check, finish, git, people, qm, run} from './kit.mjs';

const source = process.env.MARKETPLACE;
if (!source || !existsSync(join(source, '.claude-plugin/marketplace.json'))) throw new Error('Set MARKETPLACE to a copy of the marketplace.');
const ids = await people();
if (!existsSync(join(source, '.git'))) { await git(source, 'init', '-q', '-b', 'main'); await git(source, 'remote', 'add', 'origin', 'https://git.example.org/ada/marketplace.git'); await git(source, 'add', '-A'); await git(source, 'commit', '-qm', 'Copy'); }

const sender = new Computer('sender', []);
await sender.enrol('admin');
const no = await sender.qm('push', source);
check('a computer sends nothing before its person allows it', no.code === 1 && /My computers/.test(no.err), no.err.trim());
await qm('admin', 'set*DevicePush', {device_id: (await qm('admin', 'get*Devices')).devices[0].device_id, on: true});
let t = Date.now();
const pushed = await sender.json('push', source);
const packages = pushed.packages;
check('every package is sent', packages.length === JSON.parse(readFileSync(join(source, '.claude-plugin/marketplace.json'), 'utf8')).plugins.length && packages.every(p => ['new', 'same'].includes(p.state)), `${packages.length} packages in ${Date.now() - t} ms: ${packages.map(p => `${p.name} ${p.state}`).join(', ')}`);
const skills = packages.flatMap(p => { const at = join(source, 'plugins', p.name, 'skills'); return existsSync(at) ? readdirSync(at).filter(s => existsSync(join(at, s, 'SKILL.md'))).map(s => [p.name, s]) : []; });
await Promise.all(packages.map(async p => {
  const v = await qm('admin', 'get*Package', {package_id: p.package_id});
  if (v.released !== v.head) await qm('admin', 'release*Version', {package_id: p.package_id, version: v.head});
  await qm('admin', 'assign*Package', {package_id: p.package_id, scope: 'user', target: ids.ben});
}));
const waiting = (await qm('ben', 'get*Waiting')).packages;
const byBrowser = process.env.ACCEPT ?? 'container';
for (const w of waiting) {
  // What can run is accepted only on Kanboard's own page. The page has its own check; here its method is called in the container.
  if (w.accept_here) await qm('ben', 'decide*Version', {package_id: w.package_id, version: w.version, tree: w.tree, accept: true});
  else if (byBrowser === 'container') { const r = await run('docker', ['exec', 'kb-e2e-quartermaster', 'php', '/var/www/app/plugins/Quartermaster/Test/e2e/accept.php', String(ids.ben), String(w.package_id), String(w.version), w.tree]); if (r.code) throw new Error(r.out + r.err); }
}
check('what can run is not accepted over the API', waiting.filter(w => !w.accept_here).length > 0, waiting.filter(w => !w.accept_here).map(w => `${w.name}: ${[...new Set(w.new_risks.map(r => r.kind))].join(', ')}`).join('\n'));

const c = new Computer('ben-all', ALL);
await c.enrol('ben');
t = Date.now();
const first = await c.json('sync');
check('the first sync', first.code === 0, `${first.changed.length} packages in ${Date.now() - t} ms, exit ${first.code}`);
for (const p of first.packages) for (const place of p.places) if (place.state !== 'current') console.log('     ', p.name, place.agent, place.state, place.note);
t = Date.now();
const second = await c.json('sync');
check('a second sync changes nothing', second.changed.length === 0 && second.traffic.length === 1, `${Date.now() - t} ms, ${JSON.stringify(second.traffic)}`);

const have = first.packages;
await verify('');

// A change in five packages. TOUCH names the ones to take, best one of each kind: flat, native in Codex, with hooks, with a server.
const touched = process.env.TOUCH?.split(',') ?? [...new Set(skills.map(([p]) => p))].slice(0, 5);
for (const p of touched) { const s = skills.find(x => x[0] === p)[1], at = join(source, 'plugins', p, 'skills', s, 'SKILL.md'); writeFileSync(at, readFileSync(at, 'utf8').trimEnd() + `\n\nChanged for the test ${Date.now()}.\n`); }
await git(source, 'commit', '-qam', 'Change five');
const more = await sender.json('push', source);
check('only the changed packages get a version', more.packages.filter(p => p.state === 'new').map(p => p.name).sort().join() === [...touched].sort().join(), more.packages.filter(p => p.state === 'new').map(p => p.name).join(', '));
for (const p of more.packages.filter(p => p.state === 'new')) await qm('admin', 'release*Version', {package_id: p.package_id, version: p.version});
const now = (await qm('ben', 'get*Waiting')).packages;
check('plain words in a package someone accepted ask again, and may be accepted anywhere', now.length === 5 && now.every(w => w.accept_here), now.map(w => `${w.name} ${w.version}`).join(', '));
for (const w of now) await qm('ben', 'decide*Version', {package_id: w.package_id, version: w.version, tree: w.tree, accept: true});
t = Date.now();
const third = await c.json('sync');
check('the update arrives', third.code === 0 && third.changed.length === 5, `${Date.now() - t} ms: ${third.packages.filter(p => p.state !== 'current').map(p => p.name + ' ' + p.note).join('; ')}`);
await verify(' after the update');

// Everything goes again.
for (const p of packages) for (const a of (await qm('admin', 'get*Assignments', {package_id: p.package_id})).assignments) if (a.scope === 'user' && a.target === ids.ben) await qm('admin', 'unassign*Package', {assignment_id: a.id});
await c.json('sync');
const empty = await c.json('check');
const left = empty.places.flatMap(p => p.skills.filter(s => packages.some(x => s.name.startsWith(x.name + ':'))).map(s => s.path));
check('nothing is left when the packages are taken away', left.length === 0, left.join('\n'));

/** By hash, every skill of the source as each agent has it on disk; and by asking each real command what it lists. */
async function verify(when) {
  const want = new Map(skills.map(([p, s]) => [`${p}:${s}`, plainHash(readTree(join(source, 'plugins', p, 'skills', s)), p, s)]));
  const seen = await c.json('check');
  for (const place of seen.places) {
    const own = new Map(place.skills.map(s => [s.name, s.path]));
    const by = have.flatMap(p => p.places.filter(x => x.agent === place.agent && /Reads the copy/.test(x.note)).map(() => p.name));
    const need = [...want.keys()].filter(k => place.agent !== 'claude' || !k.startsWith('claude:'));
    const ok = need.filter(k => { if (by.includes(k.split(':')[0])) return true; const at = own.get(k); if (!at) return false; const [p, s] = k.split(':'); return plainHash(readTree(at.replace('~', c.home)), p, s) === want.get(k); });
    check(`${place.title}: ${ok.length} of ${need.length} skills by hash${when}`, ok.length === need.length, `${need.filter(k => own.has(k)).length} own copies, ${need.length - need.filter(k => own.has(k)).length} read from another agent's folder${need.length === ok.length ? '' : '; missing: ' + need.filter(k => !ok.includes(k)).join(', ')}`);
  }
  const env = {HOME: c.home, PATH: c.env.PATH, TERM: 'dumb', NO_COLOR: '1'}, bin = n => c.env[`QM_${n}_BIN`];
  const ask = async (n, args, title, find) => { if (!bin(n)) { check(`${title}: its command is not on this computer, so nobody asked it`, true); return; } const r = await run(bin(n), args, {env, cwd: c.home}); const missing = find(r.out); check(title + when, missing.length === 0, missing.length ? 'not listed: ' + missing.map(x => [x].flat().join(':')).join(', ') : 'all of them'); };
  const named = text => skills.filter(([p, s]) => !new RegExp(`(?:^|[^a-z0-9-])${p}[:-]${s}(?![a-z0-9-])`).test(text));
  await Promise.all([
    ask('CLAUDE', ['plugin', 'list', '--json'], 'claude lists every plugin without an error', out => { const list = JSON.parse(out); return packages.filter(p => p.name !== 'claude' && !list.some(x => x.id === `${p.name}@quartermaster` && x.enabled && !x.errors?.length)).map(p => p.name); }),
    ask('CODEX', ['debug', 'prompt-input', 'hello'], 'codex lists every skill', named),
    ask('AGY', ['plugin', 'list', '--json'], 'agy lists every skill', out => { const list = JSON.parse(out); return skills.filter(([p, s]) => !list.some(x => x.name === p && x.enabled && x.skills?.includes(s))); }),
    ask('GROK', ['inspect', '--json'], 'grok lists every skill', out => { const all = JSON.stringify(JSON.parse(out)); return skills.filter(([p, s]) => !new RegExp(`plugins/(?:[^"]*/)?${p}[^"/]*(?:/[^"]*)?/skills/${s}[/"]|"${p}:${s}"`).test(all)); }),
    ask('MUSE', ['skills', 'list', '--json'], 'muse lists every skill', named),
  ]);
}
console.log('HOME of this computer:', c.home);
finish();
