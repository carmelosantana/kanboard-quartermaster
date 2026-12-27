// Lists every skill every agent on this computer has, whoever put it there. It only reads, asks no server, and works
// before this computer is enrolled. With something to compare to, it says which copies are the same, differ or are missing.
import {existsSync, lstatSync, readdirSync, readlinkSync} from 'node:fs';
import {join} from 'node:path';
import {detect, tables, TITLES} from './agents.mjs';
import {MARKET} from './convert.mjs';
import {readTree, peekJson, treeHash} from './files.mjs';
import {OLD_MARKET, oldInstaller} from './old.mjs';

const ROOT = '${CLAUDE_PLUGIN_ROOT}';
const folders = path => { try { return readdirSync(path, {withFileTypes: true}).filter(e => e.isDirectory() || e.isSymbolicLink()).map(e => e.name).sort(); } catch { return []; } };
const linked = path => { try { return lstatSync(path).isSymbolicLink() ? readlinkSync(path) : null; } catch { return null; } };

/** The hash of a skill without what a converter changes: its name line, the paths of this computer and the names of the skills beside it. */
export function plainHash(files, pkg, skill) {
  const out = new Map();
  for (const [path, f] of files) {
    if (path === 'agents/openai.yaml' && f.bytes.toString() === 'policy:\n  allow_implicit_invocation: false\n') continue;
    if (!/\.(?:md|mdc|markdown)$/i.test(path)) { out.set(path, f); continue; }
    let t = f.bytes.toString('utf8');
    if (path === 'SKILL.md') t = t.replace(/^name:.*$/m, `name: ${skill}`);
    if (pkg) t = t.replace(new RegExp(`(?:[A-Za-z]:)?/[^\\s"'\`()<>]*/(?:plugins|calm|scoped/\\d+)/${pkg}(?![\\w-])`, 'g'), ROOT).replace(new RegExp(`(\\.\\./)${pkg}-`, 'g'), '$1');
    t = t.replace(new RegExp(`(?:[A-Za-z]:)?/[^\\s"'\`()<>]*/${pkg ? pkg + '-' : ''}${skill}(?=[/"'\`\\s])`, 'g'), '${CLAUDE_SKILL_DIR}');
    out.set(path, {bytes: Buffer.from(t.replaceAll('${CLAUDE_SKILL_DIR}', '<skill>').replaceAll(`${ROOT}/skills/${skill}`, '<skill>')), x: f.x});
  }
  return treeHash(out);
}

/** Every place with every skill in it. */
export function scan(env, config = {}, lock = {packages: {}}) {
  const names = new Set(Object.values(lock.packages).map(p => p.name)), found = [];
  const ours = new Set(Object.values(lock.packages).flatMap(p => Object.values(p.places).flatMap(x => [...Object.keys(x.units ?? {}), ...(x.copy ? [x.copy.dir] : [])])));
  const flat = (agent, home, folder, known, mark = () => null) => {
    for (const name of folders(folder)) {
      if (name.startsWith('.')) continue;
      const path = join(folder, name);
      if (!existsSync(join(path, 'SKILL.md'))) continue;
      const pkg = [...known].filter(p => name.startsWith(p + '-')).sort((a, b) => b.length - a.length)[0] ?? '';
      const skill = pkg ? name.slice(pkg.length + 1) : name;
      const from = ours.has(path) ? 'quartermaster' : linked(path) ? 'a link' : mark(path) ?? 'someone else';
      found.push({agent, home, path, package: pkg, skill, from, hash: plainHash(readTree(path), pkg, skill)});
    }
  };
  const plugin = (agent, home, folder, name, from) => {
    const root = join(folder, 'skills');
    for (const skill of folders(root)) if (existsSync(join(root, skill, 'SKILL.md'))) found.push({agent, home, path: join(root, skill), package: name, skill, from, hash: plainHash(readTree(join(root, skill)), name, skill)});
  };
  return {found, flat, plugin, names, agents: detect(env, config)};
}

