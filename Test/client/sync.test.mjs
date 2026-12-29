import assert from 'node:assert/strict';
import fs, {appendFileSync, cpSync, existsSync, mkdirSync, readdirSync, rmSync, writeFileSync} from 'node:fs';
import {syncBuiltinESMExports} from 'node:module';
import {join} from 'node:path';
import test from 'node:test';
import {readTree, treeHash} from '../../client/lib/files.mjs';
import {computer, fakeBoard, get, put, skill, temp} from './kit.mjs';

const market = (c, ...path) => join(c.home, '.local/share/quartermaster/market/plugins', ...path);
const PACK = {'skills/prune/SKILL.md': skill('prune', 'Run ${CLAUDE_PLUGIN_ROOT}/scripts/cut.sh, then see ../graft/SKILL.md.'), 'skills/graft/SKILL.md': skill('graft'), 'scripts/cut.sh': ['#!/bin/sh\necho cut\n', true]};
const leftovers = home => { const out = []; const walk = d => { for (const e of readdirSync(d, {withFileTypes: true})) { if (e.name === '.quartermaster-stage') out.push(join(d, e.name)); else if (e.isDirectory()) walk(join(d, e.name)); } }; walk(home); return out; };

test('a package reaches Claude Code and Codex, and a second run changes nothing', async t => {
  const board = await fakeBoard(t), c = await computer(board);
  board.give('orchard', PACK);
  const first = await c.client.sync();
  assert.deepEqual(first.changed, [{name: 'orchard', version: 1}]);
  const root = market(c, 'orchard');
  assert.match(get(root, 'skills/prune/SKILL.md'), new RegExp(`Run ${root}/scripts/cut.sh`));
  assert.match(JSON.parse(get(root, '.claude-plugin/plugin.json')).version, /^0\.0\.0\+qm\.[0-9a-f]{8}$/);
  const flat = get(c.home, '.codex/skills/orchard-prune/SKILL.md');
  assert.match(flat, /^name: orchard-prune$/m);
  assert.match(flat, /then see \.\.\/orchard-graft\/SKILL\.md/, 'a link to the skill beside it still leads there');
  assert.ok(readTree(root).get('scripts/cut.sh').x, 'the executable bit arrives');
  assert.equal(JSON.parse(get(c.home, '.claude/settings.json')).enabledPlugins['orchard@quartermaster'], true);
  assert.equal(board.state('orchard').state, 'current');
  assert.deepEqual(board.state('orchard').places.map(p => [p.agent, p.state]), [['claude', 'current'], ['codex', 'current']]);
  const before = treeHash(readTree(c.home)), calls = c.calls(), reports = board.reports.length;
  const second = await c.client.sync();
  assert.deepEqual([second.changed, second.traffic.map(x => x.what)], [[], ['check']]);
  assert.deepEqual([c.calls(), board.reports.length, leftovers(c.home)], [calls, reports, []]);
  assert.equal(treeHash(readTree(c.home)), before);
});

test('a new version replaces the old one whole, and undo goes back until the next one', async t => {
  const board = await fakeBoard(t), c = await computer(board);
  const one = board.give('orchard', PACK);
  await c.client.sync();
  board.give('orchard', {'skills/prune/SKILL.md': skill('prune', 'Second.')}, {version: 2});
  await c.client.sync();
  assert.match(get(c.home, '.codex/skills/orchard-prune/SKILL.md'), /Second/);
  assert.equal(existsSync(join(c.home, '.codex/skills/orchard-graft')), false, 'a skill that left the package leaves the computer');
  assert.equal(existsSync(market(c, 'orchard', 'scripts')), false);
  assert.match(c.calls(), /claude plugin update orchard@quartermaster/);
  await c.client.sync({undo: 'orchard'});
  assert.match(get(c.home, '.codex/skills/orchard-prune/SKILL.md'), /then see/);
  assert.deepEqual([board.state('orchard').state, board.state('orchard').tree], ['behind', one]);
  await c.client.sync();
  assert.match(get(c.home, '.codex/skills/orchard-prune/SKILL.md'), /then see/, 'the next run does not bring it back');
  board.give('orchard', {'skills/prune/SKILL.md': skill('prune', 'Third.')}, {version: 3});
  await c.client.sync();
  assert.match(get(c.home, '.codex/skills/orchard-prune/SKILL.md'), /Third/);
  assert.equal(board.state('orchard').state, 'current');
});

