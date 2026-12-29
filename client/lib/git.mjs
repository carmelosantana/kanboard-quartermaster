// Reads repositories with the git that is there: what a commit holds, and which packages are in it. The working tree is
// never looked at and never changed, and nothing here talks to a remote. A proposal can become a branch, which is
// written with git's own plumbing beside whatever is checked out.
import {execFile} from 'node:child_process';
import {existsSync, mkdtempSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {basename, join} from 'node:path';
import {listOf, remove, treeHash} from './files.mjs';
import {isCommit, plain} from './trust.mjs';

function git(env, folder, args, {input, extra = {}, raw = false} = {}) {
  const vars = {HOME: env.home, LC_ALL: 'C', GIT_TERMINAL_PROMPT: '0', GIT_OPTIONAL_LOCKS: '0', ...extra};
  for (const name of ['PATH', 'SystemRoot', 'USERPROFILE', 'XDG_CONFIG_HOME', 'TMPDIR', 'TEMP', 'TMP']) if (env.env[name]) vars[name] = env.env[name];
  return new Promise((done, fail) => {
    const child = execFile('git', ['-C', folder, ...args], {env: vars, encoding: 'buffer', maxBuffer: 256 * 1024 * 1024, timeout: 120000}, (error, out, err) => {
      if (error) return fail(Object.assign(new Error(error.code === 'ENOENT' ? 'git is not on this computer.' : `git ${args[0]}: ${String(err).trim().split('\n').at(-1) || error.message}`), {code: error.code}));
      done(raw ? out : out.toString('utf8').replace(/\n$/, ''));
    });
    child.stdin.on('error', () => {});
    child.stdin.end(input ?? '');
  });
}

/** host/owner/name of a remote's address, without the name and password that may be in it. */
export function repoName(address, fallback) {
  const a = String(address ?? '').trim().replace(/\/+$/, '').replace(/\.git$/, '');
  const url = /^[a-z][a-z0-9+.-]*:\/\/(?:[^@/]*@)?([^/]+)\/+(.+)$/i.exec(a), scp = /^(?:[^@/\s]+@)?([^:/\s]+):(?!\/)(.+)$/.exec(a);
  const m = url ?? scp;
  return m && !/^file:/i.test(a) ? `${m[1].toLowerCase()}/${m[2]}` : `local/${fallback.replace(/[^A-Za-z0-9_.-]+/g, '-')}`;
}

export async function repository(env, folder) {
  const root = await git(env, folder, ['rev-parse', '--show-toplevel']);
  const [commit, ref, remote, note, dirty] = await Promise.all([
    git(env, root, ['rev-parse', 'HEAD^{commit}']), git(env, root, ['symbolic-ref', '--short', '-q', 'HEAD']).catch(() => ''), git(env, root, ['remote', 'get-url', 'origin']).catch(() => ''),
    git(env, root, ['log', '-1', '--format=%s']), git(env, root, ['status', '--porcelain', '-uno']).catch(() => '')]);
  return {root, commit, ref, repo: repoName(remote, basename(root)), note, dirty: dirty !== ''};
}

/** Files of a folder at a commit. A link or a submodule is refused by name, never left out in silence. */
export async function filesAt(env, root, commit, folder = '') {
  const out = await git(env, root, ['ls-tree', '-r', '-z', '--full-tree', commit, ...(folder ? ['--', folder + '/'] : [])], {raw: true});
  const entries = out.toString('utf8').split('\0').filter(Boolean).map(line => { const [meta, path] = [line.slice(0, line.indexOf('\t')), line.slice(line.indexOf('\t') + 1)]; const [mode, , id] = meta.split(' '); return {mode, id, path: folder ? path.slice(folder.length + 1) : path}; });
  for (const e of entries) if (e.mode === '120000' || e.mode === '160000') throw new Error(`${folder ? folder + '/' : ''}${e.path} is a ${e.mode === '120000' ? 'link' : 'submodule'}. A package holds only files.`);
  const files = new Map();
  if (!entries.length) return files;
  const all = await git(env, root, ['cat-file', '--batch'], {input: entries.map(e => e.id).join('\n') + '\n', raw: true});
  let at = 0;
  for (const e of entries) {
    const end = all.indexOf(10, at), size = Number(all.toString('latin1', at, end).split(' ')[2]);
    files.set(e.path, {bytes: Buffer.from(all.subarray(end + 1, end + 1 + size)), x: e.mode === '100755'});
    at = end + 1 + size + 1;
  }
  return files;
}

/** The board's own idea of a package's layout (Model/Shape.php). It answers the files and where each lies in the repository. */
export function shape(files, name) {
  let now = new Map([...files].filter(([p]) => !/(?:^|\/)(?:\.DS_Store|Thumbs\.db|desktop\.ini|__MACOSX|__pycache__|\._[^/]*)(?:\/|$)|\.pyc$/.test(p)).map(([p, f]) => [p, {...f, from: p}]));
  for (;;) {
    const tops = new Set([...now.keys()].map(p => p.split('/')[0])), top = [...tops][0];
    if (tops.size !== 1 || ![...now.keys()][0].includes('/') || ['skills', 'hooks', 'agents', 'commands'].includes(top) || top.startsWith('.')) break;
    now = new Map([...now].map(([p, f]) => [p.slice(top.length + 1), f]));
  }
  const has = r => [...now.keys()].some(p => r.test(p));
  if (now.has('SKILL.md') && !has(/^skills\/[^/]+\/SKILL\.md$/)) {
    const said = /^---[ \t]*\r?\n[\s\S]*?^name:[ \t]*["']?([a-z0-9]+(?:-[a-z0-9]+)*)["']?[ \t]*\r?$/m.exec(now.get('SKILL.md').bytes.toString('utf8'))?.[1];
    now = new Map([...now].map(([p, f]) => [`skills/${said ?? name}/${p}`, f]));
  } else if (!has(/^skills\/[^/]+\/SKILL\.md$/) && has(/^[^/]+\/SKILL\.md$/)) now = new Map([...now].map(([p, f]) => ['skills/' + p, f]));
  return now;
}

const NAME = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;

/** The packages of a repository at a commit: those its marketplace names, or the repository itself as one. */
export async function packagesAt(env, root, commit) {
  const read = path => git(env, root, ['cat-file', 'blob', `${commit}:${path}`]).then(JSON.parse).catch(() => null);
  const [market, manifest] = await Promise.all([read('.claude-plugin/marketplace.json'), read('bootstrap/manifest.json')]);
  const skip = manifest?.claudeHomes?.skipPlugins ?? [];
  const list = (market?.plugins ?? []).filter(p => typeof p.source === 'string' && /^\.\/./.test(p.source) && NAME.test(p.name)).map(p => ({name: p.name, path: p.source.replace(/^\.\//, '').replace(/\/+$/, ''), agents: skip.includes(p.name) ? {only: [], not: ['claude']} : undefined}));
  const elsewhere = (market?.plugins ?? []).filter(p => typeof p.source !== 'string').map(p => p.name);
  if (list.length) return {list, elsewhere};
  const own = (await read('.claude-plugin/plugin.json'))?.name ?? basename(root).toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');
  return {list: [{name: own, path: ''}], elsewhere};
}

const older = (env, root, commit, than) => git(env, root, ['merge-base', '--is-ancestor', commit, than]).then(() => true, () => false);
/** A commit that a board names goes to git only when it is one. */
const knows = async (env, root, commit) => isCommit(commit) && git(env, root, ['cat-file', '-e', `${commit}^{commit}`]).then(() => true, () => false);

/**
 * Sends the packages of the newest commit to the board. Nothing is released by this.
 * @returns {Promise<object>} {repo, commit, ref, dirty, packages: [{name, state, version, warnings, note}]}
 */
export async function push(env, board, folder, {only = [], project = 0, force = false, say = () => {}} = {}) {
  const at = await repository(env, folder);
  const {list, elsewhere} = await packagesAt(env, at.root, at.commit);
  for (const name of only) if (!list.some(p => p.name === name)) throw new Error(`There is no package "${name}" in ${at.repo}.`);
  const packages = [];
  for (const p of list.filter(p => !only.length || only.includes(p.name))) {
    const row = {name: p.name, state: 'failed', version: 0, warnings: [], note: ''};
    packages.push(row);
    try {
      const files = shape(await filesAt(env, at.root, at.commit, p.path), p.name);
      const note = await git(env, at.root, ['log', '-1', '--format=%s', at.commit, ...(p.path ? ['--', p.path] : [])]).catch(() => at.note);
      const body = {name: p.name, project_id: project, repo: at.repo, path: p.path, ref: at.ref, commit: at.commit, note: note.slice(0, 400), agents: p.agents, files: listOf(files)};
      let r = await board.ask('push', {body});
      if (r.state === 'needs') {
        if (r.last_commit && r.last_commit !== at.commit && !force) {
          if (!await knows(env, at.root, r.last_commit)) throw new Error(`The board has commit ${plain(r.last_commit, 10)}, which this checkout does not know. Fetch first.`);
          if (await older(env, at.root, at.commit, r.last_commit)) { Object.assign(row, {state: 'older', note: 'The board already has a newer commit.'}); continue; }
        }
        const need = new Set(r.missing);
        r = await board.ask('push', {body: {...body, contents: Object.fromEntries(listOf(files).filter(f => need.has(f[3])).map(f => [f[3], files.get(f[0]).bytes.toString('base64')]))}});
      }
      Object.assign(row, {state: plain(r.state, 20), version: Number(r.version) || 0, warnings: (r.warnings ?? []).map(w => plain(w)), package_id: Number(r.package_id) || 0});
    } catch (e) {
      if (e.code === 'may_push') throw e; // then no other package goes either
      row.note = e.message;
    }
    say(`${row.state.padEnd(7)} ${row.name}${row.version ? ' ' + row.version : ''}${row.note ? ': ' + row.note : ''}`);
  }
  return {repo: at.repo, commit: at.commit, ref: at.ref, dirty: at.dirty, elsewhere, packages};
}

/** The tree hash of a package at a commit, from a checkout this computer pushes from. Null when it has none with that commit. */
export async function treeAt(env, config, name, source, commit) {
  const m = /^(\S+?)(?:, folder (.*?))?(?:, branch (\S+))?$/.exec(source ?? '');
  if (!m) return null;
  for (const folder of config.watch?.map(w => env.expand(w.folder)) ?? []) {
    if (!existsSync(folder)) continue;
    try {
      const at = await repository(env, folder);
      if (at.repo === m[1] && await knows(env, at.root, commit)) return treeHash(shape(await filesAt(env, at.root, commit, m[2] ?? ''), name));
    } catch { /* this checkout cannot tell */ }
  }
  return null;
}

/**
 * Writes changes as a commit on a new branch, on top of the commit they were made against. The index and the working
 * tree of the checkout are not touched.
 * @param changes Map from path in the package to {bytes, x}, or null for a file that goes
 */
export async function branch(env, folder, {name, commit, path, branch: to, title, changes}) {
  const at = await repository(env, folder);
  if (!await knows(env, at.root, commit)) throw new Error(`This checkout does not know commit ${plain(commit, 10)}. Fetch first.`);
  if (await git(env, at.root, ['rev-parse', '-q', '--verify', `refs/heads/${to}`]).then(() => true, () => false)) throw new Error(`There is a branch "${to}" already.`);
  const before = shape(await filesAt(env, at.root, commit, path), name);
  const temporary = mkdtempSync(join(env.env.TMPDIR || tmpdir(), 'qm-index-')), extra = {GIT_INDEX_FILE: join(temporary, 'index')};
  const start = path ? path + '/' : '';
  // A new file lies beside its neighbours: the package may be laid out a little differently in the repository.
  const [any] = before.entries(), gap = any ? [any[0], any[1].from] : ['', ''];
  const lead = gap[0].endsWith(gap[1]) ? ['cut', gap[0].length - gap[1].length] : ['add', gap[1].slice(0, gap[1].length - gap[0].length)];
  const there = p => start + (before.get(p)?.from ?? (lead[0] === 'cut' ? p.slice(lead[1]) : lead[1] + p));
  try {
    await git(env, at.root, ['read-tree', commit], {extra});
    let lines = '';
    for (const [p, f] of changes) {
      if (f === null) lines += `0 ${'0'.repeat(commit.length)}\t${there(p)}\0`;
      else lines += `${f.x ? '100755' : '100644'} ${await git(env, at.root, ['hash-object', '-w', '--stdin'], {input: f.bytes})}\t${there(p)}\0`;
    }
    await git(env, at.root, ['update-index', '-z', '--index-info'], {extra, input: lines});
    const tree = await git(env, at.root, ['write-tree'], {extra});
    const made = await git(env, at.root, ['commit-tree', tree, '-p', commit, '-F', '-'], {input: title + '\n'});
    await git(env, at.root, ['update-ref', `refs/heads/${to}`, made, '']);
    return {root: at.root, branch: to, commit: made};
  } finally { remove(temporary); }
}
