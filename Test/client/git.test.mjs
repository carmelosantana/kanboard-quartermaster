import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {chmodSync, symlinkSync, writeFileSync} from 'node:fs';
import {join} from 'node:path';
import test from 'node:test';
import {Env} from '../../client/lib/env.mjs';
import {treeHash} from '../../client/lib/files.mjs';
import {Refused} from '../../client/lib/board.mjs';
import {branch, filesAt, packagesAt, push, repoName, repository, shape, treeAt} from '../../client/lib/git.mjs';
import {put, skill, temp} from './kit.mjs';

const home = temp(), env = new Env({env: {QM_TEST: '1', HOME: home, PATH: process.env.PATH}});
const git = (at, ...args) => execFileSync('git', ['-C', at, '-c', 'user.name=T', '-c', 'user.email=t@example.org', ...args], {env: {PATH: process.env.PATH, HOME: home}, encoding: 'utf8'}).trim();
function repo(files) {
  const at = temp('repo');
  git(at, 'init', '-q', '-b', 'main');
  git(at, 'config', 'user.name', 'T');
  git(at, 'config', 'user.email', 't@example.org');
  put(at, files);
  git(at, 'add', '-A');
  git(at, 'commit', '-qm', 'First');
  return at;
}

test('a repository is named without what is secret in its address', () => {
  for (const [address, name] of [['https://ada:tok@Git.Example.org/ada/skills.git', 'git.example.org/ada/skills'], ['git@github.com:ada/skills.git', 'github.com/ada/skills'], ['ssh://git@git.example.org:222/ada/skills', 'git.example.org:222/ada/skills'], ['/srv/git/x.git', 'local/x'], ['', 'local/x'], ['file:///srv/x', 'local/x']]) assert.equal(repoName(address, 'x'), name);
});

test('packages come from the marketplace at the commit, not from the working tree', async () => {
  const at = repo({'.claude-plugin/marketplace.json': JSON.stringify({plugins: [{name: 'apples', source: './plugins/apples'}, {name: 'claude', source: './plugins/claude'}, {name: 'far', source: {source: 'github', repo: 'x/y'}}]}), 'bootstrap/manifest.json': '{"claudeHomes":{"skipPlugins":["claude"]}}', 'plugins/apples/skills/prune/SKILL.md': skill('prune'), 'plugins/apples/run.sh': 'x', 'plugins/claude/skills/ask/SKILL.md': skill('ask')});
  chmodSync(join(at, 'plugins/apples/run.sh'), 0o755);
  git(at, 'commit', '-qam', 'Executable');
  writeFileSync(join(at, 'plugins/apples/skills/prune/SKILL.md'), 'not committed');
  const r = await repository(env, at);
  assert.equal(r.dirty, true);
  assert.deepEqual(await packagesAt(env, at, r.commit), {list: [{name: 'apples', path: 'plugins/apples', agents: undefined}, {name: 'claude', path: 'plugins/claude', agents: {only: [], not: ['claude']}}], elsewhere: ['far']});
  const files = await filesAt(env, at, r.commit, 'plugins/apples');
  assert.deepEqual([[...files.keys()].sort(), files.get('run.sh').x, files.get('skills/prune/SKILL.md').bytes.toString()], [['run.sh', 'skills/prune/SKILL.md'], true, skill('prune')]);
  symlinkSync('/etc/passwd', join(at, 'plugins/apples/skills/prune/x.md'));
  git(at, 'add', '-A');
  git(at, 'commit', '-qm', 'Link');
  await assert.rejects(filesAt(env, at, 'HEAD', 'plugins/apples'), /plugins\/apples\/skills\/prune\/x\.md is a link/);
});

test('one skill, or a folder of skills, becomes a package', () => {
  const f = t => ({bytes: Buffer.from(t), x: false});
  assert.deepEqual([...shape(new Map([['SKILL.md', f(skill('prune'))], ['a/b.md', f('x')], ['.DS_Store', f('')]]), 'apples')].map(([p, x]) => [p, x.from]), [['skills/prune/SKILL.md', 'SKILL.md'], ['skills/prune/a/b.md', 'a/b.md']]);
  assert.deepEqual([...shape(new Map([['kit/prune/SKILL.md', f('x')], ['kit/graft/SKILL.md', f('x')]]), 'apples').keys()], ['skills/prune/SKILL.md', 'skills/graft/SKILL.md']);
});