test('two computers of one person each get their own copy', async t => {
  const board = await fakeBoard(t), a = await computer(board), b = await computer(board, {agents: ['codex']});
  board.give('orchard', PACK);
  await Promise.all([a.client.sync(), b.client.sync()]);
  for (const c of [a, b]) assert.match(get(c.home, '.codex/skills/orchard-graft/SKILL.md'), /name: orchard-graft/);
  assert.equal(existsSync(join(b.home, '.claude')), false);
});

test('an edited copy stays, stands still, and comes back in the package\'s own words', async t => {
  const board = await fakeBoard(t), c = await computer(board);
  board.give('orchard', PACK);
  await c.client.sync();
  const file = join(c.home, '.codex/skills/orchard-prune/SKILL.md'), mine = get(file).replace('How to prune.', 'How to prune old trees.') + 'And read ../orchard-graft/SKILL.md again.\n';
  writeFileSync(file, mine);
  await c.client.sync();
  assert.equal(get(file), mine);
  assert.deepEqual([board.state('orchard').state, board.state('orchard').places.find(p => p.agent === 'codex').state], ['edited', 'edited']);
  board.give('orchard', {...PACK, 'skills/graft/SKILL.md': skill('graft', 'Newer.')}, {version: 2});
  await c.client.sync();
  assert.equal(get(file), mine);
  assert.equal(board.state('orchard').state, 'conflict');
  assert.doesNotMatch(get(c.home, '.codex/skills/orchard-graft/SKILL.md'), /Newer/, 'no half of the package moves on');
  const {changes, clash} = c.client.edits('orchard');
  assert.deepEqual([[...changes.keys()], clash], [['skills/prune/SKILL.md'], []]);
  assert.equal(changes.get('skills/prune/SKILL.md').bytes.toString(), PACK['skills/prune/SKILL.md'].replace('How to prune.', 'How to prune old trees.') + 'And read ../graft/SKILL.md again.\n');
  await c.client.sync({restore: 'orchard'});
  assert.match(get(c.home, '.codex/skills/orchard-graft/SKILL.md'), /Newer/);
  assert.equal(board.state('orchard').state, 'current');
  const kept = join(c.home, '.local/share/quartermaster/kept');
  assert.equal(get(kept, readdirSync(kept)[0], '1-orchard-prune/SKILL.md'), mine, 'what they wrote is still somewhere');
});

test('restore puts a copy back also when there is no newer version', async t => {
  const board = await fakeBoard(t), c = await computer(board);
  board.give('orchard', PACK);
  await c.client.sync();
  const flat = join(c.home, '.codex/skills/orchard-prune'), root = market(c, 'orchard'), was = [flat, root].map(d => treeHash(readTree(d)));
  for (const d of [flat, join(root, 'skills/graft')]) { appendFileSync(join(d, 'SKILL.md'), 'Mine.\n'); writeFileSync(join(d, 'more.md'), 'Mine too.\n'); }
  await c.client.sync();
  assert.equal(board.state('orchard').state, 'edited');
  await c.client.sync({restore: 'orchard'});
  assert.deepEqual([flat, root].map(d => treeHash(readTree(d))), was);
  await c.client.sync();
  assert.equal(board.state('orchard').state, 'current', 'and the next run sees no edit');
  const kept = join(c.home, '.local/share/quartermaster/kept');
  assert.match(get(kept, readdirSync(kept)[0], '1-orchard/skills/graft/more.md') ?? get(kept, readdirSync(kept)[0], '2-orchard/skills/graft/more.md'), /Mine too/);
});

