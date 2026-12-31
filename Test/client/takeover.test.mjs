import assert from 'node:assert/strict';
import {spawnSync} from 'node:child_process';
import {existsSync, mkdirSync, symlinkSync} from 'node:fs';
import {join} from 'node:path';
import test from 'node:test';
import {VERSION} from '../../client/lib/client.mjs';
import {Env} from '../../client/lib/env.mjs';
import {readTree, treeHash} from '../../client/lib/files.mjs';
import {timer} from '../../client/lib/timer.mjs';
import {computer, fakeBoard, get, put, skill} from './kit.mjs';

const PACK = {'skills/prune/SKILL.md': skill('prune', 'Run ${CLAUDE_PLUGIN_ROOT}/x.sh'), 'skills/graft/SKILL.md': skill('graft'), 'x.sh': 'echo'};
const old = (name, text) => skill(name, text).replace(`name: ${name}`, `name: orchard-${name}`);

/** A computer as the old installer leaves it. */
async function before(t) {
  const board = await fakeBoard(t), c = await computer(board, {agents: ['claude', 'codex', 'opencode']});
  put(c.home, {
    '.codex/skills/orchard-prune/SKILL.md': old('prune', 'Run /home/x/marketplace/plugins/orchard/x.sh'), '.codex/skills/orchard-graft/SKILL.md': old('graft', 'My own words'), '.codex/skills/other/SKILL.md': skill('other'),
    '.claude/plugins/installed_plugins.json': JSON.stringify({version: 2, plugins: {'orchard@carmelosantana': [{scope: 'user', version: '1'}]}}), '.claude/settings.json': JSON.stringify({enabledPlugins: {'orchard@carmelosantana': true}}),
  });
  board.give('orchard', PACK);
  await c.client.sync();
  return {board, c};
}

test('taking over lists first, keeps a copy, and leaves what nobody can name', async t => {
  const {board, c} = await before(t);
  const was = treeHash(readTree(c.home));
  const {rows} = await c.client.takeover();
  assert.deepEqual(rows.map(r => [r.agent, r.what.split('/').at(-1), r.take, r.same]).sort(), [['claude', 'orchard@carmelosantana', true, false], ['codex', 'orchard-graft', false, false], ['codex', 'orchard-prune', true, true]]);
  assert.equal(treeHash(readTree(c.home)), was, 'a list changes nothing');
  const codex = await c.client.takeover({agents: ['codex'], apply: true});
  assert.deepEqual([codex.applied.length, /uninstall/.test(c.calls())], [1, false], 'one agent at a time');
  assert.match(get(c.home, '.codex/skills/orchard-prune/SKILL.md'), /market\/plugins\/orchard\/x\.sh/);
  assert.match(get(c.home, '.codex/skills/orchard-graft/SKILL.md'), /My own words/);
  await c.client.takeover({apply: true, changed: true});
  assert.match(get(c.home, '.codex/skills/orchard-graft/SKILL.md'), /Do it well/);
  assert.match(c.said.join('\n'), /copy is in ~\/.*kept\/takeover-[^/]+\/codex\/orchard-graft/);
  assert.match(get(c.home, '.local/share/quartermaster/kept', c.said.join('\n').match(/takeover-[0-9-]+/)[0], 'codex/orchard-graft/SKILL.md'), /My own words/);
  assert.match(c.calls(), /claude plugin uninstall orchard@carmelosantana --scope user\n(?:.*\n)*claude plugin install orchard@quartermaster/);
  assert.equal(get(c.home, '.codex/skills/other/SKILL.md'), skill('other'));
  assert.equal(board.state('orchard').state, 'current');
  assert.deepEqual((await c.client.takeover()).rows, []);
});

test('nothing is taken over while the old installer still runs by itself', async t => {
  const {c} = await before(t);
  put(c.home, {'.config/systemd/user/timers.target.wants/skills-sync.timer': ''});
  assert.equal((await c.client.takeover()).timer, true);
  await assert.rejects(c.client.takeover({apply: true}), /still runs every 15 minutes/);
  assert.match(get(c.home, '.codex/skills/orchard-graft/SKILL.md'), /My own words/);
});

test('links the old installer put into a checkout are replaced', async t => {
  const board = await fakeBoard(t), c = await computer(board);
  put(c.home, {'market/plugins/orchard/skills/prune/SKILL.md': skill('prune')});
  mkdirSync(join(c.home, 'work/.git'), {recursive: true});
  mkdirSync(join(c.home, 'work/.claude/skills'), {recursive: true});
  symlinkSync(join(c.home, 'market/plugins/orchard/skills/prune'), join(c.home, 'work/.claude/skills/prune'));
  board.give('orchard', PACK, {project: 7, projectName: 'Orchard'});
  c.client.link(7, join(c.home, 'work'));
  await c.client.sync();
  assert.deepEqual((await c.client.takeover()).rows.map(r => [r.agent, r.take]), [['checkout', true]]);
  await c.client.takeover({apply: true});
  assert.match(get(c.home, 'work/.claude/skills/prune/SKILL.md'), /scoped\/7\/orchard\/x\.sh/);
  assert.ok(existsSync(join(c.home, 'market/plugins/orchard/skills/prune/SKILL.md')), 'only the link went');
});

test('a computer can want a word of its own before anything new', async t => {
  const board = await fakeBoard(t), c = await computer(board);
  board.give('orchard', PACK);
  c.client.confirm(true);
  await c.client.sync();
  assert.equal(existsSync(join(c.home, '.codex/skills')), false);
  assert.match(board.state('orchard').note, /quartermaster allow orchard/);
  await c.client.sync({allow: 'orchard'});
  assert.equal(board.state('orchard').state, 'current');
  board.give('orchard', {...PACK, 'skills/graft/SKILL.md': skill('graft', 'Second')}, {version: 2});
  await c.client.sync();
  assert.deepEqual([board.state('orchard').state, /Second/.test(get(c.home, '.codex/skills/orchard-graft/SKILL.md'))], ['behind', false]);
  await c.client.sync({allow: 'orchard'});
  assert.match(get(c.home, '.codex/skills/orchard-graft/SKILL.md'), /Second/);
});

test('the timer is a few small files, and off takes them away', async t => {
  const c = await computer(await fakeBoard(t));
  const on = await timer(c.client.env, 'on', {minutes: 30});
  assert.equal(on.files.length, 3);
  assert.ok(get(on.files[0]).includes(`ExecStart="/bin/sh" "${on.files[2]}" sync --quiet`), get(on.files[0]));
  assert.match(get(on.files[2]), /command -v node/, 'it finds Node again after an update');
  assert.equal(spawnSync('/bin/sh', [on.files[2], 'version'], {env: {HOME: c.home, PATH: process.env.PATH}, encoding: 'utf8'}).stdout.trim(), VERSION);
  assert.match(get(on.files[1]), /OnUnitActiveSec=30min/);
  assert.equal((await timer(c.client.env, 'status')).on, true);
  await timer(c.client.env, 'off');
  assert.deepEqual(on.files.map(f => existsSync(f)), [false, false, false]);
  const mac = new Env({env: c.vars, platform: 'darwin'}), plist = await timer(mac, 'on');
  assert.ok(get(plist.files[0]).includes(`<string>/bin/sh</string><string>${plist.files[1]}</string><string>sync</string><string>--quiet</string>`), get(plist.files[0]));
  assert.equal((await timer(mac, 'off')).on, false);
});
