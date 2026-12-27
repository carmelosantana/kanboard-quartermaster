// Folders of a project: the repositories below one, and the list of files each repository keeps to itself.
import {existsSync, mkdirSync, readFileSync, readdirSync, statSync} from 'node:fs';
import {dirname, join, relative, resolve} from 'node:path';
import {writeFile} from './files.mjs';

const DEPTH = 6;

/** Every repository and worktree below a folder, not the folder itself. */
export function repositories(folder, depth = 0, out = []) {
  let entries;
  try { entries = readdirSync(folder, {withFileTypes: true}); } catch { return out; }
  for (const e of entries) {
    if (e.name === '.git' && depth > 0) out.push(folder);
    if (e.isDirectory() && !['.git', 'node_modules', 'vendor'].includes(e.name) && depth < DEPTH) repositories(join(folder, e.name), depth + 1, out);
  }
  return out;
}

/** Where git keeps info/exclude for a checkout, also for a worktree. Null when it is no repository. */
export function excludeFile(folder) {
  const git = join(folder, '.git');
  try {
    if (statSync(git).isDirectory()) return join(git, 'info', 'exclude');
    const own = resolve(folder, /^gitdir:\s*(.+)$/m.exec(readFileSync(git, 'utf8'))[1].trim());
    const common = join(own, 'commondir');
    return join(existsSync(common) ? resolve(own, readFileSync(common, 'utf8').trim()) : own, 'info', 'exclude');
  } catch { return null; }
}

const START = '# Quartermaster: skills of this project, not part of the repository', END = '# Quartermaster end';

/** Keeps one block of lines in the exclude file of every checkout. Worktrees of one repository share that file. */
export function excludes(lock, config, env) {
  const wanted = new Map();
  const add = (folder, lines) => { const file = excludeFile(folder); if (file) for (const l of [null, ...lines]) l === null ? wanted.has(file) || wanted.set(file, new Set()) : wanted.get(file).add(l); };
  for (const folder of new Set([...Object.values(config.checkouts ?? {}).flat().map(p => env.expand(p)).flatMap(f => [f, ...repositories(f)]), ...lock.excluded ?? []])) add(folder, []);
  const now = [];
  for (const p of Object.values(lock.packages)) for (const place of Object.values(p.places)) {
    if (place.agent !== 'checkout' || !place.home) continue;
    now.push(place.home);
    add(place.home, Object.keys(place.units ?? {}).map(d => '/' + relative(place.home, d).replaceAll('\\', '/')));
  }
  if (now.length) lock.excluded = [...new Set(now)]; else delete lock.excluded;
  for (const [file, lines] of wanted) {
    let text = '';
    try { text = readFileSync(file, 'utf8'); } catch { /* none yet */ }
    const at = text.indexOf(START), end = text.indexOf(END, at);
    const rest = at < 0 ? text : text.slice(0, at) + text.slice(end < 0 ? text.length : end + END.length).replace(/^\n/, '');
    const block = lines.size ? [START, ...[...lines].sort(), END].join('\n') + '\n' : '';
    const next = rest + (block && rest && !rest.endsWith('\n') ? '\n' : '') + block;
    if (next !== text) { mkdirSync(dirname(file), {recursive: true}); writeFile(file, next, 0o644); }
  }
}
