// Node moves: Homebrew and nvm keep each version in a folder of its own and delete it with the next update.
import assert from 'node:assert/strict';
import {execFileSync, spawnSync} from 'node:child_process';
import {chmodSync, mkdirSync, realpathSync, rmSync, symlinkSync, writeFileSync} from 'node:fs';
import {dirname, join} from 'node:path';
import test from 'node:test';
import {lasting, launcher} from '../../client/lib/node.mjs';
import {put, temp} from './kit.mjs';

const link = (to, at) => { mkdirSync(dirname(at), {recursive: true}); symlinkSync(to, at); };
const script = (at, text) => { mkdirSync(dirname(at), {recursive: true}); writeFileSync(at, '#!/bin/sh\n' + text); chmodSync(at, 0o755); return at; };

test('the path that is written down is one an update leaves in place', () => {
  const brew = realpathSync(temp('brew')), cellar = join(brew, 'Cellar/node@22/22.1.0/bin/node');
  script(cellar, '');
  assert.equal(lasting({running: cellar, places: []}), cellar, 'nothing better is there');
  link(cellar, join(brew, 'bin/node'));
  assert.equal(lasting({running: cellar, places: [join(brew, 'bin')]}), join(brew, 'bin/node'));
  link(join(brew, 'Cellar/node@22/22.1.0'), join(brew, 'opt/node@22'));
  assert.equal(lasting({running: cellar, places: [join(brew, 'bin')]}), join(brew, 'opt/node@22/bin/node'), 'the link of this formula');
  const other = script(join(brew, 'other/node'), '');
  assert.equal(lasting({running: other, places: [join(brew, 'bin')]}), other, 'another Node is no stand-in');
});

test('the command finds Node again when the one it knew is gone', () => {
  const home = temp(), main = join(home, "it's here/main.mjs"), at = join(home, 'quartermaster');
  put(home, {"it's here/main.mjs": 'console.log(process.argv.slice(2).join("|")); process.exitCode = 3;'});
  const known = join(home, 'v22/node'), old = script(join(home, 'old/node'), 'exit 1\n');
  link(process.execPath, known);
  const run = (places, path = '/nowhere') => { writeFileSync(at, launcher({node: known, main, places})); return spawnSync('/bin/sh', [at, 'sync', 'a b'], {env: {HOME: home, PATH: path}, encoding: 'utf8'}); };
  assert.deepEqual([run([]).stdout, run([]).status], ['sync|a b\n', 3], 'the words and the exit code pass through');
  rmSync(known);
  link(process.execPath, join(home, 'new/node'));
  assert.equal(run([dirname(old), join(home, 'new')]).stdout, 'sync|a b\n', 'a Node that is too old is passed over');
  assert.equal(run([], join(home, 'new')).stdout, 'sync|a b\n', 'on the PATH');
  link(process.execPath, join(home, '.nvm/versions/node/v24.0.0/bin/node'));
  assert.equal(run([]).stdout, 'sync|a b\n', 'nvm, whose folder no timer knows');
  rmSync(join(home, '.nvm'), {recursive: true});
  const none = run([]);
  assert.deepEqual([none.status, /needs Node 20 or newer/.test(none.stderr)], [2, true]);
  execFileSync('/bin/sh', ['-n', at]);
});
