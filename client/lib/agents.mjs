// The eight agents: where each keeps its skills, how a package gets there, and how to read back what it has.
// One plan is made for the whole computer, because several of them also read each other's folders.
import {existsSync, readFileSync, readdirSync} from 'node:fs';
import {basename, dirname, join} from 'node:path';
import {isDir, real} from './env.mjs';
import {listOf, peekJson, readTree} from './files.mjs';
import {repositories} from './checkouts.mjs';
import {MARKET, flat, partsOf, skillsOf, versionOf, whole} from './convert.mjs';

export const AGENTS = ['claude', 'codex', 'antigravity', 'grok', 'muse', 'cursor', 'opencode', 'pi'];
export const TITLES = {claude: 'Claude Code', codex: 'Codex', antigravity: 'Antigravity', cursor: 'Cursor', grok: 'Grok Build', muse: 'Muse Code', opencode: 'OpenCode', pi: 'Pi'};
/** What an agent takes from a package beside its skills, by the way it gets the package. */
const TAKES = {
  claude: ['hooks', 'servers', 'lsp', 'monitors', 'commands', 'agents', 'styles', 'path', 'loading', 'byhand'],
  codex: ['hooks', 'servers', 'byhand'], antigravity: ['hooks', 'servers'], grok: ['hooks', 'servers', 'commands', 'agents', 'byhand'], muse: ['hooks', 'servers', 'commands'], flat: [], 'codex-flat': ['byhand'],
};
/** On disk is not loaded: what a person does so that a change takes effect. */
export const NEXT = {
  claude: 'Start a new session, or run /reload-plugins in one that is open.', codex: 'Start a new session.', antigravity: 'It is read before the next turn.', grok: 'Start a new session.', muse: 'Start a new session.',
  cursor: 'Restart Cursor.', opencode: 'Start a new session.', pi: 'Start a new session, or run /reload in one that is open.',
};
const TRUST = {codex: 'Codex runs its hooks only after you trust them there.', muse: 'Muse Code runs its hooks and servers only after you approve them there.'};

/** Every agent on this computer, one entry for each of its homes. */
export function detect(env, config = {}) {
  const found = [];
  const add = (agent, home, more = {}) => found.push({agent, home, tool: env.tool({antigravity: 'agy', cursor: 'cursor-agent'}[agent] ?? agent), ...more});
  const at = (variable, ...path) => env.env[variable] || join(env.home, ...path);
  for (const home of claudeHomes(env)) add('claude', home);
  const codex = at('CODEX_HOME', '.codex'), gemini = at('ANTIGRAVITY_HOME', '.gemini'), cursor = at('CURSOR_HOME', '.cursor'), grok = at('GROK_HOME', '.grok');
  const muse = join(at('XDG_DATA_HOME', '.local', 'share'), 'muse'), open = env.env.OPENCODE_CONFIG_DIR || join(at('XDG_CONFIG_HOME', '.config'), 'opencode'), pi = at('PI_CODING_AGENT_DIR', '.pi', 'agent');
  if (isDir(codex) || env.tool('codex')) add('codex', codex);
  if (isDir(join(gemini, 'config')) || env.tool('agy')) add('antigravity', gemini, {linked: linkedAntigravity(env)});
  if (isDir(grok) || env.tool('grok')) add('grok', grok);
  if (isDir(muse) || isDir(join(env.home, '.muse')) || env.tool('muse')) add('muse', muse);
  if (isDir(cursor) || instances(env).some(i => i.driver === 'cursor')) add('cursor', cursor);
  if (isDir(open) || env.tool('opencode')) add('opencode', open);
  if (isDir(pi) || env.tool('pi')) add('pi', pi);
  return found.filter(a => config.agents?.[a.agent] !== false && !(config.skip_homes ?? []).map(h => real(env.expand(h))).includes(real(a.home)));
}

