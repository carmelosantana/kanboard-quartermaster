#!/usr/bin/env node
// Quartermaster on this computer. Needs Node 20 or newer and nothing else.
import {parseArgs} from 'node:util';
import {check} from './lib/check.mjs';
import {Client, VERSION} from './lib/client.mjs';
import {TITLES} from './lib/agents.mjs';
import {timer} from './lib/timer.mjs';

const HELP = `quartermaster ${VERSION}: keeps the skills of your agents in step with your Kanboard

  check [--against <marketplace folder>]   list every skill of every agent here; changes nothing
  enrol <address> <code> [--name <name>]   connect this computer, with a code from "My computers"
  status                                   what is installed here and what waits
  sync                                     bring this computer in step now
  run [--every <seconds>]                  the same again and again, until you stop it
  undo <package>                           go back to the version before, until there is a new one
  resume <package>                         take the newer version after all
  restore <package>                        put back a copy that was edited or removed here (a copy is kept)
  link <project number> <folder>           say where a project lies here; its skills go there. "unlink" takes them away
  timer on|off|status [--every <minutes>]  run by itself in the background, 15 minutes apart unless you say otherwise
  takeover [--agent <name>] [--apply] [--include-changed]
                                           take skills over from the old ./install; without --apply it only lists
  confirm on|off, allow <package>          make every new version also wait for a word on this computer
  push <checkout> [--package <name>] [--project <number>] [--watch]
                                           send the packages of its newest commit; a person releases them on Kanboard
  propose <package> [--title <text>] [--into <checkout>]
                                           send what you changed in a copy here; --into also writes a branch there
  leave [--clear]                          forget the board; --clear also removes what it installed

  Every command takes --json. Accepting new versions happens on your Kanboard or in Beige Code, never here.`;

const options = {json: {type: 'boolean'}, against: {type: 'string'}, name: {type: 'string'}, every: {type: 'string'}, clear: {type: 'boolean'}, 'accept-older': {type: 'boolean'}, quiet: {type: 'boolean'}, help: {type: 'boolean', short: 'h'}, version: {type: 'boolean'}, wait: {type: 'string'},
  package: {type: 'string', multiple: true}, project: {type: 'string'}, watch: {type: 'boolean'}, force: {type: 'boolean'}, title: {type: 'string'}, note: {type: 'string'}, agent: {type: 'string', multiple: true}, apply: {type: 'boolean'}, 'include-changed': {type: 'boolean'}, 'even-with-timer': {type: 'boolean'}, into: {type: 'string'}, by: {type: 'string'}, branch: {type: 'string'}};

