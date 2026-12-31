// A board that is wrong, or that someone took over. It must not reach anything but the folders the client owns.
import assert from 'node:assert/strict';
import {appendFileSync, chmodSync, existsSync, mkdirSync, readdirSync, readlinkSync, symlinkSync, writeFileSync} from 'node:fs';
import {createServer} from 'node:http';
import {join} from 'node:path';
import test from 'node:test';
import {Board} from '../../client/lib/board.mjs';
import {Env} from '../../client/lib/env.mjs';
import {listHash, sha} from '../../client/lib/files.mjs';
import {State} from '../../client/lib/state.mjs';
import {clear} from '../../client/lib/takeover.mjs';
import {computer, fakeBoard, get, put, skill, temp} from './kit.mjs';

const FILES = {'skills/prune/SKILL.md': skill('prune')};
const everything = home => { const out = []; const walk = (d, p = '') => { for (const e of readdirSync(d, {withFileTypes: true})) e.isDirectory() ? walk(join(d, e.name), `${p}${e.name}/`) : out.push(p + e.name); }; walk(home); return out.sort(); };
/** Names another list of files for a package, with the hash that belongs to it. */
const relist = (board, change) => { const e = board.entries.at(-1), list = change(board.trees[e.install.tree]), tree = listHash(list); board.trees[tree] = list; e.install = {...e.install, tree}; e.offered = {...e.offered, tree}; board.number++; };

test('a hash that is a path reaches no file', async t => {
  const board = await fakeBoard(t), c = await computer(board, {agents: ['cursor']});
  put(c.home, {'mine.txt': 'my own words'});
  board.give('orchard', FILES);
  relist(board, list => list.map(([path, x, size]) => [path, x, size, '../../../../mine.txt']));
  const r = await c.client.sync();
  assert.equal(get(c.home, 'mine.txt'), 'my own words');
  assert.equal(r.packages[0].state, 'failed');
  const state = new State(new Env({env: {QM_TEST: '1', HOME: c.home}}));
  for (const work of [() => state.has('../../../../mine.txt'), () => state.get('../../../../mine.txt'), () => state.put('../../../../mine.txt', Buffer.from('x'))]) assert.throws(work, /not a hash/);
  assert.equal(get(c.home, 'mine.txt'), 'my own words');
});

test('an entry that is not what an entry is changes nothing', async t => {
  const board = await fakeBoard(t), c = await computer(board, {agents: ['cursor']});
  board.give('orchard', FILES);
  await c.client.sync();
  const before = everything(c.home).filter(p => !/lock\.json$/.test(p)), good = board.entries[0];
  const bad = [
    ...['../../../../../escaped', '..', 'a/b', 'a\\b', '', 'Orchard', '-x', 'a--b', 'x'.repeat(49), 'a\nb', 7, null].map(name => ({name})),
    ...['1/../../x', 0, -1, 1.5, null, 2 ** 40].map(package_id => ({package_id})), ...['../x', -1, null].map(project_id => ({project_id})),
    ...[{version: '../1'}, {tree: '../../x'}, {tree: null}, {commit: '--output=/tmp/x'}, {commit: 5}, {owner: 'x'}, {source: 'a\0b'}, {source: null}].map(x => ({install: {...good.install, ...x}})),
    {install: 'yes'}, {offered: {version: 1, tree: 'x'}}, {agents: {only: 'claude', not: []}}, {agents: {only: [], not: [5]}}, {project: 5}, {decision: 5},
  ];
  for (const change of bad) {
    board.entries = [{...good, package_id: 2, name: 'pear', ...change}];
    board.number++;
    const r = await c.client.sync();
    assert.match(r.away, /does not accept/, JSON.stringify(change));
    assert.deepEqual(everything(c.home).filter(p => !/lock\.json$/.test(p)), before, JSON.stringify(change));
  }
  board.entries = [good, {...good}];
  board.number++;
  assert.match((await c.client.sync()).away, /does not accept/, 'the same package twice');
  board.entries = Array.from({length: 501}, (_, i) => ({...good, package_id: i + 1, name: `p${i}`}));
  board.number++;
  assert.match((await c.client.sync()).away, /does not accept/, 'too many');
  board.entries = [good];
  board.number++;
  assert.equal((await c.client.sync()).packages[0].state, 'current');
});