/** Accounts that T3 Code and Beige Code run. Only driver, enabled and homePath are looked at. */
function instances(env) {
  const out = [];
  for (const [folder, off] of [[env.env.T3_USERDATA || join(env.home, '.t3', 'userdata'), true], [env.env.BEIGE_USERDATA || join(env.home, '.beige', 'userdata'), false]])
    for (const i of Object.values(peekJson(join(folder, 'settings.json')).providerInstances ?? {}))
      if (i && typeof i === 'object' && (i.enabled === true || (!off && i.enabled !== false))) out.push({driver: i.driver, home: i.config?.homePath});
  return out;
}

export function claudeHomes(env) {
  const usual = join(env.home, '.claude');
  const homes = isDir(usual) || env.tool('claude') ? [usual] : [];
  if (env.env.CLAUDE_CONFIG_DIR) homes.push(env.env.CLAUDE_CONFIG_DIR);
  for (const i of instances(env)) if (i.driver === 'claudeAgent' && typeof i.home === 'string' && i.home) homes.push(env.expand(i.home));
  let beside = [];
  try { beside = readdirSync(env.home).filter(n => n.startsWith('.claude-')).sort(); } catch { /* no home yet */ }
  for (const n of beside) if (existsSync(join(env.home, n, 'plugins', 'installed_plugins.json'))) homes.push(join(env.home, n));
  const seen = new Set();
  return homes.filter(h => { const k = real(h); return seen.has(k) ? false : seen.add(k); });
}

/** T3 Code gives Antigravity a folder of its own per account. The old installer links its plugins to ~/.gemini. One that is not linked does not see them. */
function linkedAntigravity(env) {
  const root = join(env.env.T3_USERDATA || join(env.home, '.t3', 'userdata'), 'providers', 'antigravity');
  try { return readdirSync(root).map(n => join(root, n, 'config')).filter(isDir); } catch { return []; }
}

const allowed = (agents, agent) => !(agents?.not ?? []).includes(agent) && (!(agents?.only ?? []).length || agents.only.includes(agent));

/**
 * Where a package goes on this computer.
 * A place is {id, agent, home, shown, units?, tool?, by?, parts, trust?, cannot?}: units are folders the client writes
 * itself, tool is a copy the agent's own command makes, by means that the agent reads another agent's copy, and cannot
 * says why nothing is put there.
 */