/** @returns {Promise<number>} the exit code: 0 all right, 1 something needs a look, 2 it did not work, 3 Kanboard is away */
async function main() {
  let args;
  try { args = parseArgs({options, allowPositionals: true}); } catch (e) { console.error(e.message); return 2; }
  const {values: o, positionals: [command = o.version ? 'version' : 'help', ...rest]} = args;
  const need = (n, usage) => { if (rest.length !== n) throw new Error(`Use it like this: quartermaster ${usage}`); return rest; };
  if (o.help || command === 'help') { console.log(HELP); return 0; }
  if (command === 'version') { console.log(VERSION); return 0; }
  const say = m => o.json || o.quiet || console.log(m);
  const client = new Client({say});
  const tell = (value, text) => { if (o.json) console.log(JSON.stringify(value, null, 2)); else if (!o.quiet) for (const l of [text(value)].flat()) console.log(l); };
  const sync = more => client.sync({acceptOlder: o['accept-older'], wait: Number(o.wait ?? 60) * 1000, ...more});
  const synced = r => { tell(r, showSync); return r.away ? 3 : r.packages.some(p => ['failed', 'conflict', 'edited'].includes(p.state)) ? 1 : 0; };
  switch (command) {
    case 'check': { const r = check(client.env, client.state, {against: o.against && client.env.expand(o.against)}); tell(r, showCheck); return r.places.some(p => p.missing.length || p.skills.some(s => s.state === 'differs')) ? 1 : 0; }
    case 'enrol': case 'enroll': { const [url, code] = need(2, 'enrol <address> <code>'); tell(await client.enrol({url, code, name: o.name, by: o.by}), r => `This computer now belongs to ${r.user} on ${r.url} as "${r.device}". Next: quartermaster sync`); return 0; }
    case 'status': { const r = client.status(); tell(r, showStatus); return 0; }
    case 'sync': need(0, 'sync'); return synced(await sync());
    case 'undo': case 'resume': case 'restore': case 'allow': return synced(await sync({[command]: need(1, `${command} <package>`)[0]}));
    case 'link': case 'unlink': { const [project, folder] = need(2, `${command} <project number> <folder>`); if (!/^[1-9]\d*$/.test(project)) throw new Error('The first word is the number of the project on Kanboard.'); client.link(Number(project), folder, command === 'link'); return client.enrolled() ? synced(await sync()) : 0; }
    case 'confirm': { const [word] = need(1, 'confirm on|off'); if (!['on', 'off'].includes(word)) throw new Error('Use it like this: quartermaster confirm on|off'); client.confirm(word === 'on'); say(word === 'on' ? 'New versions now also wait for "quartermaster allow <package>" on this computer.' : 'What you accept on Kanboard installs here by itself again.'); return 0; }
    case 'timer': { const r = await timer(client.env, need(1, 'timer on|off|status')[0], {minutes: Number(o.every ?? 15)}); tell(r, x => x.on ? `The timer is on${x.minutes ? `, every ${x.minutes} minutes` : ''}: ${x.files.map(f => client.env.short(f)).join(', ')}` : 'The timer is off.'); return 0; }
    case 'takeover': {
      need(0, 'takeover [--agent <name>] [--apply]');
      const r = await client.takeover({agents: o.agent ?? [], apply: o.apply, changed: o['include-changed'], anyway: o['even-with-timer']});
      tell(r, x => o.apply ? [`${x.applied.length} taken over.`, ...showSync(x.sync)] : [
        ...x.rows.map(w => `${w.take ? 'would take over' : 'would leave   '}  ${(TITLES[w.agent] ?? 'Checkout').padEnd(12)} ${client.env.short(w.what)}  ${w.same ? 'the same as on the board' : w.old ? 'from the old installer' : 'different, and nobody knows whose: --include-changed takes it too'}`),
        x.rows.length ? 'Nothing was changed. Add --apply to do it.' : 'Nothing is in the way.', ...(x.timer ? ['The old installer still runs every 15 minutes. Switch it off first: systemctl --user disable --now skills-sync.timer'] : [])]);
      return 0;
    }
    case 'push': {
      const r = await client.push(client.env.expand(need(1, 'push <checkout>')[0]), {only: o.package ?? [], project: Number(o.project ?? 0), force: o.force, watch: o.watch});
      tell(r, x => [`${x.repo} at ${x.commit.slice(0, 10)}: ${x.packages.filter(p => p.state === 'new').length} new, ${x.packages.filter(p => p.state === 'same').length} the same, ${x.packages.filter(p => !['new', 'same'].includes(p.state)).length} not sent. A person releases them on Kanboard.`, ...(x.dirty ? ['Changes that are not committed were not sent.'] : []), ...(x.elsewhere.length ? [`These lie in other repositories and were not sent: ${x.elsewhere.join(', ')}`] : []), ...x.packages.flatMap(p => p.warnings.map(w => `${p.name}: ${w}`))]);
      return r.packages.some(p => p.state === 'failed') ? 1 : 0;
    }
    case 'propose': {
      const r = await client.propose(need(1, 'propose <package>')[0], {title: o.title, note: o.note, into: o.into, to: o.branch});
      tell(r, x => [x.kind === 'version' ? `Saved as version ${x.version} of the package. It waits for a release.` : `Suggested: ${x.title}`, ...x.files.map(f => '  ' + f), ...(x.old ? [`Careful: this is made on an older version. The newest one is ${x.old}.`] : []), x.url, ...(x.branch ? [`Branch ${x.branch.branch} is in ${client.env.short(x.branch.root)}. Nothing was pushed.`] : []), ...x.elsewhere.map(e => `Some files come from ${e.repo}. Change them there: ${e.files.join(', ')}`)]);
      return 0;
    }
    case 'leave': tell(await client.leave({clear: o.clear, wait: Number(o.wait ?? 60) * 1000}), r => [r.left ? `This computer left ${r.left}.` : 'This computer was not connected.', ...(r.kept.length ? [`Your edited copies are in ${client.env.short(client.folders.kept)}: ${r.kept.join(', ')}`] : []), ...(r.told ? [] : ['Kanboard could not be told. Sign this computer out there, under "My computers".'])]); return 0;
    case 'run': {
      const every = Math.max(60, Number(o.every ?? 900)) * 1000;
      let stop = false, wake = () => {};
      for (const signal of ['SIGINT', 'SIGTERM']) process.once(signal, () => { stop = true; wake(); });
      while (!stop) {
        try { synced(await sync()); } catch (e) { console.error(e.message); }
        if (!stop) await new Promise(go => { const t = setTimeout(go, every); wake = () => { clearTimeout(t); go(); }; });
      }
      return 0;
    }
    default: throw new Error(`There is no "${command}". See: quartermaster help`);
  }
}