test('a file has the size the list says, and a package keeps the board\'s own limits', async t => {
  const board = await fakeBoard(t), c = await computer(board, {agents: ['cursor']});
  const install = async change => { board.give('orchard', {'skills/prune/SKILL.md': 'x'.repeat(3000)}); relist(board, change); return (await c.client.sync()).packages[0]; };
  const nothing = () => assert.equal(existsSync(join(c.home, '.cursor/skills')), false);
  assert.equal((await install(list => list.map(f => [f[0], f[1], 1, f[3]]))).state, 'failed');
  nothing();
  assert.equal((await install(list => list.map(f => [f[0], f[1], '3000', f[3]]))).state, 'failed');
  nothing();
  assert.match((await install(list => [...list, ...Array.from({length: 1000}, (_, i) => [`n${i}`, false, 3000, list[0][3]])])).note, /1,000 files/);
  assert.match((await install(list => list.map(f => [f[0], f[1], 2_000_001, f[3]]))).note, /2 MB/);
  assert.match((await install(list => [...list, ...Array.from({length: 6}, (_, i) => [`n${i}`, false, 1_900_000, list[0][3]])])).note, /10 MB/);
  nothing();
  assert.equal((await install(list => list)).state, 'current');
  // The contents are here now. A list that lies about their size is refused all the same.
  assert.equal((await install(list => [...list.map(f => [f[0], f[1], 1, f[3]])])).state, 'failed');
});

test('an answer without an end is cut off', async t => {
  let sent = 0;
  const server = createServer((q, a) => { a.writeHead(200, {'Content-Type': 'application/json'}); const part = Buffer.alloc(65536, 32); const more = () => { while (!a.destroyed && a.write(part)) sent += part.length; }; a.on('drain', more); a.on('error', () => {}); more(); });
  await new Promise(go => server.listen(0, '127.0.0.1', go));
  t.after(() => { server.closeAllConnections(); server.close(); });
  const board = new Board({url: `http://127.0.0.1:${server.address().port}/`, timeout: 20000});
  await assert.rejects(board.ask('check'), /more than this computer takes/);
  assert.ok(sent < 20_000_000, String(sent));
});

/** A server closes a connection that was quiet for some seconds, and installing takes longer than that. */
test('a report is not sent into a connection that the server has closed meanwhile', async t => {
  const used = new WeakSet();
  const server = createServer((q, a) => { if (used.has(q.socket)) return q.socket.destroy(); used.add(q.socket); q.resume().on('end', () => a.writeHead(200, {'Content-Type': 'application/json'}).end('{"ok":true}')); });
  await new Promise(go => server.listen(0, '127.0.0.1', go));
  t.after(() => { server.closeAllConnections(); server.close(); });
  const board = new Board({url: `http://127.0.0.1:${server.address().port}/`});
  assert.deepEqual([await board.ask('files', {body: {hashes: []}}), await board.ask('report', {body: {}}), await board.ask('check')], [{ok: true}, {ok: true}, {ok: true}]);
});

test('what a board says is shown without control characters', async t => {
  const board = await fakeBoard(t), c = await computer(board, {agents: ['cursor']});
  board.give('orchard', FILES, {project: 4, projectName: 'Or\x1b[2Jchard\n'});
  assert.equal((await c.client.sync()).packages[0].project, 'Or [2Jchard ');
});