test('a folder that cannot be renamed, because an image brought it, is replaced all the same', async t => {
  // Overlayfs answers EXDEV for a folder of its lower layer: a USB stick that forgets, a container with skills in its image.
  const board = await fakeBoard(t), c = await computer(board);
  board.give('orchard', PACK);
  await c.client.sync();
  const real = fs.renameSync, refused = [];
  fs.renameSync = (from, to) => {
    if (to.includes('.quartermaster-stage') && fs.lstatSync(from).isDirectory()) { refused.push(from); throw Object.assign(new Error('EXDEV: cross-device link not permitted'), {code: 'EXDEV'}); }
    return real(from, to);
  };
  syncBuiltinESMExports();
  t.after(() => { fs.renameSync = real; syncBuiltinESMExports(); });
  board.give('orchard', {...PACK, 'skills/prune/SKILL.md': skill('prune', 'Newer.')}, {version: 2});
  await c.client.sync();
  assert.ok(refused.length > 1);
  assert.match(get(c.home, '.codex/skills/orchard-prune/SKILL.md'), /Newer/);
  assert.match(get(market(c, 'orchard'), 'skills/prune/SKILL.md'), /Newer/);
  await c.client.sync({undo: 'orchard'});
  assert.doesNotMatch(get(c.home, '.codex/skills/orchard-prune/SKILL.md'), /Newer/);
  c.client.env.env.QM_CRASH_AT = 'between';
  await assert.rejects(c.client.sync({resume: 'orchard'}), /Stopped on purpose/);
  delete c.client.env.env.QM_CRASH_AT;
  await c.client.sync();
  assert.match(get(c.home, '.codex/skills/orchard-prune/SKILL.md'), /Newer/);
  board.take(1);
  await c.client.sync();
  assert.deepEqual([existsSync(market(c, 'orchard')), existsSync(join(c.home, '.codex/skills/orchard-prune')), leftovers(c.home)], [false, false, []]);
});

test('every file is on the disk before its folder goes into place, and that before it is written down', async t => {
  // Without it a power cut leaves empty files that look like someone's edit.
  const board = await fakeBoard(t), c = await computer(board, {agents: ['claude', 'codex']});
  const real = {openSync: fs.openSync, fsyncSync: fs.fsyncSync, closeSync: fs.closeSync, renameSync: fs.renameSync}, open = new Map(), safe = new Set(), waiting = new Set(), late = [];
  let placed = 0;
  fs.openSync = (path, ...more) => { const h = real.openSync(path, ...more); open.set(h, String(path)); return h; };
  fs.closeSync = h => { open.delete(h); return real.closeSync(h); };
  fs.fsyncSync = h => { safe.add(open.get(h)); waiting.delete(open.get(h)); return real.fsyncSync(h); };
  fs.renameSync = (from, to) => {
    if (from.includes('.quartermaster-stage')) {
      placed++;
      const walk = d => { if (!safe.has(d)) late.push(`folder ${d}`); for (const e of readdirSync(d, {withFileTypes: true})) e.isDirectory() ? walk(join(d, e.name)) : safe.has(join(d, e.name)) || late.push(`file ${e.name}`); };
      walk(from);
      waiting.add(join(to, '..'));
    }
    if (to.endsWith('lock.json')) for (const d of waiting) late.push(`written down before ${d}`);
    return real.renameSync(from, to);
  };
  syncBuiltinESMExports();
  t.after(() => { Object.assign(fs, real); syncBuiltinESMExports(); });
  board.give('orchard', PACK);
  board.give('ladder', {'.codex-plugin/plugin.json': '{"name":"ladder","skills":"./skills/"}', 'skills/climb/SKILL.md': skill('climb')}, {id: 2});
  await c.client.sync();
  assert.ok(placed >= 4);
  assert.deepEqual(late, []);
  const copy = join(c.home, '.codex/plugins/cache/quartermaster/ladder/local/skills/climb/SKILL.md');
  assert.ok(existsSync(copy) && safe.has(copy), 'also the copy that Codex made');
});

test('what is not ours is left alone and reported', async t => {
  const board = await fakeBoard(t), c = await computer(board);
  put(c.home, {'.codex/skills/orchard-prune/SKILL.md': 'My own'});
  board.give('orchard', PACK);
  await c.client.sync();
  await c.client.sync();
  assert.equal(get(c.home, '.codex/skills/orchard-prune/SKILL.md'), 'My own');
  assert.match(get(c.home, '.codex/skills/orchard-graft/SKILL.md'), /graft/, 'the rest arrives');
  const place = board.state('orchard').places.find(p => p.agent === 'codex');
  assert.equal(place.state, 'unsupported');
  assert.match(place.note, /not from Quartermaster: ~\/\.codex\/skills\/orchard-prune/);
  board.take(1);
  await c.client.sync();
  assert.equal(get(c.home, '.codex/skills/orchard-prune/SKILL.md'), 'My own', 'also when the package leaves');
  assert.equal(existsSync(join(c.home, '.codex/skills/orchard-graft')), false);
});

