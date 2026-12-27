// Takes skills over from the old "./install", one agent at a time and only when asked. Without "apply" it only lists.
// Whatever is replaced is copied into the client's "kept" folder first.
import {existsSync, lstatSync, readlinkSync} from 'node:fs';
import {basename, join} from 'node:path';
import {plainHash} from './check.mjs';
import {listOf, peekJson, readTree, remove, writeTree} from './files.mjs';
import {OLD_MARKET} from './old.mjs';
import {detect, TITLES} from './agents.mjs';

/** What stands in the way of a package here, as the last sync found it. */
export function obstacles(env, lock, only = []) {
  const rows = [];
  for (const [key, p] of Object.entries(lock.packages)) for (const [id, place] of Object.entries(p.places)) {
    if (!place.blocked?.length || (only.length && !only.includes(place.agent))) continue;
    for (const what of place.blocked) {
      const row = {package: p.name, key, id, agent: place.agent, home: env.short(place.home), what};
      if (/^[/~]|^[A-Za-z]:/.test(what)) {
        const link = linkOf(what), tree = link ? null : readTree(what);
        const name = basename(what), skill = place.agent === 'checkout' ? name : name.slice(p.name.length + 1);
        row.kind = place.agent === 'antigravity' ? 'plugin folder' : 'folder';
        row.link = link;
        row.old = existsSync(join(what, '.marketplace-managed')) || peekJson(join(what, 'plugin.json')).extensions?.carmelosantana?.managed === true || (link !== null && new RegExp(`/plugins/${p.name}/skills/`).test(link));
        row.same = tree !== null && row.kind === 'folder' && plainHash(tree, p.name, skill) === wanted(p, skill);
      } else {
        row.kind = 'plugin';
        row.old = what.endsWith('@' + OLD_MARKET) || / from .*\/marketplace\/plugins\//.test(what);
        row.same = false;
      }
      row.take = row.old || row.same;
      rows.push(row);
    }
  }
  return rows;
}
const linkOf = path => { try { return lstatSync(path).isSymbolicLink() ? readlinkSync(path) : null; } catch { return null; } };

function wanted(p, skill) {
  const root = Object.keys(p.places.root.units)[0], folder = join(root, 'skills', skill);
  return existsSync(folder) ? plainHash(readTree(folder), p.name, skill) : '';
}

/** Moves the listed obstacles out of the way. The next sync fills the places. */
export async function clear(env, config, rows, kept, say) {
  const agents = detect(env, config), done = [];
  for (const row of rows) {
    const a = agents.find(x => x.agent === row.agent && env.short(x.home) === row.home), short = env.short(row.what);
    if (row.kind !== 'plugin') {
      if (row.link) { remove(row.what); say(`Link removed: ${short}`); } else {
        const tree = readTree(row.what), to = join(kept, `takeover-${new Date().toISOString().slice(0, 10)}`, row.agent, basename(row.what));
        if (tree && !existsSync(to)) writeTree(to, tree);
        if (tree && listOf(readTree(to) ?? new Map()).length !== listOf(tree).length) throw new Error(`The copy of ${short} could not be kept, so it was not touched.`);
        if (row.agent === 'antigravity' && a?.tool) await env.run(a.tool, ['plugin', 'uninstall', row.package]);
        remove(row.what);
        say(`Taken over: ${short} (a copy is in ${env.short(to)})`);
      }
    } else {
      if (!a?.tool) throw new Error(`The command of ${TITLES[row.agent]} is not here, so ${row.what} stays.`);
      const [args, extra] = {
        claude: [['plugin', 'uninstall', row.what, '--scope', 'user'], a.home === join(env.home, '.claude') ? {} : {CLAUDE_CONFIG_DIR: a.home}],
        codex: [['plugin', 'remove', row.what], {CODEX_HOME: a.home}], grok: [['plugin', 'uninstall', row.package], {GROK_HOME: a.home}], muse: [['plugins', 'remove', row.package], {}],
      }[row.agent];
      const r = await env.run(a.tool, args, {extra});
      if (!r.ok) throw new Error(`${TITLES[row.agent]} did not let go of ${row.what}: ${r.err.slice(0, 200)}`);
      say(`Taken over: ${row.what} in ${TITLES[row.agent]}`);
    }
    done.push(row);
  }
  return done;
}