test('an edit in a manifest alone is an edit, and stays', async t => {
  const board = await fakeBoard(t), c = await computer(board);
  const files = {...FILES, '.claude-plugin/plugin.json': '{"name":"orchard","version":"1.0.0","description":"Trees"}', '.codex-plugin/plugin.json': '{"name":"orchard","skills":"./skills/"}'};
  board.give('orchard', files);
  await c.client.sync();
  const root = join(c.home, '.local/share/quartermaster/market/plugins/orchard');
  for (const [path, was, mine] of [['.claude-plugin/plugin.json', '"Trees"', '"My own trees"'], ['.codex-plugin/plugin.json', '"./skills/"', '"./my-skills/"']]) {
    const before = get(root, path);
    writeFileSync(join(root, path), before.replace(was, mine));
    for (let i = 0; i < 2; i++) { await c.client.sync(); assert.ok(get(root, path).includes(mine), `${path}, run ${i + 1}`); assert.equal(board.state('orchard').state, 'edited'); }
    assert.deepEqual([...c.client.edits('orchard').changes.keys()], [path]);
    writeFileSync(join(root, path), before);
  }
  await c.client.sync();
  assert.equal(board.state('orchard').state, 'current');
  // The edit comes back as the next version, with only the mark of the version different and written on one line.
  writeFileSync(join(root, '.claude-plugin/plugin.json'), get(root, '.claude-plugin/plugin.json').replace('"Trees"', '"My own trees"'));
  board.give('orchard', {...files, '.claude-plugin/plugin.json': files['.claude-plugin/plugin.json'].replace('Trees', 'My own trees')}, {version: 2});
  await c.client.sync();
  assert.equal(board.state('orchard').state, 'current');
  assert.match(get(root, '.claude-plugin/plugin.json'), /My own trees/);
});

test('two edited copies that are taken over on one day are both kept, whole', async () => {
  const home = temp(), env = new Env({env: {QM_TEST: '1', HOME: home}}), kept = join(home, 'kept');
  const rows = ['one', 'two', 'three'].map(n => ({what: join(home, n, '.agents/skills/trim'), home: `~/${n}`, agent: 'checkout', kind: 'folder', link: null}));
  for (const [i, row] of rows.entries()) {
    put(row.what, {'SKILL.md': `edit ${i + 1}`, 'run.sh': 'echo', '.git/HEAD': `ref ${i + 1}`, 'node_modules/x/index.js': 'x'});
    chmodSync(join(row.what, 'run.sh'), 0o755);
    symlinkSync('SKILL.md', join(row.what, 'again.md'));
  }
  await clear(env, {}, rows, kept, () => {});
  const at = join(kept, readdirSync(kept)[0], 'checkout');
  assert.deepEqual(readdirSync(at).sort(), ['trim', 'trim-2', 'trim-3']);
  for (const [i, name] of ['trim', 'trim-2', 'trim-3'].entries()) {
    assert.equal(get(at, name, 'SKILL.md'), `edit ${i + 1}`);
    assert.equal(get(at, name, '.git/HEAD'), `ref ${i + 1}`);
    assert.equal(readlinkSync(join(at, name, 'again.md')), 'SKILL.md');
  }
  assert.ok(rows.every(r => !existsSync(r.what)));
});

test('a copy that cannot be kept whole is not taken away', async () => {
  const home = temp(), env = new Env({env: {QM_TEST: '1', HOME: home}}), kept = join(home, 'kept'), what = join(home, 'one/trim');
  put(what, {'SKILL.md': 'my words', 'locked.md': 'mine'});
  chmodSync(join(what, 'locked.md'), 0);
  if (process.getuid?.() === 0) return;
  await assert.rejects(clear(env, {}, [{what, home: '~/one', agent: 'checkout', kind: 'folder', link: null}], kept, () => {}));
  assert.equal(get(what, 'SKILL.md'), 'my words');
});

test('restoring twice within one moment keeps both edits', async t => {
  const board = await fakeBoard(t), c = await computer(board, {agents: ['cursor']});
  board.give('orchard', FILES);
  await c.client.sync();
  const mine = join(c.home, '.cursor/skills/orchard-prune/SKILL.md'), now = Date.prototype.toISOString;
  Date.prototype.toISOString = () => '2026-12-29T00:00:00.000Z';
  t.after(() => { Date.prototype.toISOString = now; });
  for (const text of ['\nfirst edit\n', '\nsecond edit\n']) { appendFileSync(mine, text); await c.client.sync({restore: 'orchard'}); }
  const kept = join(c.home, '.local/share/quartermaster/kept'), all = everything(kept).map(p => get(kept, p)).join('');
  assert.match(all, /first edit/);
  assert.match(all, /second edit/);
});
