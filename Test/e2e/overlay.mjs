// The client where the home folder lies on an overlay, as on a USB stick that forgets or in a container. A folder that came
// with the image cannot be renamed there. Three homes are made in one container and become an image; the second container
// works on top of it. Needs Docker and a Node image (NODE_IMAGE, node:24-slim), but no Kanboard and no network.
import {execFileSync} from 'node:child_process';
import {appendFileSync, existsSync, mkdirSync, readFileSync, readdirSync, renameSync, writeFileSync} from 'node:fs';
import {join} from 'node:path';

const mode = process.argv[2] ?? 'host';
if (mode === 'host') {
  const docker = (...args) => execFileSync('docker', args, {encoding: 'utf8', stdio: ['ignore', 'pipe', 'inherit']}).trim();
  const name = `kb-e2e-quartermaster-overlay-${process.pid}`, node = process.env.NODE_IMAGE ?? 'node:24-slim', plugin = join(import.meta.dirname, '..', '..');
  const again = (image, step, ...more) => ['run', '--name', name, '--network', 'none', '--pull', 'never', ...more, '-v', `${plugin}:/qm:ro`, image, 'node', '/qm/Test/e2e/overlay.mjs', step];
  try {
    docker(...again(node, 'bake'));
    docker('commit', name, name);
    docker('rm', name);
    console.log(docker(...again(name, 'use', '--rm')));
  } catch (e) { console.log(e.stdout ?? ''); process.exitCode = 1; } finally {
    for (const what of [['rm', '-f', name], ['rmi', name]]) try { execFileSync('docker', what, {stdio: 'ignore'}); } catch { /* gone already */ }
  }
} else await inside();

async function inside() {
  const {computer, fakeBoard, get, put, skill} = await import('../../client/test/kit.mjs');
  const ends = [], board = await fakeBoard({after: f => ends.push(f)});
  const pack = (n, names = ['prune', 'graft']) => Object.fromEntries([...names.map(s => [`skills/${s}/SKILL.md`, skill(s, `v${n}`)]), ['x.sh', `echo ${n}`]]);
  const start = async home => {
    board.entries = []; board.number = 0;
    board.give('orchard', pack(1));
    const c = await computer(board, {agents: ['claude', 'codex', 'opencode', 'pi'], home});
    const file = join(home, '.config/quartermaster/config.json');
    writeFileSync(file, JSON.stringify({...JSON.parse(readFileSync(file)), url: board.url})); // the port is another one each time
    return c;
  };
  const FLAT = ['.codex/skills', '.config/opencode/skills', '.pi/agent/skills']; // Cursor reads one of the others
  const own = {'.claude/CLAUDE.md': 'Mine', '.codex/AGENTS.md': 'Mine', '.codex/skills/other/SKILL.md': skill('other')};
  const homes = {
    'a new home': h => put(h, own),
    'skills that came with the image': async h => { put(h, own); await (await start(h)).client.sync(); },
    'what the old installer left in the image': h => put(h, {...own, ...Object.fromEntries(['prune', 'graft'].map(s => [`.codex/skills/orchard-${s}/SKILL.md`, skill(s, 'Old').replace(`name: ${s}`, `name: orchard-${s}`)])),
      '.claude/plugins/installed_plugins.json': JSON.stringify({version: 2, plugins: {'orchard@carmelosantana': [{scope: 'user', version: '1'}]}}), '.claude/settings.json': JSON.stringify({enabledPlugins: {'orchard@carmelosantana': true}})}),
  };
  const at = Object.keys(homes).map((_, i) => `/homes/${i}`);
  if (mode === 'bake') for (const [i, make] of Object.values(homes).entries()) { mkdirSync(at[i], {recursive: true}); await make(at[i]); }
  else {
    let bad = 0;
    const check = (what, good, seen = '') => { console.log(`${good ? 'PASS' : 'FAIL'}  ${what}${good || !seen ? '' : `\n      ${seen}`}`); bad += good ? 0 : 1; };
    let code = '';
    try { renameSync(join(at[1], '.codex/skills/orchard-prune'), join(at[1], '.codex/moved')); } catch (e) { code = e.code; }
    check('this is an overlay: a folder from the image cannot be renamed', code === 'EXDEV', code || 'It was renamed, so this run shows nothing.');
    for (const [i, title] of Object.keys(homes).entries()) {
      const home = at[i], c = await start(home), said = [];
      const step = async (what, more, state, text, skills = 'orchard-graft orchard-prune') => {
        try {
          const p = (await c.client.sync(more)).packages.find(x => x.name === 'orchard');
          const here = FLAT.map(d => existsSync(join(home, d)) ? readdirSync(join(home, d)).filter(n => n.startsWith('orchard-')).sort().join(' ') : '');
          const words = skills ? FLAT.map(d => /\nv(\d)\n$/.exec(get(home, d, 'orchard-prune/SKILL.md'))?.[1] ?? 'other') : [];
          if ((p?.state ?? 'gone') !== state || here.some(h => h !== skills) || words.some(w => w !== text)) said.push(`${what}: ${p?.state ?? 'gone'} ${p?.note ?? ''} [${here}] [${words}]`);
        } catch (e) { said.push(`${what}: ${e.message}`); }
      };
      if (i === 2) { await c.client.sync(); await c.client.takeover({apply: true, changed: true}); }
      await step('sync', {}, 'current', '1');
      board.give('orchard', pack(2), {version: 2});
      await step('a newer version', {}, 'current', '2');
      await step('undo', {undo: 'orchard'}, 'behind', '1');
      await step('resume', {resume: 'orchard'}, 'current', '2');
      for (const d of FLAT) appendFileSync(join(home, d, 'orchard-prune/SKILL.md'), 'Mine\n');
      await step('an edit', {}, 'edited', 'other');
      await step('restore', {restore: 'orchard'}, 'current', '2');
      board.give('orchard', pack(3, ['prune']), {version: 3});
      await step('one skill less', {}, 'current', '3', 'orchard-prune');
      board.take(1);
      await step('taken away', {}, 'gone', '', '');
      check(`${title}: ${i === 2 ? 'takeover, ' : ''}sync, update, undo, resume, edit, restore and removal`, !said.length, said.join('\n      '));
      const stages = ['.codex', '.config/opencode', '.pi/agent', '.local/share/quartermaster'].filter(d => existsSync(join(home, d, '.quartermaster-stage')));
      check(`${title}: nothing is left over, and the files of others are as they were`, !stages.length && !existsSync(join(home, '.local/share/quartermaster/journal.json')) && Object.entries(own).every(([f, text]) => get(home, f) === text), stages.join(' '));
    }
    process.exitCode = bad ? 1 : 0;
  }
  for (const end of ends) await end();
}
