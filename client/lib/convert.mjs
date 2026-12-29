// Turns a package as the board keeps it into what one place needs, and an edited copy back into the package's own words.
// Whoever changes what comes out raises CONVERTER: then every place is written again although the package is the same.

export const CONVERTER = '1';
export const MARKET = 'quartermaster';
const ROOT = '${CLAUDE_PLUGIN_ROOT}';
const SKILL = '${CLAUDE_SKILL_DIR}';
const isMarkdown = path => /\.(?:md|mdc|markdown)$/i.test(path);
const text = f => f.bytes.toString('utf8');
const say = (f, t) => ({bytes: Buffer.from(t), x: f?.x ?? false});
const slash = path => path.replaceAll('\\', '/');

/** @returns {string[]} folders in skills/ that hold a SKILL.md */
export const skillsOf = files => [...files.keys()].map(p => /^skills\/([^/]+)\/SKILL\.md$/.exec(p)?.[1]).filter(Boolean).sort();

/** The whole package in one folder, as Claude Code, Codex, Grok and Muse take it. Its paths in Markdown are written out, because only Claude Code fills them in itself. */
export function whole(files, {name, tree, folder, hooks = true, scoped = false}) {
  const out = new Map();
  const at = slash(folder);
  for (const [path, f] of files) {
    if (!hooks && isRunning(path)) continue;
    if (!isMarkdown(path) || !f.bytes.includes('${CLAUDE_')) { out.set(path, f); continue; }
    const skill = scoped && /^skills\/[^/]+(?=\/)/.exec(path)?.[0];
    const t = text(f).replaceAll(ROOT, at);
    out.set(path, say(f, skill ? t.replaceAll(SKILL, `${at}/${skill}`) : t));
  }
  const manifests = ['.claude-plugin/plugin.json', '.codex-plugin/plugin.json'];
  if (!out.has(manifests[0])) out.set(manifests[0], {bytes: Buffer.from(JSON.stringify({name, version: '0.0.0', description: `${name}, kept in step by Quartermaster.`}, null, 2) + '\n'), x: false});
  for (const path of manifests) if (out.has(path)) out.set(path, manifest(out.get(path), {name, tree, hooks, must: path === manifests[0]}));
  for (const skill of skillsOf(files)) byHand(out, `skills/${skill}/`);
  return out;
}

/** Agents only update a plugin whose version changed, so the version carries the start of the package's hash. */
export const versionOf = (version, tree) => `${version}${version.includes('+') ? '.' : '+'}qm.${tree.slice(0, 8)}`;

/** Files to compare two copies by: without the hash in the version of a manifest, and without the way its JSON is spaced. */
export const unmarked = files => new Map([...files].map(([path, f]) => [path, !/^\.(?:claude|codex)-plugin\/plugin\.json$/.test(path) ? f
  : {...f, bytes: Buffer.from(f.bytes.toString('latin1').replace(/("(?:[^"\\]|\\.)*")|[ \t\r\n]+/g, (_, string) => string ?? '').replace(/("version":"[^"]*?)[+.]qm\.[0-9a-f]{8}"/, '$1"'), 'latin1')}]));

function manifest(f, {name, tree, hooks, must}) {
  let data;
  try { data = JSON.parse(text(f)); } catch { return f; }
  if (data === null || typeof data !== 'object' || Array.isArray(data)) return f;
  const out = {...data, name};
  if (typeof data.version === 'string' || must) out.version = versionOf(typeof data.version === 'string' && data.version ? data.version : '0.0.0', tree);
  if (!hooks) for (const key of ['hooks', 'mcpServers', 'lspServers', 'monitors']) delete out[key];
  return say(f, JSON.stringify(out, null, 2) + '\n');
}