export function places(ctx, pkg) {
  const {env, agents, folders} = ctx;
  const files = pkg.files;
  const root = pkg.project ? join(folders.scoped, String(pkg.project), pkg.name) : join(folders.market, 'plugins', pkg.name);
  const out = [{id: 'root', agent: '', home: root, shown: env.short(root), units: [{dir: root, files: whole(files, {name: pkg.name, tree: pkg.tree, folder: root, scoped: Boolean(pkg.project)}), as: {folder: root, root, name: pkg.name}}], parts: []}];
  const parts = partsOf(files), skills = skillsOf(files);
  const missing = way => [...parts].filter(([key]) => !TAKES[way].includes(key)).map(([, title]) => title);
  if (pkg.project) return [...out, ...inCheckouts(ctx, pkg, root, skills, [...parts.values()])];
  const mine = agents.filter(a => allowed(pkg.agents, a.agent));
  const flatPlace = (a, folder, way = 'flat') => ({
    id: `${a.agent}|${a.home}`, agent: a.agent, home: a.home, shown: env.short(folder), parts: missing(way),
    units: skills.map(skill => { const dir = join(folder, `${pkg.name}-${skill}`); return {dir, files: flat(files, {name: pkg.name, skill, folder: dir, root}), as: {flat: skill, folder: dir, root, name: pkg.name}}; }),
  });
  const toolPlace = (a, way, tool, more = {}) => ({id: `${a.agent}|${a.home}`, agent: a.agent, home: a.home, shown: env.short(a.home), parts: missing(way), tool, as: {folder: root, root, name: pkg.name}, ...more});
  const given = new Map(); // agent => how it got the package
  for (const a of mine) {
    const id = `${a.agent}|${a.home}`;
    const cannot = why => out.push({id, agent: a.agent, home: a.home, shown: env.short(a.home), parts: [], cannot: why});
    if (a.agent === 'claude') {
      if (!a.tool) { cannot('The claude command is not on this computer.'); continue; }
      out.push(toolPlace(a, 'claude', claude(ctx, a, pkg, root)));
      if (real(a.home) === real(join(env.home, '.claude'))) given.set('claude', id);
    } else if (a.agent === 'codex') {
      if (files.has('.codex-plugin/plugin.json') && a.tool) out.push(toolPlace(a, 'codex', codex(ctx, a, pkg, root), parts.has('hooks') ? {trust: TRUST.codex} : {}));
      else { out.push(flatPlace(a, join(a.home, 'skills'), 'codex-flat')); if (real(a.home) === real(join(env.home, '.codex'))) given.set('codex-flat', id); }
    } else if (a.agent === 'antigravity') {
      if (!a.tool) { cannot('The agy command is not on this computer.'); continue; }
      out.push(toolPlace(a, 'antigravity', antigravity(ctx, a, pkg, root), {alike: 'skills'}));
    } else if (a.agent === 'grok') {
      if (given.has('claude')) out.push({id, agent: 'grok', home: a.home, shown: env.short(a.home), parts: missing('grok'), by: given.get('claude')});
      else if (!a.tool) cannot('The grok command is not on this computer.');
      else {
        // Grok installs from a folder only with --trust, which also trusts hooks and servers. That is the person's step, so they stay out.
        const runs = parts.has('hooks') || parts.has('servers');
        const calm = join(folders.calm, pkg.name);
        if (runs) out[0].units.push({dir: calm, files: whole(files, {name: pkg.name, tree: pkg.tree, folder: root, hooks: false}), as: {folder: calm, root, name: pkg.name}});
        const place = toolPlace(a, 'grok', grok(ctx, a, pkg, runs ? calm : root));
        out.push(runs ? {...place, parts: [...place.parts, ...['hooks', 'servers'].filter(p => parts.has(p)).map(p => parts.get(p))], trust: `Its hooks and servers stay out until you trust them: grok plugin install ${env.short(root)}`} : place);
      }
    } else if (a.agent === 'muse') {
      if (given.has('codex-flat')) out.push({id, agent: 'muse', home: a.home, shown: env.short(a.home), parts: missing('flat'), by: given.get('codex-flat')});
      else if (!a.tool) cannot('The muse command is not on this computer.');
      else out.push(toolPlace(a, 'muse', muse(ctx, a, pkg, root), parts.has('hooks') || parts.has('servers') ? {trust: TRUST.muse} : {}));
    } else if (a.agent === 'cursor') {
      if (given.has('codex-flat')) out.push({id, agent: 'cursor', home: a.home, shown: env.short(a.home), parts: missing('flat'), by: given.get('codex-flat')});
      else out.push(flatPlace(a, join(a.home, 'skills')));
    } else out.push(flatPlace(a, join(a.home, 'skills')));
  }
  return once(out);
}

/** Two agents whose folders are one on disk get one copy. */
function once(places) {
  const seen = new Map();
  for (const place of places) {
    if (!place.units?.length) continue;
    const key = place.units.map(u => join(real(dirname(u.dir)), basename(u.dir))).join('\0');
    if (seen.has(key)) { place.by = seen.get(key); delete place.units; } else seen.set(key, place.id);
  }
  return places;
}

/**
 * A package of a project goes only where that project lies: into the folder its person named and every repository below
 * it, as links to the one copy. No agent looks for skills above the root of a repository.
 */
function inCheckouts({env, config}, pkg, root, skills, parts) {
  const named = (config.checkouts?.[pkg.project] ?? []).map(p => env.expand(p));
  const none = (id, why) => ({id, agent: 'checkout', home: '', shown: '', parts: [], cannot: why});
  if (named.length === 0) return [none('checkout|none', `Nobody said where the project ${JSON.stringify(pkg.projectName)} lies on this computer: quartermaster link ${pkg.project} <folder>`)];
  const out = named.filter(f => !isDir(f)).map(f => none(`checkout|${f}`, `${env.short(f)} is not there.`));
  for (const folder of new Set(named.filter(isDir).flatMap(f => [f, ...repositories(f)]))) out.push({
    id: `checkout|${folder}`, agent: 'checkout', home: folder, shown: env.short(folder), parts,
    // A skills folder that is a link itself belongs to some other place.
    units: skills.flatMap(skill => ['.agents', '.claude'].filter(d => real(join(folder, d, 'skills')) === join(real(folder), d, 'skills')).map(d => ({dir: join(folder, d, 'skills', skill), link: join(root, 'skills', skill)}))),
  });
  return out;
}

