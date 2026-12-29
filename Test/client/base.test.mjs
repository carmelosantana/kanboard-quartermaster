import assert from 'node:assert/strict';
import {existsSync, mkdtempSync, mkdirSync, readFileSync, symlinkSync, writeFileSync} from 'node:fs';
import {homedir, tmpdir, userInfo} from 'node:os';
import {join} from 'node:path';
import test from 'node:test';
import {address} from '../../client/lib/board.mjs';
import {Env} from '../../client/lib/env.mjs';
import {checkPaths, differences, listOf, readTree, treeHash, writeTree} from '../../client/lib/files.mjs';
import {Busy, State} from '../../client/lib/state.mjs';

const temp = () => mkdtempSync(join(tmpdir(), 'qm-'));

test('a test never runs in the real home folder', () => {
  const real = userInfo().homedir;
  assert.throws(() => new Env({env: {NODE_TEST_CONTEXT: 'x', HOME: real}}), /real home folder/);
  assert.throws(() => new Env({env: {QM_TEST: '1'}, realHome: homedir()}), /real home folder/);
  const home = temp();
  assert.throws(() => new Env({env: {QM_TEST: '1', HOME: home, CODEX_HOME: join(real, '.codex')}}), /CODEX_HOME lies outside/);
  symlinkSync(real, join(home, 'way-out'));
  assert.throws(() => new Env({env: {QM_TEST: '1', HOME: home, CLAUDE_CONFIG_DIR: join(home, 'way-out', '.claude')}}), /outside/);
  assert.equal(new Env({env: {QM_TEST: '1', HOME: home}}).data, join(home, '.local/share/quartermaster'));
});

test('a tool of an agent is not looked for on the real PATH in a test', () => {
  assert.equal(new Env({env: {QM_TEST: '1', HOME: temp(), PATH: process.env.PATH}}).tool('node'), null);
  assert.equal(new Env({env: {QM_TEST: '1', HOME: temp(), QM_NODE_BIN: process.execPath}}).tool('node'), process.execPath);
});

test('a tree has the hash the board gives it', () => {
  const file = (text, x = false) => ({bytes: Buffer.from(text), x});
  const files = new Map([['skills/é/SKILL.md', file('---\nname: é\n---\n')], ['skills/zz/run', file('#!/bin/sh\necho hi\n', true)], ['README.md', file('hi\n')], ['skills/😀.md', file('x')], ['skills/\uFFE0.md', file('y')]]);
  assert.equal(treeHash(files), readFileSync(new URL('../../Test/fixtures/tree.hash', import.meta.url), 'utf8').trim());
  const folder = join(temp(), 'x');
  writeTree(folder, files);
  writeFileSync(join(folder, '.DS_Store'), 'litter');
  assert.equal(treeHash(readTree(folder)), treeHash(files));
  writeFileSync(join(folder, 'README.md'), 'other\n');
  assert.deepEqual(differences(listOf(files), listOf(readTree(folder))), ['README.md']);
});

test('paths that leave the folder or fall together are refused', () => {
  checkPaths(['a/b.md', 'a/c.md', '.mcp.json']);
  for (const bad of [['../x'], ['/etc/x'], ['a/../b'], ['a\\b'], ['C:x'], ['a//b'], ['a/'], ['a.'], ['x\n'], ['A.md', 'a.md'], ['a', 'a/b'], ['e\u0301', '\u00e9']]) assert.throws(() => checkPaths(bad), undefined, JSON.stringify(bad));
});

test('only one run at a time, and a dead run does not block the next', async () => {
  const state = new State(new Env({env: {QM_TEST: '1', HOME: temp()}}));
  await state.alone(async () => { await assert.rejects(state.alone(async () => {}), Busy); });
  mkdirSync(state.env.data, {recursive: true});
  writeFileSync(join(state.env.data, 'run.lock'), '99999999');
  assert.equal(await state.alone(async () => 5), 5);
});

test('a lock from before a restart is nobody\'s, even when its number belongs to a process again', {skip: !existsSync('/proc/sys/kernel/random/boot_id')}, async () => {
  const state = new State(new Env({env: {QM_TEST: '1', HOME: temp()}})), file = join(state.env.data, 'run.lock'), boot = readFileSync('/proc/sys/kernel/random/boot_id', 'utf8').trim();
  await state.alone(async () => assert.equal(readFileSync(file, 'utf8'), `${process.pid} ${boot}`));
  for (const pid of [process.ppid, process.pid]) {
    writeFileSync(file, `${pid} 00000000-0000-4000-8000-000000000000`);
    assert.equal(await state.alone(async () => 5), 5);
    writeFileSync(file, `${pid} ${boot}`);
    await assert.rejects(state.alone(async () => {}), Busy, 'one from this start still counts');
    writeFileSync(file, String(pid));
    await assert.rejects(state.alone(async () => {}), Busy, 'and so does one that does not say');
  }
});

test('contents that do not match their hash are refused', () => {
  const state = new State(new Env({env: {QM_TEST: '1', HOME: temp()}}));
  assert.throws(() => state.put('0'.repeat(64), Buffer.from('x')), /other contents/);
});

test('a token never travels in the open', () => {
  assert.throws(() => address('http://work.example.org/'), /https/);
  assert.throws(() => address('https://a:b@example.org/'), /password/);
  assert.equal(address('http://127.0.0.1:18431/'), 'http://127.0.0.1:18431/');
});