test('the same plugin from another marketplace is not doubled', async t => {
  const board = await fakeBoard(t), c = await computer(board, {agents: ['claude']});
  put(c.home, {'.claude/plugins/installed_plugins.json': JSON.stringify({version: 2, plugins: {'orchard@carmelosantana': [{scope: 'user'}]}}), '.claude/settings.json': JSON.stringify({enabledPlugins: {'orchard@carmelosantana': true}})});
  board.give('orchard', PACK);
  await c.client.sync();
  assert.equal(c.calls(), '');
  assert.match(board.state('orchard').places[0].note, /orchard@carmelosantana/);
});

test('what a person removed by hand stays away until they ask for it', async t => {
  const board = await fakeBoard(t), c = await computer(board);
  board.give('orchard', PACK);
  await c.client.sync();
  rmSync(join(c.home, '.codex/skills/orchard-prune'), {recursive: true});
  await c.client.sync();
  assert.equal(existsSync(join(c.home, '.codex/skills/orchard-prune')), false);
  const place = board.state('orchard').places.find(p => p.agent === 'codex');
  assert.deepEqual([place.state, /removed it here/.test(place.note)], ['edited', true]);
  await c.client.sync({restore: 'orchard'});
  assert.ok(existsSync(join(c.home, '.codex/skills/orchard-prune')));
  rmSync(market(c, 'orchard'), {recursive: true});
  await c.client.sync();
  assert.ok(existsSync(market(c, 'orchard', 'skills/prune/SKILL.md')), 'the folder of the client itself is simply repaired');
});

test('a package leaves only on a whole answer', async t => {
  const board = await fakeBoard(t), c = await computer(board);
  board.give('orchard', PACK);
  await c.client.sync();
  board.take(1);
  board.partial = true;
  const r = await c.client.sync();
  assert.match(r.away, /only a part/);
  assert.ok(existsSync(join(c.home, '.codex/skills/orchard-prune')));
  board.partial = false;
  await c.client.sync();
  assert.equal(existsSync(join(c.home, '.codex/skills/orchard-prune')), false);
  assert.equal(existsSync(market(c, 'orchard')), false);
  assert.match(c.calls(), /claude plugin uninstall orchard@quartermaster/);
  assert.deepEqual(board.last().packages, []);
});

test('an edited copy stays also when the package leaves', async t => {
  const board = await fakeBoard(t), c = await computer(board);
  board.give('orchard', PACK);
  await c.client.sync();
  writeFileSync(join(c.home, '.codex/skills/orchard-prune/mine.md'), 'x');
  board.take(1);
  await c.client.sync();
  assert.ok(existsSync(join(c.home, '.codex/skills/orchard-prune/mine.md')));
  assert.deepEqual([board.last().packages[0].state, /no longer have/.test(board.last().packages[0].note)], ['edited', true]);
});

test('a board that went back in time is stopped', async t => {
  const board = await fakeBoard(t), c = await computer(board);
  board.give('orchard', PACK);
  board.give('orchard', PACK, {version: 2});
  await c.client.sync();
  board.number = 1;
  board.entries = [];
  await assert.rejects(c.client.sync(), /went back in time/);
  assert.ok(existsSync(join(c.home, '.codex/skills/orchard-prune')));
  board.number = 2;
  board.salt = 'another history';
  await assert.rejects(c.client.sync(), /went back in time/, 'the same number with another list');
  await c.client.sync({acceptOlder: true});
  assert.equal(existsSync(join(c.home, '.codex/skills/orchard-prune')), false);
});

test('a board that is away leaves everything as it is', async t => {
  const board = await fakeBoard(t), c = await computer(board);
  board.give('orchard', PACK);
  await c.client.sync();
  const before = treeHash(readTree(join(c.home, '.codex')));
  board.down = true;
  const r = await c.client.sync();
  assert.match(r.away, /does not answer/);
  assert.equal(treeHash(readTree(join(c.home, '.codex'))), before);
  assert.equal(r.packages[0].state, 'current');
});

test('one wrong byte is refused, and only that package waits', async t => {
  const board = await fakeBoard(t), c = await computer(board);
  board.give('orchard', PACK);
  board.give('harbour', {'skills/moor/SKILL.md': skill('moor', 'Moor well.')}, {id: 2});
  board.spoil = board.entries.find(e => e.name === 'harbour') && board.trees[board.entries.find(e => e.name === 'harbour').install.tree][0][3];
  await c.client.sync();
  assert.equal(existsSync(join(c.home, '.codex/skills/harbour-moor')), false);
  assert.ok(existsSync(join(c.home, '.codex/skills/orchard-prune')));
  assert.deepEqual([board.state('harbour').state, /other contents/.test(board.state('harbour').note)], ['failed', true]);
  board.spoil = null;
  await c.client.sync();
  assert.ok(existsSync(join(c.home, '.codex/skills/harbour-moor')));
  assert.equal(board.state('harbour').state, 'current');
});