// Agents with a plugin command. Each has: find() where its copy lies, or null; other() the same plugin from someone else;
// install() and remove(). They answer nothing: the client reads the copy back to see what happened.

const must = async work => { const r = await work; if (!r.ok) throw new Error(`${basename(r.command.split(' ')[0])}: ${r.err.split('\n').filter(l => l.trim()).slice(-2).join(' ').slice(0, 300)}`); return r; };

function claude({env, folders}, a, pkg, root) {
  const id = `${pkg.name}@${MARKET}`;
  const extra = real(a.home) === real(join(env.home, '.claude')) ? {CLAUDE_CONFIG_DIR: ''} : {CLAUDE_CONFIG_DIR: a.home};
  if (!extra.CLAUDE_CONFIG_DIR) delete extra.CLAUDE_CONFIG_DIR;
  const run = (...args) => env.run(a.tool, ['plugin', ...args], {extra});
  const installed = () => peekJson(join(a.home, 'plugins', 'installed_plugins.json')).plugins ?? {};
  const entry = () => (installed()[id] ?? []).find(e => e.scope === 'user');
  const market = () => peekJson(join(a.home, 'plugins', 'known_marketplaces.json'))[MARKET]?.source?.path;
  return {
    line: a.home, shared: true,
    // Claude Code reads a plugin of a local marketplace from the marketplace's own folder.
    find: () => entry() && market() && real(market()) === real(folders.market) ? root : null,
    fresh: () => entry()?.version === expected(root),
    other: () => {
      const on = peekJson(join(a.home, 'settings.json')).enabledPlugins ?? {};
      return Object.keys(installed()).find(k => k.startsWith(pkg.name + '@') && k !== id && on[k] !== false) ?? null;
    },
    async install() {
      if (!market() || real(market()) !== real(folders.market)) {
        if (market()) await run('marketplace', 'remove', MARKET);
        await must(run('marketplace', 'add', folders.market));
      }
      await must(entry() ? run('update', id, '--scope', 'user') : run('install', id, '--scope', 'user'));
    },
    remove: async () => { if (entry()) await must(run('uninstall', id, '--scope', 'user')); },
  };
}
const expected = root => peekJson(join(root, '.claude-plugin', 'plugin.json')).version;

function codex({env, folders}, a, pkg, root) {
  const id = `${pkg.name}@${MARKET}`;
  const extra = {CODEX_HOME: a.home};
  const run = (...args) => env.run(a.tool, ['plugin', ...args], {extra});
  // The folder is called "local", or after the version when the package's Codex manifest names one. An older one may still lie beside it.
  const cache = join(a.home, 'plugins', 'cache', MARKET, pkg.name);
  const copy = () => { const own = peekJson(join(root, '.codex-plugin', 'plugin.json')).version, all = isDir(cache) ? readdirSync(cache).filter(v => isDir(join(cache, v))) : []; const v = [own, 'local', all.at(-1)].find(v => v && all.includes(v)); return v ? join(cache, v) : null; };
  return {
    line: a.home,
    find: () => tables(a.home).has(`plugins."${id}"`) ? copy() : null,
    other: () => [...tables(a.home)].find(([k, on]) => k.startsWith(`plugins."${pkg.name}@`) && k !== `plugins."${id}"` && on.enabled === 'true')?.[0].slice(9, -1) ?? null,
    async install() {
      const known = tables(a.home).get(`marketplaces.${MARKET}`)?.source;
      if (!known || real(known) !== real(folders.market)) {
        if (known) await run('marketplace', 'remove', MARKET);
        await must(run('marketplace', 'add', folders.market));
      }
      await must(run('add', id));
    },
    remove: async () => { if (tables(a.home).has(`plugins."${id}"`)) await must(run('remove', id)); },
  };
}

