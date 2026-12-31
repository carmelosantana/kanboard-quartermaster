import assert from 'node:assert/strict';
import {execFile} from 'node:child_process';
import {existsSync, readFileSync} from 'node:fs';
import {hostname} from 'node:os';
import {join} from 'node:path';
import test from 'node:test';
import {fileURLToPath} from 'node:url';
import {computer, fakeBoard, get, put, skill, temp} from './kit.mjs';

const file = fileURLToPath(new URL('../../client/quartermaster.mjs', import.meta.url));
export const cli = (vars, ...args) => new Promise(done => execFile(process.execPath, [file, ...args], {env: vars}, (e, out, err) => done({code: e?.code ?? 0, signal: e?.signal, out, err})));

test('from a code to installed skills on the command line', async t => {
  const board = await fakeBoard(t), c = await computer(board, {enrol: false});
  board.give('orchard', {'skills/prune/SKILL.md': skill('prune')});
  board.give('harbour', {'skills/moor/SKILL.md': skill('moor')}, {id: 2, yes: false});
  assert.equal((await cli(c.vars, 'sync')).code, 2);
  assert.match((await cli(c.vars, 'enrol', board.url, 'BAD')).err, /wrong, used or too old/);
  assert.match((await cli(c.vars, 'enrol', board.url, 'GOOD', '--name', 'Desk')).out, /belongs to tom/);
  const r = await cli(c.vars, 'sync');
  assert.deepEqual([r.code, r.err], [0, '']);
  assert.match(r.out, /orchard is now version 1\n1 waiting for your yes: harbour\nLook at them here: http:\/\/board\/waiting/);
  assert.match((await cli(c.vars, 'status')).out, /current +orchard 1/);
  assert.equal(JSON.parse((await cli(c.vars, 'status', '--json')).out).packages[0].name, 'orchard');
  board.down = true;
  const down = await cli(c.vars, 'sync');
  assert.deepEqual([down.code, /What is installed stays/.test(down.out)], [3, true]);
  assert.ok(existsSync(join(c.home, '.codex/skills/orchard-prune')));
});

test('what connected a computer is remembered until it leaves', async t => {
  const board = await fakeBoard(t), c = await computer(board, {enrol: false}), by = async () => JSON.parse((await cli(c.vars, 'status', '--json')).out).by;
  assert.equal(await by(), '');
  assert.equal((await cli(c.vars, 'enrol', board.url, 'GOOD', '--by', 'beige-code')).code, 0);
  assert.equal(await by(), 'beige-code');
  assert.match((await cli(c.vars, 'leave', '--clear')).out, /This computer left http/);
  assert.equal(await by(), '');
  board.token = 'qmd_test';
  await cli(c.vars, 'enrol', board.url, 'GOOD');
  board.down = true;
  assert.match((await cli(c.vars, 'leave')).out, /could not be told.*My computers/);
});

test('the name typed on Kanboard stays, unless one is typed here', async t => {
  const board = await fakeBoard(t), device = async c => JSON.parse((await cli(c.vars, 'status', '--json')).out).device;
  const [plain, named, before] = await Promise.all([1, 2, 3].map(() => computer(board, {enrol: false})));
  board.called = 'Study';
  assert.match((await cli(plain.vars, 'enrol', board.url, 'GOOD')).out, /as "Study"/);
  assert.deepEqual([board.enrolled.named, board.enrolled.name, await device(plain)], [false, hostname(), 'Study']);
  assert.match((await cli(named.vars, 'enrol', board.url, 'GOOD', '--name', 'Desk')).out, /as "Desk"/);
  assert.deepEqual([board.enrolled.named, board.enrolled.name], [true, 'Desk']);
  board.called = null; // Kanboard before 0.1.1 does not say
  await cli(before.vars, 'enrol', board.url, 'GOOD');
  assert.equal(await device(before), hostname());
});

test('the command refuses to run a test in the real home folder', async () => {
  const r = await cli({QM_TEST: '1', PATH: process.env.PATH}, 'status');
  assert.deepEqual([r.code, /real home folder/.test(r.err)], [2, true]);
});

test('check sees every copy, whoever made it, and changes nothing', async () => {
  const home = temp(), source = temp('source');
  const text = skill('prune', 'Run ${CLAUDE_PLUGIN_ROOT}/x.sh');
  const flat = t => t.replace('name: prune', 'name: orchard-prune').replace('${CLAUDE_PLUGIN_ROOT}', '/home/x/marketplace/plugins/orchard');
  put(source, {'plugins/orchard/skills/prune/SKILL.md': text, 'plugins/orchard/skills/graft/SKILL.md': skill('graft')});
  put(home, {
    '.codex/skills/orchard-prune/SKILL.md': flat(text), '.codex/skills/mine/SKILL.md': skill('mine'), '.codex/skills/.system/x/SKILL.md': skill('x'),
    '.cursor/skills/orchard-prune/SKILL.md': flat(text) + 'edited', '.cursor/skills/orchard-prune/.marketplace-managed': '',
    '.claude/plugins/installed_plugins.json': JSON.stringify({plugins: {'orchard@carmelosantana': [{scope: 'user'}]}}), '.claude/plugins/known_marketplaces.json': JSON.stringify({carmelosantana: {source: {source: 'directory', path: source}}}),
  });
  const vars = {QM_TEST: '1', HOME: home, PATH: process.env.PATH};
  const r = await cli(vars, 'check', '--against', source, '--json');
  const {places, drift} = JSON.parse(r.out);
  const by = Object.fromEntries(places.map(p => [p.agent, p]));
  assert.deepEqual(by.claude.skills.map(s => [s.name, s.state, s.from]), [['orchard:graft', 'same', 'the old installer'], ['orchard:prune', 'same', 'the old installer']]);
  assert.deepEqual(by.codex.skills.map(s => [s.name, s.state]), [['mine', 'other'], ['orchard:prune', 'same']]);
  assert.deepEqual([by.codex.missing, by.cursor.skills[0].state, by.cursor.skills[0].from], [['orchard:graft'], 'differs', 'the old installer']);
  assert.deepEqual([drift[0].name, r.code, existsSync(join(home, '.local')), get(home, '.config')], ['orchard:prune', 1, false, null]);
});

test('the client names the page of Kanboard as Kanboard does', () => {
  const said = ['../../client/quartermaster.mjs', '../../client/lib/client.mjs'].map(f => readFileSync(new URL(f, import.meta.url), 'utf8')).join('\n');
  assert.doesNotMatch(said, /My devices/);
  assert.match(said, /My computers/);
});
