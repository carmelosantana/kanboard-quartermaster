// The thin slice: one package, one person with two computers, Claude Code and Codex.
import {ALL, Computer, check, finish, people, qm, refused} from './kit.mjs';

const ids = await people();
const skill = text => `---\nname: prune\ndescription: How to prune.\n---\n${text}\n`;
const made = await qm('admin', 'create*Package', {name: 'slice' + Date.now() % 100000, files: {'skills/prune/SKILL.md': skill('First')}});
const id = made.package.id, name = made.package.name;
await qm('admin', 'release*Version', {package_id: id, version: 1});
await qm('admin', 'assign*Package', {package_id: id, scope: 'user', target: ids.ben});
const a = new Computer('ben-desk', ['claude', 'codex']), b = new Computer('ben-laptop', ['codex']);
for (const c of [a, b]) await c.enrol('ben');
check('nothing arrives without a yes', (await a.json('sync')).waiting.packages[0]?.name === name && a.read('.codex/skills', name + '-prune/SKILL.md') === null);
const w = (await qm('ben', 'get*Waiting')).packages.find(p => p.package_id === id);
await qm('ben', 'decide*Version', {package_id: id, version: w.version, tree: w.tree, accept: true});
for (const c of [a, b]) { const r = await c.qm('sync'); check(`${c.name} installs it`, c.read('.codex/skills', name + '-prune/SKILL.md')?.includes('First'), r.out.trim() + r.err); }
const again = await a.json('sync');
check('a second run changes nothing', again.changed.length === 0, JSON.stringify(again.traffic));
check('an agent cannot accept', await refused(qm('robo', 'decide*Version', {package_id: id, version: 1, tree: w.tree, accept: true})));
const mine = await qm('ben', 'get*Devices');
check('both computers are shown', mine.devices.filter(d => d.packages.some(p => p.name === name && p.state === 'current')).length >= 2, mine.devices.map(d => `${d.name}: ${d.packages.map(p => p.name + ' ' + p.state + ' ' + p.places.map(x => x.agent + ' ' + x.state + ' ' + x.note)).join(', ')}`).join('\n'));
finish();