/** The tables of Codex's config.toml with their plain values. Enough to see which plugins and marketplaces it has. */
export function tables(home) {
  const out = new Map();
  let text = '', now = null;
  try { text = readFileSync(join(home, 'config.toml'), 'utf8'); } catch { return out; }
  for (const line of text.split('\n')) {
    const head = /^\s*\[([^[\]]+)\]\s*(?:#.*)?$/.exec(line);
    if (head) out.set(head[1].trim(), now = {});
    else if (now) { const v = /^\s*([\w-]+)\s*=\s*(.*?)\s*$/.exec(line); if (v) now[v[1]] = v[2].replace(/^(["'])(.*)\1.*$/, '$2'); }
  }
  return out;
}

function antigravity({env}, a, pkg, root) {
  const copy = join(a.home, 'config', 'plugins', pkg.name);
  const run = (...args) => env.run(a.tool, ['plugin', ...args]);
  return {
    line: a.home, folder: copy,
    find: () => isDir(copy) ? copy : null,
    other: () => null,
    install: async () => { await must(run('install', root)); },
    remove: async () => { if (isDir(copy)) await must(run('uninstall', pkg.name)); },
  };
}

function grok({env}, a, pkg, from) {
  const run = (...args) => env.run(a.tool, ['plugin', ...args], {extra: {GROK_HOME: a.home}});
  const repos = () => Object.values(peekJson(join(a.home, 'installed-plugins', 'registry.json')).repos ?? {}).filter(r => r?.plugins?.[pkg.name]);
  const ours = () => repos().find(r => real(r.kind?.source_path ?? '') === real(from));
  return {
    line: a.home,
    find: () => isDir(ours()?.path) ? ours().path : null,
    other: () => { const r = repos().find(x => x.path !== ours()?.path); return r ? `${pkg.name} from ${r.kind?.source_path ?? 'elsewhere'}` : null; },
    async install() {
      if (ours()) await must(run('uninstall', pkg.name));
      await must(run('install', from, '--trust'));
    },
    remove: async () => { if (ours()) await must(run('uninstall', pkg.name)); },
  };
}

function muse({env, folders}, a, pkg, root) {
  const run = (...args) => env.run(a.tool, ['plugins', ...args]);
  const entry = () => peekJson(join(a.home, 'plugins', 'installed.json')).plugins?.[pkg.name];
  const ours = () => { const e = entry(); return e && real(e.source?.path ?? '') === real(root) ? e : null; };
  return {
    line: a.home,
    find: () => { const path = ours()?.cache_path; return path && isDir(join(a.home, path)) ? join(a.home, path) : null; },
    other: () => entry() && !ours() ? `${pkg.name} from ${entry().source?.path ?? 'elsewhere'}` : null,
    async install() {
      const known = peekJson(join(a.home, 'plugins', 'marketplaces.json')).marketplaces?.[MARKET]?.source?.path;
      if (known && real(known) !== real(folders.market)) await run('marketplace', 'remove', MARKET);
      await must(known && real(known) === real(folders.market) ? run('marketplace', 'update', MARKET) : run('marketplace', 'add', MARKET, folders.market));
      if (ours()) await must(run('remove', pkg.name));
      await must(run('install', `${pkg.name}@${MARKET}`));
    },
    remove: async () => { if (ours()) await must(run('remove', pkg.name)); },
  };
}

/** Does the copy an agent made hold what it was given? @returns {string[]} files that are missing or differ */
export function lacking(place, given, copy) {
  const have = new Map(listOf(copy).map(f => [f[0], f[3]]));
  return listOf(given).filter(([path, , , hash]) => (place.alike === 'skills' ? path.startsWith('skills/') : true) && have.get(path) !== hash).map(f => f[0]);
}

export {versionOf};
export const copyOf = place => { const at = place.tool.find(); return at === null ? null : readTree(at); };