export function check(env, state, {against} = {}) {
  const config = state.config(), lock = state.lock();
  const s = scan(env, config, lock);
  const want = new Map(); // package => {skill: hash}
  const known = new Set(s.names);
  if (against) for (const name of folders(join(against, 'plugins'))) { known.add(name); want.set(name, sourceSkills(join(against, 'plugins', name), name)); }
  else for (const p of Object.values(lock.packages)) if (!p.project) want.set(p.name, listSkills(p, state));
  const old = path => existsSync(join(path, '.marketplace-managed')) ? 'the old installer' : null;
  const market = id => id === MARKET ? 'quartermaster' : id === OLD_MARKET ? 'the old installer' : `the marketplace ${id}`;
  for (const a of s.agents) {
    if (a.agent === 'claude') {
      s.flat('claude', a.home, join(a.home, 'skills'), known);
      const on = peekJson(join(a.home, 'settings.json')).enabledPlugins ?? {}, places = peekJson(join(a.home, 'plugins', 'known_marketplaces.json'));
      for (const [id, entries] of Object.entries(peekJson(join(a.home, 'plugins', 'installed_plugins.json')).plugins ?? {})) {
        const [name, from] = id.split('@'), at = places[from]?.source?.source === 'directory' ? join(places[from].source.path, 'plugins', name) : entries.find(e => e.scope === 'user')?.installPath;
        if (at && on[id] !== false && entries.some(e => e.scope === 'user')) s.plugin('claude', a.home, at, name, market(from));
      }
    } else if (a.agent === 'codex') {
      s.flat('codex', a.home, join(a.home, 'skills'), known);
      for (const [table, values] of tables(a.home)) {
        const id = /^plugins\."([^@"]+)@([^"]+)"$/.exec(table);
        if (!id || values.enabled !== 'true') continue;
        const cache = join(a.home, 'plugins', 'cache', id[2], id[1]);
        const version = folders(cache).at(-1);
        if (version) s.plugin('codex', a.home, join(cache, version), id[1], market(id[2]));
      }
    } else if (a.agent === 'antigravity') {
      s.flat('antigravity', a.home, join(a.home, 'config', 'skills'), known);
      for (const name of folders(join(a.home, 'config', 'plugins'))) {
        const at = join(a.home, 'config', 'plugins', name), m = peekJson(join(at, 'plugin.json'));
        s.plugin('antigravity', a.home, at, name, lock.packages && Object.values(lock.packages).some(p => p.name === name && p.places[`antigravity|${a.home}`]?.ours) ? 'quartermaster' : m.extensions?.carmelosantana?.managed ? 'the old installer' : 'someone else');
      }
    } else if (a.agent === 'grok') {
      s.flat('grok', a.home, join(a.home, 'skills'), known);
      for (const r of Object.values(peekJson(join(a.home, 'installed-plugins', 'registry.json')).repos ?? {})) for (const name of Object.keys(r?.plugins ?? {})) s.plugin('grok', a.home, r.path, name, /quartermaster/.test(r.kind?.source_path ?? '') ? 'quartermaster' : 'someone else');
    } else if (a.agent === 'muse') {
      for (const [name, p] of Object.entries(peekJson(join(a.home, 'plugins', 'installed.json')).plugins ?? {})) if (p?.cache_path && p.enabled !== false) s.plugin('muse', a.home, join(a.home, p.cache_path), name, /quartermaster/.test(p.source?.path ?? '') ? 'quartermaster' : 'someone else');
    } else s.flat(a.agent, a.home, join(a.home, 'skills'), known, old);
  }
  s.flat('shared', join(env.home, '.agents'), join(env.home, '.agents', 'skills'), known);

  const places = [];
  for (const a of [...s.agents, {agent: 'shared', home: join(env.home, '.agents')}]) {
    const here = s.found.filter(f => f.agent === a.agent && f.home === a.home);
    if (a.agent === 'shared' && !here.length) continue;
    const skills = here.map(f => ({name: f.package ? `${f.package}:${f.skill}` : f.skill, path: env.short(f.path), from: f.from, state: !want.has(f.package) ? 'other' : want.get(f.package)[f.skill] === undefined ? 'extra' : want.get(f.package)[f.skill] === f.hash ? 'same' : 'differs'}));
    const seen = new Map();
    for (const f of here) seen.set(`${f.package}:${f.skill}`, (seen.get(`${f.package}:${f.skill}`) ?? 0) + 1);
    const missing = a.agent === 'shared' ? [] : [...want].flatMap(([pkg, list]) => Object.keys(list).filter(k => !seen.has(`${pkg}:${k}`)).map(k => `${pkg}:${k}`));
    places.push({agent: a.agent, title: TITLES[a.agent] ?? 'Shared folder', home: env.short(a.home), command: Boolean(a.tool), skills, missing, twice: [...seen].filter(([, n]) => n > 1).map(([k]) => k)});
  }
  const variants = new Map();
  for (const f of s.found) if (f.package) { const k = `${f.package}:${f.skill}`; (variants.get(k) ?? variants.set(k, new Map()).get(k)).set(f.hash, [...(variants.get(k).get(f.hash) ?? []), env.short(f.path)]); }
  return {compared: against ? env.short(against) : want.size ? 'what this computer should have' : '', places, drift: [...variants].filter(([, v]) => v.size > 1).map(([name, v]) => ({name, copies: [...v.values()]})), timer: oldInstaller(env).timer};
}

function sourceSkills(folder, name) {
  const out = {}, root = join(folder, 'skills');
  for (const skill of folders(root)) if (existsSync(join(root, skill, 'SKILL.md'))) out[skill] = plainHash(readTree(join(root, skill)), name, skill);
  return out;
}

function listSkills(p, state) {
  const out = {}, by = new Map();
  for (const [path, x, , hash] of p.list) { const m = /^skills\/([^/]+)\/(.+)$/.exec(path); if (m) (by.get(m[1]) ?? by.set(m[1], new Map()).get(m[1])).set(m[2], {bytes: state.get(hash), x: Boolean(x)}); }
  for (const [skill, files] of by) if (files.has('SKILL.md')) out[skill] = plainHash(files, p.name, skill);
  return out;
}