test('a list that names a way out of the folder is refused', async t => {
  const board = await fakeBoard(t), c = await computer(board);
  board.give('orchard', {'skills/prune/SKILL.md': skill('prune'), '../../evil.sh': 'x'});
  await c.client.sync();
  assert.deepEqual([board.state('orchard').state, existsSync(market(c, 'orchard'))], ['failed', false]);
  const tree = board.give('orchard', PACK, {version: 2});
  board.trees[tree] = [...board.trees[tree], ['skills/extra/SKILL.md', false, 1, board.trees[tree][0][3]]];
  await c.client.sync();
  assert.match(board.state('orchard').note, /does not match/);
});

for (const point of ['staging:2', 'journal', 'between', 'swapped', 'between:2', 'locked', 'tool']) test(`cut short at "${point}", the next run repairs it`, async t => {
  const board = await fakeBoard(t), c = await computer(board);
  board.give('orchard', PACK);
  await c.client.sync();
  board.give('orchard', {'skills/prune/SKILL.md': skill('prune', 'Second.'), 'skills/new/SKILL.md': skill('new')}, {version: 2});
  c.client.env.env.QM_CRASH_AT = point;
  await c.client.sync().then(() => assert.fail('it did not stop'), e => assert.match(e.message, /Stopped on purpose/));
  delete c.client.env.env.QM_CRASH_AT;
  const next = await c.again();
  await next.client.sync();
  assert.match(get(c.home, '.codex/skills/orchard-prune/SKILL.md'), /Second/);
  assert.match(get(market(c, 'orchard'), 'skills/prune/SKILL.md'), /Second/);
  assert.ok(existsSync(join(c.home, '.codex/skills/orchard-new')));
  assert.equal(existsSync(join(c.home, '.codex/skills/orchard-graft')), false);
  assert.deepEqual([board.state('orchard').state, leftovers(c.home), existsSync(join(c.home, '.local/share/quartermaster/journal.json'))], ['current', [], false]);
  const fresh = await computer(board);
  await fresh.client.sync();
  const plain = home => treeHash(new Map([...readTree(join(home, '.codex'))].map(([p, f]) => [p, {...f, bytes: Buffer.from(f.bytes.toString().replaceAll(home, '~'))}])));
  assert.equal(plain(c.home), plain(fresh.home), 'the same as on a computer where nothing went wrong');
});

test('a package can stay out of an agent, and leaves when that is decided later', async t => {
  const board = await fakeBoard(t), c = await computer(board);
  board.give('orchard', PACK);
  await c.client.sync();
  board.give('orchard', PACK, {version: 1, agents: {only: [], not: ['claude']}});
  await c.client.sync();
  assert.match(c.calls(), /claude plugin uninstall orchard@quartermaster/);
  assert.deepEqual(board.state('orchard').places.map(p => p.agent), ['codex']);
});

test('a package with a Codex manifest goes in as a plugin, and its hooks wait there', async t => {
  const board = await fakeBoard(t), c = await computer(board, {agents: ['codex']});
  board.give('orchard', {...PACK, '.codex-plugin/plugin.json': '{"name":"orchard","skills":"./skills/","hooks":"./hooks/codex.json"}', 'hooks/hooks.json': '{}', 'commands/go.md': 'Go'});
  await c.client.sync();
  assert.ok(get(c.home, '.codex/plugins/cache/quartermaster/orchard/local/skills/prune/SKILL.md'));
  assert.equal(existsSync(join(c.home, '.codex/skills')), false, 'not a second time as flat copies');
  const place = board.state('orchard').places[0];
  assert.match(place.note, /Not for this agent: slash commands/);
  assert.match(place.note, /only after you trust them/);
  writeFileSync(join(c.home, '.codex/plugins/cache/quartermaster/orchard/local/skills/prune/SKILL.md'), skill('prune', 'Mine.'));
  await c.client.sync();
  assert.equal(board.state('orchard').state, 'edited');
  assert.equal(c.client.edits('orchard').changes.get('skills/prune/SKILL.md').bytes.toString(), skill('prune', 'Mine.'));
  await c.client.sync({restore: 'orchard'});
  assert.equal(board.state('orchard').state, 'current');
  board.take(1);
  await c.client.sync();
  assert.equal(existsSync(join(c.home, '.codex/plugins/cache/quartermaster/orchard')), false);
});