test('an older checkout does not take the board back', async () => {
  const at = repo({'skills/prune/SKILL.md': skill('prune')}), old = git(at, 'rev-parse', 'HEAD');
  put(at, {'skills/prune/SKILL.md': skill('prune', 'Newer')});
  git(at, 'commit', '-qam', 'Second');
  const now = git(at, 'rev-parse', 'HEAD');
  const asked = [], board = last => ({ask: async (what, {body}) => { asked.push(body); return body.contents ? {state: 'new', version: 2} : {state: 'needs', missing: body.files.map(f => f[3]), last_commit: last}; }});
  assert.equal((await push(env, board(old), at)).packages[0].state, 'new');
  assert.equal(Object.keys(asked[1].contents).length, 1);
  git(at, 'checkout', '-q', old);
  assert.equal((await push(env, board(now), at)).packages[0].state, 'older');
  assert.match((await push(env, board('f'.repeat(40)), at)).packages[0].note, /does not know/);
});

test('a computer that may not send says so once', async () => {
  const at = repo({'.claude-plugin/marketplace.json': JSON.stringify({plugins: ['a', 'b'].map(name => ({name, source: `./${name}`}))}), 'a/skills/x/SKILL.md': skill('x'), 'b/skills/y/SKILL.md': skill('y')});
  let asked = 0;
  await assert.rejects(push(env, {ask: async () => { asked++; throw new Refused('Allow it under My computers.', 403, 'may_push'); }}, at), /My computers/);
  assert.equal(asked, 1);
});

test('a copy is compared with the repository it claims to be from', async () => {
  const at = repo({'plugins/apples/skills/prune/SKILL.md': skill('prune')}), commit = git(at, 'rev-parse', 'HEAD');
  const {repo: name} = await repository(env, at), config = {watch: [{folder: at}]};
  const hash = treeHash(new Map([['skills/prune/SKILL.md', {bytes: Buffer.from(skill('prune')), x: false}]]));
  assert.equal(await treeAt(env, config, 'apples', `${name}, folder plugins/apples, branch main`, commit), hash);
  assert.equal(await treeAt(env, config, 'apples', `${name}, folder plugins/apples, branch main`, 'e'.repeat(40)), null);
  assert.equal(await treeAt(env, config, 'apples', 'git.example.org/other, folder plugins/apples', commit), null);
});

test('a suggestion becomes a branch and nothing else in the checkout moves', async () => {
  const at = repo({'plugins/apples/skills/prune/SKILL.md': skill('prune'), 'plugins/apples/old.md': 'x', 'other.txt': 'y'}), commit = git(at, 'rev-parse', 'HEAD');
  writeFileSync(join(at, 'other.txt'), 'in the middle of something');
  const before = [git(at, 'status', '--porcelain'), git(at, 'symbolic-ref', 'HEAD')];
  const changes = new Map([['skills/prune/SKILL.md', {bytes: Buffer.from(skill('prune', 'Better')), x: false}], ['old.md', null], ['bin/new', {bytes: Buffer.from('#!/bin/sh\n'), x: true}]]);
  const made = await branch(env, at, {name: 'apples', commit, path: 'plugins/apples', branch: 'quartermaster/apples-1', title: 'Better pruning', changes});
  assert.deepEqual([git(at, 'status', '--porcelain'), git(at, 'symbolic-ref', 'HEAD')], before);
  assert.equal(git(at, 'show', '--no-renames', '--name-status', '--format=%s', made.commit), 'Better pruning\n\nA\tplugins/apples/bin/new\nD\tplugins/apples/old.md\nM\tplugins/apples/skills/prune/SKILL.md');
  assert.match(git(at, 'ls-tree', '-r', made.commit, 'plugins/apples/bin'), /^100755/);
  await assert.rejects(branch(env, at, {name: 'apples', commit, path: 'plugins/apples', branch: 'quartermaster/apples-1', title: 'x', changes}), /a branch .* already/);
});