function showSync(r) {
  return [
    ...(r.away ? [`Kanboard is away: ${r.away} What is installed stays as it is.`] : []),
    ...(r.sent ?? []).map(c => `${c.name} ${c.version} was sent and waits for a release`),
    ...r.changed.map(c => c.version ? `${c.name} is now version ${c.version}` : `${c.name} was removed`),
    ...(r.changed.length || r.away ? [] : ['Nothing to do.']),
    ...r.packages.filter(p => p.state !== 'current').map(p => `${p.name}: ${p.state}. ${p.note}`),
    ...showWaiting(r), ...r.warnings.map(w => 'Note: ' + w),
  ];
}
const showWaiting = r => [...r.waiting.declined.map(p => `${p.name}: you said no to version ${p.version}`), ...(r.waiting.packages.length ? [`${r.waiting.packages.length} waiting for your yes: ${r.waiting.packages.map(p => p.name + (p.project ? ` (${p.project})` : '')).join(', ')}`, `Look at them here: ${r.waiting.url}`] : [])];

function showStatus(r) {
  return [
    r.enrolled ? `${r.device} belongs to ${r.user} on ${r.url}` : 'This computer is not connected to a board.',
    ...(r.unfinished ? ['The last run was cut short. The next one finishes it.'] : []),
    ...r.packages.flatMap(p => [`${p.state.padEnd(11)} ${p.name} ${p.version}${p.project ? ` for ${p.project}` : ''}${p.note ? `: ${p.note}` : ''}`, ...p.places.filter(x => x.state !== 'current' || x.note).map(x => `            ${x.agent === 'checkout' ? '' : (TITLES[x.agent] ?? '') + ' '}${x.folder} ${x.state === 'current' ? '' : x.state + ': '}${x.note ?? ''}`)]),
    ...showWaiting(r), ...r.warnings.map(w => 'Note: ' + w),
  ];
}

function showCheck(r) {
  const out = [];
  for (const p of r.places) {
    const n = s => p.skills.filter(x => x.state === s).length;
    out.push(`${p.title.padEnd(14)} ${p.home}`, `  ${p.skills.length} skills${r.compared ? `: ${n('same')} the same, ${n('differs')} different, ${p.missing.length} missing, ${n('other') + n('extra')} from elsewhere` : ''}${p.command ? '' : ' (its command is not here)'}`);
    for (const s of p.skills.filter(x => x.state === 'differs')) out.push(`  differs  ${s.name}  ${s.path}  (${s.from})`);
    if (p.missing.length) out.push(`  missing  ${p.missing.slice(0, 8).join(', ')}${p.missing.length > 8 ? ` and ${p.missing.length - 8} more` : ''}`);
    if (p.twice.length) out.push(`  twice    ${p.twice.join(', ')}`);
  }
  if (r.drift.length) out.push('', `${r.drift.length} skills are not the same everywhere:`, ...r.drift.map(d => `  ${d.name}: ${d.copies.map(c => c.join(' = ')).join('  |  ')}`));
  if (r.timer) out.push('', 'The old installer still runs every 15 minutes (skills-sync.timer).');
  if (r.compared) out.push('', `Compared to ${r.compared}.`);
  return out;
}

process.exitCode = await main().catch(e => { console.error(e.message); if (process.env.QM_DEBUG) console.error(e.stack); return 2; });