test('a package of a project goes only into its checkouts', async t => {
  const board = await fakeBoard(t), c = await computer(board);
  const at = join(c.home, 'work/orchard');
  mkdirSync(join(at, 'api/.git/info'), {recursive: true});
  mkdirSync(join(at, '.git'), {recursive: true});
  mkdirSync(join(at, '.git/worktrees/tree'), {recursive: true});
  writeFileSync(join(at, '.git/worktrees/tree/commondir'), '../..\n');
  put(c.home, {'work/orchard/trees/one/.git': `gitdir: ${at}/.git/worktrees/tree\n`, 'work/orchard/api/.git/info/exclude': 'mine\n', 'work/orchard/api/.claude/skills/graft/SKILL.md': 'of the repo'});
  board.give('orchard', PACK, {project: 7, projectName: 'Orchard'});
  await c.client.sync();
  assert.equal(board.state('orchard').state, 'unsupported');
  assert.match(board.state('orchard').places[0].note, /quartermaster link 7/);
  c.client.link(7, at);
  await c.client.sync();
  for (const place of ['', 'api/', 'trees/one/']) assert.match(get(at, place, '.agents/skills/prune/SKILL.md'), /name: prune\n/, place);
  assert.equal(get(at, 'api/.claude/skills/graft/SKILL.md'), 'of the repo');
  assert.equal(existsSync(join(c.home, '.codex/skills')), false);
  assert.doesNotMatch(get(c.home, '.local/share/quartermaster/market/.claude-plugin/marketplace.json'), /orchard/);
  assert.match(get(at, 'api/.git/info/exclude'), /^mine\n# Quartermaster[^\n]*\n\/\.agents\/skills\/graft\n\/\.agents\/skills\/prune\n\/\.claude\/skills\/prune\n/);
  assert.match(get(at, '.git/info/exclude'), /\/\.claude\/skills\/prune/);
  board.take(1, 7);
  await c.client.sync();
  assert.equal(existsSync(join(at, '.agents/skills/prune')), false);
  assert.equal(get(at, 'api/.git/info/exclude'), 'mine\n');
  assert.equal(get(at, 'api/.claude/skills/graft/SKILL.md'), 'of the repo');
});

test('agents without a plugin format get flat copies, and nobody gets a skill twice', async t => {
  const board = await fakeBoard(t);
  const all = await computer(board, {agents: ['claude', 'codex', 'cursor', 'grok', 'muse', 'opencode', 'pi']});
  board.give('orchard', PACK);
  await all.client.sync();
  const by = Object.fromEntries(board.state('orchard').places.map(p => [p.agent, p]));
  assert.match(by.grok.note, /Reads the copy in ~\/\.claude/);
  assert.match(by.muse.note, /Reads the copy in ~\/\.codex\/skills/);
  assert.match(by.cursor.note, /Reads the copy in ~\/\.codex\/skills/);
  assert.equal(existsSync(join(all.home, '.cursor/skills')), false);
  for (const place of ['.config/opencode/skills', '.pi/agent/skills']) assert.ok(existsSync(join(all.home, place, 'orchard-prune/SKILL.md')), place);
  const alone = await computer(board, {agents: ['cursor', 'grok']});
  await alone.client.sync();
  assert.ok(existsSync(join(alone.home, '.cursor/skills/orchard-prune/SKILL.md')));
  assert.match(board.state('orchard').places.find(p => p.agent === 'grok').note, /grok command is not on this computer/);
});

test('leaving a board keeps what is installed unless told to clear', async t => {
  const board = await fakeBoard(t), c = await computer(board);
  board.give('orchard', PACK);
  await c.client.sync();
  await assert.rejects(c.client.enrol({url: 'https://other.example/', code: 'GOOD'}), /already belongs to tom/);
  await c.client.leave();
  assert.equal(c.client.enrolled(), false);
  assert.ok(existsSync(join(c.home, '.codex/skills/orchard-prune')));
  await c.client.enrol({url: board.url, code: 'GOOD'});
  await c.client.sync();
  assert.equal(board.state('orchard').state, 'current');
  await c.client.leave({clear: true});
  assert.equal(existsSync(join(c.home, '.codex/skills/orchard-prune')), false);
});

test('clearing tells Kanboard, and saves what was changed before it goes', async t => {
  const board = await fakeBoard(t), c = await computer(board);
  put(c.home, {'work/app/.git/info/exclude': 'mine\n', '.codex/skills/own/SKILL.md': skill('own')});
  board.give('orchard', PACK);
  board.give('harbour', {'skills/moor/SKILL.md': skill('moor')}, {id: 2, project: 7});
  c.client.link(7, join(c.home, 'work/app'));
  await c.client.sync();
  writeFileSync(join(c.home, '.codex/skills/orchard-prune/SKILL.md'), 'My words');
  const left = await c.client.leave({clear: true});
  assert.deepEqual([left.kept, left.told, board.asked.at(-1)], [['orchard'], true, 'leave']);
  assert.deepEqual(readdirSync(join(c.home, '.codex/skills')), ['own'], 'what was there before stays');
  assert.equal(existsSync(join(c.home, 'work/app/.agents/skills/moor')), false);
  assert.equal(get(c.home, 'work/app/.git/info/exclude'), 'mine\n');
  const kept = join(c.home, '.local/share/quartermaster/kept'), [one] = readdirSync(kept);
  assert.equal(get(kept, one, '1-orchard-prune/SKILL.md'), 'My words');
  assert.deepEqual([c.client.status().packages, c.client.status().waiting.packages, leftovers(c.home)], [[], [], []]);
});

test('a computer can leave a board that is away or has forgotten it', async t => {
  const board = await fakeBoard(t), c = await computer(board);
  board.down = true;
  assert.equal((await c.client.leave({clear: true})).told, false);
  board.down = false;
  await c.client.enrol({url: board.url, code: 'GOOD'});
  board.token = 'qmd_new';
  assert.deepEqual([(await c.client.leave({clear: true})).told, c.client.enrolled()], [true, false], 'it is off the list there already');
});

for (const clear of [true, false]) test(`nothing of one Kanboard is taken for another one's, ${clear ? 'cleared' : 'only left'}`, async t => {
  const one = await fakeBoard(t), two = await fakeBoard(t), c = await computer(one);
  mkdirSync(join(c.home, 'work/app'), {recursive: true});
  one.give('orchard', PACK);
  one.give('ladder', {'skills/climb/SKILL.md': skill('climb')}, {id: 3});
  one.give('hedge', {'skills/clip/SKILL.md': skill('clip')}, {id: 4, project: 7});
  c.client.link(7, join(c.home, 'work/app'));
  await c.client.sync();
  c.client.state.saveConfig({...c.client.state.config(), watch: [{folder: '~/work/secret', project: 7, only: [], commit: 'x'}]});
  writeFileSync(join(c.home, '.codex/skills/orchard-prune/SKILL.md'), 'My words');
  await c.client.leave({clear});
  // The same numbers, and one of the same names, mean other packages and projects here.
  two.give('harbour', {'skills/moor/SKILL.md': skill('moor')});
  two.give('orchard', {'skills/prune/SKILL.md': skill('prune', 'Of the other one.')}, {id: 9});
  two.give('beach', {'skills/dig/SKILL.md': skill('dig')}, {id: 5, project: 7});
  await c.client.enrol({url: two.url, code: 'GOOD', name: 'Laptop'});
  const r = await c.client.sync();
  assert.deepEqual(r.packages.map(p => [p.name, p.state]), [['beach', 'unsupported'], ['harbour', 'current'], ['orchard', 'current']]);
  assert.deepEqual(readdirSync(join(c.home, '.codex/skills')).sort(), ['harbour-moor', 'orchard-prune']);
  assert.match(get(c.home, '.codex/skills/orchard-prune/SKILL.md'), /Of the other one/);
  assert.equal(existsSync(join(c.home, 'work/app/.agents/skills/clip')), false, 'the folder was for a project of the first one');
  assert.deepEqual([r.warnings, c.client.state.config().watch], [[], undefined], 'a watched checkout is not sent somewhere else');
  const kept = join(c.home, '.local/share/quartermaster/kept');
  assert.equal(get(kept, readdirSync(kept)[0], '1-orchard-prune/SKILL.md'), 'My words');
  await assert.rejects(async () => c.client.edits('ladder'), /not installed/);
});

test('without an answer from the other Kanboard, what the first one gave stays', async t => {
  const one = await fakeBoard(t), two = await fakeBoard(t), c = await computer(one);
  one.give('orchard', PACK);
  await c.client.sync();
  await c.client.leave();
  await c.client.enrol({url: two.url, code: 'GOOD'});
  two.down = true;
  await c.client.sync();
  assert.ok(existsSync(join(c.home, '.codex/skills/orchard-prune')));
});

test('a computer that is connected again tells what it has at once', async t => {
  const board = await fakeBoard(t), c = await computer(board);
  board.give('orchard', PACK);
  await c.client.sync();
  await c.client.leave();
  board.token = 'qmd_test';
  board.reports.length = 0;
  c.client.connect({url: board.url, token: board.token, user: 'tom', device_id: 2});
  await c.client.sync();
  assert.equal(board.reports.length, 1);
});

test('an address without Quartermaster is told apart from one that sends you on', async t => {
  const board = await fakeBoard(t), c = await computer(board, {enrol: false});
  const enrol = () => c.client.enrol({url: board.url, code: 'GOOD'});
  board.sends = '/login';
  await assert.rejects(enrol, /has no Quartermaster plugin at this address/);
  board.sends = 'https://elsewhere.example/login';
  await assert.rejects(enrol, /sends this computer on to elsewhere\.example/);
  assert.equal(c.client.enrolled(), false);
});

test('status reads the disk and asks nobody', async t => {
  const board = await fakeBoard(t), c = await computer(board);
  board.give('orchard', PACK);
  board.give('harbour', PACK, {id: 2, yes: false});
  await c.client.sync();
  const asked = board.asked.length;
  put(c.home, {'.config/systemd/user/timers.target.wants/skills-sync.timer': ''});
  writeFileSync(join(c.home, '.codex/skills/orchard-graft/SKILL.md'), 'x');
  const s = c.client.status();
  assert.deepEqual([s.packages[0].state, s.waiting.packages.map(p => p.name), s.warnings.length, board.asked.length], ['edited', ['harbour'], 1, asked]);
});

test('a computer that was signed out says so until it is connected again, and keeps what it has', async t => {
  const board = await fakeBoard(t), c = await computer(board), was = board.token;
  board.give('orchard', PACK);
  await c.client.sync();
  assert.equal(c.client.status().signed_out, false);
  board.token = 'qmd_new';
  await assert.rejects(c.client.sync(), /not signed in/);
  assert.equal(c.client.status().signed_out, true);
  assert.match(get(c.home, '.codex/skills/orchard-prune/SKILL.md'), /then see/);
  await c.client.enrol({url: board.url, code: 'GOOD', name: 'desk'});
  assert.equal(c.client.status().signed_out, false);
  await c.client.sync();
  board.token = was;
  await assert.rejects(c.client.sync(), /not signed in/);
  board.token = 'qmd_new';
  await c.client.sync();
  assert.equal(c.client.status().signed_out, false, 'a board that knows it again is enough');
});

test('a no is told, so that nothing with a newer version passes for current', async t => {
  const board = await fakeBoard(t), c = await computer(board);
  board.give('orchard', PACK);
  await c.client.sync();
  board.give('orchard', {...PACK, 'notes.md': 'new'}, {version: 2, yes: false, no: true});
  const r = await c.client.sync();
  assert.deepEqual([r.packages[0].version, r.waiting.packages, r.waiting.declined.map(p => [p.name, p.version])], [1, [], [['orchard', 2]]]);
});

test('a copied home on another disk or a linked skills folder still works', async t => {
  const board = await fakeBoard(t), c = await computer(board, {agents: ['codex', 'cursor']});
  const shared = temp('shared');
  rmSync(shared, {recursive: true});
  mkdirSync(join(c.home, 'elsewhere/skills'), {recursive: true});
  const {symlinkSync} = await import('node:fs');
  symlinkSync(join(c.home, 'elsewhere/skills'), join(c.home, '.codex/skills'));
  board.give('orchard', PACK);
  await c.client.sync();
  assert.ok(existsSync(join(c.home, 'elsewhere/skills/orchard-prune/SKILL.md')));
  assert.deepEqual(leftovers(c.home), []);
  cpSync(c.home, shared, {recursive: true});
});