/** Codex does not know "disable-model-invocation", but it has the same switch in a file of its own. */
function byHand(out, prefix) {
  const skill = out.get(prefix + 'SKILL.md');
  if (skill && onlyByHand(text(skill)) && !out.has(prefix + 'agents/openai.yaml')) out.set(prefix + 'agents/openai.yaml', {bytes: Buffer.from('policy:\n  allow_implicit_invocation: false\n'), x: false});
}
const front = t => /^\uFEFF?---[ \t]*\r?\n([\s\S]*?)\r?\n---[ \t]*(?:\r?\n|$)/.exec(t)?.[1] ?? '';
const onlyByHand = t => /^disable-model-invocation:[ \t]*["']?true/m.test(front(t));

/** One skill in a folder of its own, named "package-skill", for agents without a plugin format of their own. */
export function flat(files, {name, skill, folder, root}) {
  const prefix = `skills/${skill}/`;
  const siblings = new Set(skillsOf(files));
  const out = new Map();
  for (const [path, f] of files) {
    if (!path.startsWith(prefix)) continue;
    const to = path.slice(prefix.length);
    if (!isMarkdown(to)) { out.set(to, f); continue; }
    let t = text(f).replaceAll(ROOT, slash(root)).replaceAll(SKILL, slash(folder));
    if (to === 'SKILL.md') t = rename(t, `${name}-${skill}`);
    t = t.replace(up(to), (all, dots, sibling) => siblings.has(sibling) ? `${dots}${name}-${sibling}/` : all);
    out.set(to, t === text(f) ? f : say(f, t));
  }
  byHand(out, '');
  return out;
}

/** Links from a file up to a skill beside its own. */
const up = path => new RegExp(`(?<![\\w./-])((?:\\.\\./){${path.split('/').length}})([a-z0-9][a-z0-9-]*)/`, 'g');

function rename(t, name) {
  const head = front(t);
  if (head === '') return t;
  const at = t.indexOf(head);
  return t.slice(0, at) + (/^name:.*$/m.test(head) ? head.replace(/^name:.*$/m, () => `name: ${name}`) : `name: ${name}\n${head}`) + t.slice(at + head.length);
}

/**
 * Takes the edit of one file at a place back to the package. A line that still reads as the client wrote it becomes the
 * line it came from. In a line someone changed, the paths of this computer become the package's own words again.
 * @param given the files as the client wrote them there
 * @param edited the file as it is now, or null when it is gone
 * @returns {{path: string, f: object|null} | null} null when the client made the file up
 */
export function back(files, path, edited, {flat: skill, folder, root, name}, given) {
  const source = skill ? `skills/${skill}/${path}` : path;
  const was = files.get(source);
  if (edited === null) return was ? {path: source, f: null} : null;
  if (/^\.(?:claude|codex)-plugin\/plugin\.json$/.test(path)) return backManifest(source, was, edited);
  if (!was && given.has(path)) return null;
  if (!isMarkdown(path)) return {path: source, f: edited};
  const lines = new Map(), old = was ? text(was).split('\n') : [], wrote = given.has(path) ? text(given.get(path)).split('\n') : [];
  if (old.length === wrote.length) wrote.forEach((line, i) => lines.has(line) || lines.set(line, old[i]));
  const t = text(edited).split('\n').map(line => {
    if (lines.has(line)) return lines.get(line);
    const plain = (skill ? line.replaceAll(slash(folder), SKILL) : line).replaceAll(slash(root), ROOT);
    return skill ? plain.replace(up(path), (all, dots, sibling) => sibling.startsWith(name + '-') && files.has(`skills/${sibling.slice(name.length + 1)}/SKILL.md`) ? `${dots}${sibling.slice(name.length + 1)}/` : all) : plain;
  }).join('\n');
  return {path: source, f: say(edited, t)};
}

function backManifest(path, was, edited) {
  if (!was) return null;
  try {
    const now = JSON.parse(text(edited)), old = JSON.parse(text(was));
    if (typeof now.version === 'string') now.version = now.version.replace(/[+.]qm\.[0-9a-f]{8}$/, '');
    if (old.version === undefined && now.version === '0.0.0') delete now.version;
    return JSON.stringify(now) === JSON.stringify({...old, name: now.name}) ? {path, f: was} : {path, f: say(edited, JSON.stringify(now, null, 2) + '\n')};
  } catch { return {path, f: edited}; }
}

// What a package holds beside its skills

const isRunning = path => /^(?:hooks|monitors)\//.test(path) || /^(?:hooks|\.?mcp|codex\.mcp|\.?lsp|mcp_config)\.json$/.test(path);

/** @returns {Map<string, string>} part => how a person calls it */
export function partsOf(files) {
  const parts = new Map();
  const data = path => { try { return JSON.parse(text(files.get(path))); } catch { return {}; } };
  const m = files.has('.claude-plugin/plugin.json') ? data('.claude-plugin/plugin.json') : {};
  const any = r => [...files.keys()].some(p => r.test(p));
  if (any(/^hooks\/.*\.json$/) || m.hooks) parts.set('hooks', 'hooks');
  if (files.has('.mcp.json') || m.mcpServers) parts.set('servers', 'MCP servers');
  if (files.has('.lsp.json') || m.lspServers) parts.set('lsp', 'language servers');
  if (any(/^monitors\//) || m.monitors) parts.set('monitors', 'monitors');
  if (any(/^commands\/.+\.md$/) || m.commands) parts.set('commands', 'slash commands');
  if (any(/^agents\/.+\.md$/) || m.agents) parts.set('agents', 'subagents');
  if (any(/^output-styles\//)) parts.set('styles', 'output styles');
  if (any(/^bin\//)) parts.set('path', 'programs on the PATH');
  for (const [path, f] of files) {
    if (!/^skills\/[^/]+\/SKILL\.md$/.test(path)) continue;
    const t = text(f);
    if (/(?<!\w)!`|(?:`{3}|~{3})[ \t]*!/.test(t)) parts.set('loading', 'commands that run while a skill loads');
    if (onlyByHand(t)) parts.set('byhand', 'skills you start only yourself');
  }
  return parts;
}

/** The marketplace that Claude Code, Codex and Muse read. */
export const market = packages => JSON.stringify({
  name: MARKET, description: 'Skills from your Kanboard. Quartermaster writes this folder; changes here are lost.', owner: {name: 'Quartermaster'},
  plugins: packages.map(p => ({name: p.name, description: p.about || `${p.name}, kept in step by Quartermaster.`, source: `./plugins/${p.name}`})).sort((a, b) => a.name < b.name ? -1 : 1),
}, null, 2) + '\n';
