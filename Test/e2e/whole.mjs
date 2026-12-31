// The end-to-end run of the plan, from the second line on: two people, an agent and three computers. The first line, the
// whole marketplace, is marketplace.mjs. Needs a fresh stack, because one person is taken out of a project.
import {createHash} from 'node:crypto';
import {existsSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, rmSync, statSync, writeFileSync} from 'node:fs';
import {createServer} from 'node:http';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {gzipSync} from 'node:zlib';
import {spawn} from 'node:child_process';
import {STACK, Computer, URL_BOARD, check, client, finish, inside, pages, people, qm, refused, rpc, run, sql} from './kit.mjs';

const ids = await people();
const skill = (name, text) => `---\nname: ${name}\ndescription: How to ${name} an apple tree.\n---\n\n# ${name}\n\n${text}\n`;
const wait = ms => new Promise(go => setTimeout(go, ms));
const make = async (user, name, files, scope = 'all', target = 0, project_id = 0) => {
  const {package: p} = await qm(user, 'create*Package', {name, files, project_id});
  await qm(user, 'release*Version', {package_id: p.id, version: 1});
  await qm(user, 'assign*Package', {package_id: p.id, scope, target});
  return p.id;
};
const seeOf = async (user, id) => { const r = await qm(user, 'get*Package', {package_id: id}); return r.package ?? r; };
const next = async (user, id, files, note = '') => { const r = await qm(user, 'save*Version', {package_id: id, base: (await seeOf(user, id)).head, files, note}); await qm(user, 'release*Version', {package_id: id, version: r.package.head}); return r.package.head; };
const waits = async (user, id) => (await qm(user, 'get*Waiting')).packages.find(p => p.package_id === id);
const yes = async (user, id) => { const w = await waits(user, id); return qm(user, 'decide*Version', {package_id: id, version: w.version, tree: w.tree, accept: true}); };
const states = r => r.packages.map(p => `${p.name} ${p.version} ${p.state}`).join(', ');
const stateOf = (r, name) => r.packages.find(p => p.name === name)?.state;
/** Everything the agents of a computer can read, as one hash. */
const disk = (c, ...folders) => { const h = createHash('sha256'); const walk = at => { for (const n of existsSync(at) ? readdirSync(at).sort() : []) { const p = join(at, n); statSync(p).isDirectory() ? walk(p) : h.update(p).update(readFileSync(p)); } }; for (const f of folders.length ? folders : ['.codex/skills', '.cursor/skills', '.claude/plugins', '.local/share/quartermaster/market']) walk(c.path(f)); return h.digest('hex').slice(0, 16); };

const ada = new Computer('ada-desk', ['codex', 'cursor']), desk = new Computer('ben-desk', ['claude', 'codex']), laptop = new Computer('ben-laptop', ['codex']);
await ada.enrol('ada');
for (const c of [desk, laptop]) await c.enrol('ben');
const notes = await make('admin', 'orchard-notes', {'skills/prune/SKILL.md': skill('prune', 'First.'), 'skills/graft/SKILL.md': skill('graft', 'First.')});
const own = await make('ada', 'orchard-rules', {'skills/rows/SKILL.md': skill('rows', 'Four metres.')}, 'project', ids.Orchard, ids.Orchard);
for (const id of [notes, own]) await yes('ben', id);
await yes('ada', notes);

await Promise.all([edited(), theRest()]);
await away();
finish();

/** 2. Both computers run by themselves, as the timer does it, and nobody types anything there. */
async function edited() {
  const loops = [desk, laptop].map(c => spawn(process.execPath, [client, 'run', '--every', '60'], {env: c.env, stdio: 'ignore'}));
  process.on('exit', () => { for (const l of loops) l.kill('SIGTERM'); }); // also when another check breaks off
  const reads = (c, text) => c.read('.codex/skills/orchard-notes-prune/SKILL.md')?.includes(text);
  const until = async done => { const from = Date.now(); while (!done() && Date.now() - from < 100000) await wait(250); return Date.now() - from; };
  try {
    await until(() => reads(desk, 'First.') && reads(laptop, 'First.'));
    const his = await pages('ben');
    await his.submit(his.page('package', {package_id: notes}), 'action=byItself', {on: '1'});
    const web = await pages('admin');
    await web.submit(web.page('file', {package_id: notes, path: 'skills/prune/SKILL.md'}), 'action=save', {path: 'skills/prune/SKILL.md', text: skill('prune', 'Edited on the board.'), note: 'Edit'});
    const v = (await seeOf('admin', notes)).head;
    await web.submit(web.page('compare', {package_id: notes, from: 1, to: v}), 'action=release', {version: v});
    const ms = await until(() => reads(desk, 'Edited on the board.') && reads(laptop, 'Edited on the board.'));
    check('2  an edit on the board reaches both computers of a person', reads(desk, 'Edited on the board.') && reads(laptop, 'Edited on the board.'), `saved and released as version ${v} on Kanboard's pages; both had it ${Math.round(ms / 1000)} s later, with the client looking once a minute`);
  } finally { for (const l of loops) l.kill('SIGTERM'); await Promise.all(loops.map(l => new Promise(go => l.once('exit', go)))); }
}

async function theRest() {
  // 3
  const two = await make('admin', 'two-hands', {'skills/pick/SKILL.md': skill('pick', 'First.')}, 'user', ids.ada);
  const both = await Promise.allSettled([qm('admin', 'save*Version', {package_id: two, base: 1, files: {'skills/pick/a.md': 'from one'}}), qm('admin', 'save*Version', {package_id: two, base: 1, files: {'skills/pick/b.md': 'from the other'}})]);
  const lost = both.filter(r => r.status === 'rejected').map(r => r.reason.message), kept = (await qm('admin', 'get*Version', {package_id: two, version: 2})).files.map(f => f.path);
  const loser = both[0].status === 'rejected' ? {'skills/pick/a.md': 'from one'} : {'skills/pick/b.md': 'from the other'};
  await qm('admin', 'save*Version', {package_id: two, base: 2, files: loser});
  const all = (await qm('admin', 'get*Version', {package_id: two, version: 3})).files.map(f => f.path);
  check('3  the second of two saves from one version is refused, and nothing is lost', lost.length === 1 && kept.length === 2 && all.length === 3, `refused: ${lost[0]}\nversion 2: ${kept.join(', ')}\nversion 3, after the second person began again from version 2: ${all.join(', ')}`);

  // 4
  const token = JSON.parse(await inside('php', '/var/www/app/plugins/Quartermaster/Test/e2e/token.php', String(ids.robo)));
  const mcp = async (method, params) => {
    const r = await fetch(URL_BOARD + '?controller=McpController&action=full&plugin=McpServer', {method: 'POST', headers: {'Content-Type': 'application/json', Accept: 'application/json, text/event-stream', Authorization: 'Basic ' + Buffer.from('robo:' + (token.token ?? token.plaintext ?? token)).toString('base64')}, body: JSON.stringify({jsonrpc: '2.0', id: 1, method, params})});
    const text = await r.text();
    const json = JSON.parse(text.startsWith('{') ? text : text.split('\n').find(l => l.startsWith('data:'))?.slice(5) ?? JSON.stringify({error: {message: `${r.status} ${text.slice(0, 200)}`}}));
    if (json.error) throw new Error(json.error.message);
    return json.result;
  };
  const tool = async (name, args) => { const r = await mcp('tools/call', {name, arguments: args}); return {no: Boolean(r.isError), text: r.content.map(c => c.text).join('')}; };
  const tools = (await mcp('tools/list', {})).tools.filter(t => t.name.startsWith('quartermaster_')).map(t => t.name);
  const saved = await tool('quartermaster_edit', {action: 'save', package_id: own, base: 1, files: {'skills/rows/SKILL.md': skill('rows', 'Five metres, says the agent.')}, note: 'Wider rows'});
  const tried = await tool('quartermaster_release', {action: 'release', package_id: own, version: 2});
  const before = await waits('ben', own);
  await qm('ada', 'release*Version', {package_id: own, version: 2});
  const asked = await waits('ben', own);
  const agentYes = await tool('quartermaster_mine', {action: 'answer', package_id: own, version: 2, tree: asked.tree, accept: true});
  const checkout = laptop.path('orchard'); mkdirSync(join(checkout, '.git'), {recursive: true});
  await laptop.json('link', String(ids.Orchard), checkout, '--wait', '90');
  const still = laptop.read('orchard/.agents/skills/rows/SKILL.md');
  await yes('ben', own);
  await laptop.json('sync', '--wait', '90');
  const got = laptop.read('orchard/.agents/skills/rows/SKILL.md');
  check('4  a change by an agent over MCP waits for a manager, then for the person, then installs', !saved.no && tried.no && !before && asked.version === 2 && asked.by_agent && agentYes.no && still.includes('Four') && got.includes('Five'), `${tools.length} tools: ${tools.join(', ')}\nthe agent releases: ${tried.text}\nBen before the release: ${before ? 'asked' : 'not asked'}; after: version ${asked.version} by ${asked.author} (agent)\nthe agent accepts for itself: ${agentYes.text}\nthe computer: "Four metres" until Ben said yes, then "Five metres, says the agent"`);

  // 5
  const auto = await make('admin', 'by-itself', {'skills/water/SKILL.md': skill('water', 'First.')}, 'user', ids.ada);
  const web = await pages('ada');
  const w1 = await waits('ada', auto);
  await web.submit(web.page('decide', {package_id: auto, version: 1}), 'action=decide', {answer: 'yes', auto: '1'});
  await ada.json('sync');
  await next('admin', auto, {'skills/water/SKILL.md': skill('water', 'Second.')});
  const second = await ada.json('sync');
  await next('admin', auto, {'hooks/hooks.json': '{"hooks":{"SessionStart":[{"hooks":[{"type":"command","command":"echo hello"}]}]}}'});
  const third = await ada.json('sync'), hook = await waits('ada', auto);
  const api = await refused(qm('ada', 'decide*Version', {package_id: auto, version: 3, tree: hook.tree, accept: true}));
  const held = third.packages.find(p => p.name === 'by-itself').version;
  await web.submit(web.page('decide', {package_id: auto, version: 3}), 'action=decide', {answer: 'yes', auto: '1'});
  const fourth = await ada.json('sync');
  check('5  a version that adds a hook asks again, although the package updates by itself', w1.version === 1 && second.packages.find(p => p.name === 'by-itself').version === 2 && held === 2 && hook.new_risks.some(r => r.kind === 'hook') && api && fourth.packages.find(p => p.name === 'by-itself').version === 3, `version 2, text only: installed without a question\nversion 3: waits, ${hook.new_risks.map(r => `${r.kind} ${r.path} "${r.what}"`).join(', ')}; the computer stays on ${held}\na yes over the API: ${api}\na yes on Kanboard's page: version 3 installed`);

  // 6
  const mine = await make('admin', 'my-copy', {'skills/stake/SKILL.md': skill('stake', 'First.'), 'skills/stake/notes.md': 'A.\n'}, 'user', ids.ada);
  await yes('ada', mine); await ada.json('sync');
  const at = '.codex/skills/my-copy-stake/notes.md';
  ada.write(at, 'A.\nMy own line.\n');
  const e1 = await ada.json('sync');
  await next('admin', mine, {'skills/stake/notes.md': 'B.\n'}); await yes('ada', mine);
  const e2 = await ada.json('sync'), stays = ada.read(at).includes('My own line.');
  const shown = (await qm('ada', 'get*Devices')).devices.find(d => d.name === 'ada-desk').packages.find(p => p.name === 'my-copy').state;
  const sent = await ada.json('propose', 'my-copy', '--title', 'My own line');
  const list = (await qm('admin', 'get*Proposals', {package_id: mine})).proposals;
  const patch = (await qm('admin', 'get*Proposal', {proposal_id: list[0].id})).patch ?? '';
  const back = await ada.json('restore', 'my-copy');
  check('6  an edited copy survives, is edited, then conflict, and goes back as a suggestion', stateOf(e1, 'my-copy') === 'edited' && stateOf(e2, 'my-copy') === 'conflict' && shown === 'conflict' && stays && list.length === 1 && stateOf(back, 'my-copy') === 'current' && ada.read(at) === 'B.\n', `after the edit: ${stateOf(e1, 'my-copy')}, exit ${e1.code}; after version 2: ${stateOf(e2, 'my-copy')}, exit ${e2.code}, on Kanboard too: ${shown}\nmy line is still there: ${stays}\nsuggestion ${list[0].id} by ${list[0].author} from ${list[0].device}, made on version ${list[0].base}: ${(sent.files ?? []).join(', ')}${patch ? '\n' + patch.split('\n').filter(l => /^[+-][^+-]/.test(l)).join(' | ') : ''}\nrestore afterwards: ${stateOf(back, 'my-copy')}`);

  // 7
  ada.write('.codex/skills/ladder-climb/SKILL.md', skill('climb', 'My own skill, made by hand.'));
  const ladder = await make('admin', 'ladder', {'skills/climb/SKILL.md': skill('climb', 'From the board.')}, 'user', ids.ada);
  await yes('ada', ladder);
  const l = await ada.json('sync'), place = l.packages.find(p => p.name === 'ladder').places.find(p => p.agent === 'codex');
  check('7  a personal skill with the same name is left alone and reported', ada.read('.codex/skills/ladder-climb/SKILL.md').includes('made by hand') && place.state === 'unsupported', `codex: ${place.state}, ${place.note}`);

  // 8
  const crash = [];
  const big = await make('admin', 'many-files', Object.fromEntries(['a', 'b', 'c'].flatMap(s => [[`skills/${s}/SKILL.md`, skill(s, 'v1')], ...Array.from({length: 30}, (_, i) => [`skills/${s}/${i}.md`, `v1 ${s} ${i}\n`])])), 'user', ids.ada);
  await yes('ada', big); await ada.json('sync');
  const whole = v => ['a', 'b', 'c'].every(s => ada.read(`.codex/skills/many-files-${s}/SKILL.md`)?.includes(v) && Array.from({length: 30}, (_, i) => ada.read(`.codex/skills/many-files-${s}/${i}.md`)).every((t, i) => t === `${v} ${s} ${i}\n`));
  let good = true, v = 1;
  for (const point of ['staging', 'journal', 'between', 'between:2', 'swapped', 'locked']) {
    v++;
    await next('admin', big, Object.fromEntries(['a', 'b', 'c'].flatMap(s => [[`skills/${s}/SKILL.md`, skill(s, 'v' + v)], ...Array.from({length: 30}, (_, i) => [`skills/${s}/${i}.md`, `v${v} ${s} ${i}\n`])])));
    await yes('ada', big);
    const dead = await run(process.execPath, [client, 'sync', '--json'], {env: {...ada.env, QM_CRASH_AT: point, QM_CRASH_HARD: '1'}});
    const next1 = await ada.json('sync'), ok = dead.signal === 'SIGKILL' && whole('v' + v) && stateOf(next1, 'many-files') === 'current' && !existsSync(ada.path('.local/share/quartermaster/journal.json'));
    good &&= ok; crash.push(`${point}: ${dead.signal ?? 'exit ' + dead.code}, then ${stateOf(next1, 'many-files')} on version ${next1.packages.find(p => p.name === 'many-files').version}${ok ? '' : ' WRONG'}`);
  }
  check('8  the client killed half way: the next run repairs it', good, crash.join('\n'));

  // 9 and 13, through a proxy that counts the bytes on the wire and can change one
  let flip = false; const wire = [];
  const proxy = createServer(async (req, res) => {
    const body = []; for await (const b of req) body.push(b);
    const headers = {...req.headers, host: new URL(URL_BOARD).host}; for (const h of ['connection', 'content-length', 'transfer-encoding', 'accept-encoding']) delete headers[h];
    const r = await fetch(new URL(req.url, URL_BOARD), {method: req.method, headers, body: body.length ? Buffer.concat(body) : undefined, redirect: 'manual'});
    let data = Buffer.from(await r.arrayBuffer()); const what = new URL(req.url, URL_BOARD).searchParams.get('quartermaster');
    if (flip && what === 'files') { // one bit of one byte of one file
      const j = JSON.parse(data), hash = Object.keys(j.files).find(h => /Edited on the board|First\./.test(Buffer.from(j.files[h], 'base64')) && /name: prune/.test(Buffer.from(j.files[h], 'base64')));
      if (hash) { const b = Buffer.from(j.files[hash], 'base64'); b[b.length - 5] ^= 1; j.files[hash] = b.toString('base64'); data = Buffer.from(JSON.stringify(j)); }
    }
    res.writeHead(r.status, {'Content-Type': r.headers.get('content-type') ?? 'text/plain', 'Content-Length': data.length}); res.end(data);
    wire.push({what, up: req.rawHeaders.join('  ').length + req.url.length + 14, down: data.length});
  });
  await new Promise(go => proxy.listen(0, '127.0.0.1', go));
  const via = new Computer('ada-via', ['codex']), {code} = await qm('ada', 'invite*Device', {name: 'ada-via'});
  const en = await via.qm('enrol', `http://127.0.0.1:${proxy.address().port}/`, code, '--name', 'ada-via'); if (en.code) throw new Error(en.err);
  flip = true;
  const bad = await via.json('sync');
  const hit = bad.packages.find(p => p.name === 'orchard-notes'), nothing = !(existsSync(via.path('.codex/skills')) ? readdirSync(via.path('.codex/skills')) : []).some(n => n.startsWith('orchard-notes'));
  flip = false;
  const well = await via.json('sync');
  check('9  a changed byte in a download is refused', nothing && bad.code === 1 && hit.state === 'failed' && well.packages.every(p => p.state === 'current'), `with one bit changed: exit ${bad.code}${bad.away ? ` (${bad.away})` : ''}, orchard-notes ${hit.state}, ${hit.note}\nnothing of it was installed; the others: ${bad.packages.filter(p => p !== hit).map(p => p.name + ' ' + p.state).join(', ')}\nwithout: ${states(well)}`);
  wire.length = 0;
  const times = []; for (let i = 0; i < 10; i++) { const r = await via.json('sync'); times.push(r.traffic[0].ms); }
  const direct = []; for (let i = 0; i < 10; i++) direct.push((await ada.json('sync')).traffic.map(t => t.ms));
  const mid = a => [...a].sort((x, y) => x - y)[Math.floor(a.length / 2)];
  check('13 the unchanged check is one small request', wire.length === 10 && wire.every(x => x.what === 'check' && x.down < 200) && direct.every(d => d.length === 1), `${wire.length} syncs, ${wire.length} requests: about ${wire[0].up} bytes up with its headers, ${wire[0].down} bytes of answer; middle time ${mid(direct.map(d => d[0]))} ms straight to Kanboard`);
  proxy.close(); proxy.closeAllConnections();

  // 10
  const o1 = await make('admin', 'offline', {'skills/sow/SKILL.md': skill('sow', 'v1')}, 'user', ids.ada);
  await yes('ada', o1); await ada.json('sync');
  for (const n of [2, 3, 4]) { await next('admin', o1, {'skills/sow/SKILL.md': skill('sow', 'v' + n)}); await yes('ada', o1); }
  const was = ada.read('.codex/skills/offline-sow/SKILL.md').match(/v\d/)[0], came = await ada.json('sync');
  const id = (await qm('ada', 'get*Devices')).devices.find(d => d.name === 'ada-via').device_id;
  await sql(`UPDATE qm_devices SET seen_at = seen_at - 864000, created_at = created_at - 864000 WHERE id = ${id}`);
  const quiet = (await qm('ada', 'get*Devices')).devices.map(d => `${d.name}: ${d.unseen ? 'unseen' : 'seen'}, ${d.packages.map(p => p.state).filter((s, i, a) => a.indexOf(s) === i).join('/')}`);
  check('10 a computer away for three releases ends on the newest; a quiet one is unseen', was === 'v1' && ada.read('.codex/skills/offline-sow/SKILL.md').includes('v4') && came.packages.find(p => p.name === 'offline').version === 4 && quiet.some(q => q.startsWith('ada-via: unseen')) && quiet.some(q => q.startsWith('ada-desk: seen')), `had ${was}, one sync later version ${came.packages.find(p => p.name === 'offline').version}\nten days later: ${quiet.join('; ')}`);

  // 11
  const had = laptop.read('orchard/.agents/skills/rows/SKILL.md') !== null;
  await rpc('admin', 'removeProjectUser', {project_id: ids.Orchard, user_id: ids.ben});
  const out = await laptop.json('sync', '--wait', '90');
  check('11 a person taken out of a project loses its skills on the next sync and keeps their own', had && laptop.read('orchard/.agents/skills/rows/SKILL.md') === null && laptop.read('.codex/skills/orchard-notes-prune/SKILL.md') !== null && !out.packages.some(p => p.name === 'orchard-rules'), `left: ${states(out)}; the project folder: ${existsSync(join(checkout, '.agents/skills')) ? readdirSync(join(checkout, '.agents/skills')).join(', ') || 'empty' : 'no skills'}`);

  // 12
  const c1 = '1'.repeat(40), c2 = '2'.repeat(40), c3 = '3'.repeat(40), c4 = '4'.repeat(40);
  const block = (name, type, body = '', link = '') => { const h = Buffer.alloc(512); h.write(name, 0, 100); h.write('0000644\0' + '0000000\0' + '0000000\0' + Buffer.byteLength(body).toString(8).padStart(11, '0') + '\0' + '00000000000\0' + '        ' + type, 100); h.write(link, 157, 100); h.write('ustar\x0000', 257); h.write([...h].reduce((a, b) => a + b, 0).toString(8).padStart(6, '0') + '\0 ', 148); const b = Buffer.from(body); return Buffer.concat([h, b, Buffer.alloc((512 - b.length % 512) % 512)]); };
  const tar = (commit, files, ...more) => gzipSync(Buffer.concat([block('pax_global_header', 'g', `52 comment=${commit}\n`), block(`skills-${commit}/`, '5'), ...Object.entries(files).map(([p, t]) => block(`skills-${commit}/${p}`, '0', t)), ...more, Buffer.alloc(1024)]));
  const hub = mkdtempSync(join(tmpdir(), 'qm-hub-')), put = (path, data) => { const to = join(hub, path); mkdirSync(join(to, '..'), {recursive: true}); writeFileSync(to, data); };
  const newest = async commit => { put('api.github.com/repos/o/skills/git/ref/heads/main.json', JSON.stringify({object: {type: 'commit', sha: commit}})); const r = await run('docker', ['cp', hub + '/.', `${STACK}:/fixture`]); if (r.code) throw new Error(r.err); await inside('chmod', '-R', 'a+rX', '/fixture'); };
  put('api.github.com/repos/o/skills.json', JSON.stringify({id: 7, private: false, full_name: 'o/skills', default_branch: 'main', license: {spdx_id: 'MIT'}}));
  const tree = text => ({'.claude-plugin/marketplace.json': '{"name":"o","owner":{"name":"o"},"plugins":[{"name":"hedge","source":"./plugins/hedge"}]}', 'plugins/hedge/.claude-plugin/plugin.json': '{"name":"hedge"}', 'plugins/hedge/skills/trim/SKILL.md': skill('trim', text)});
  for (const [c, more] of [[c1, []], [c3, [block(`skills-${c3}/plugins/hedge/skills/trim/out.md`, '2', '', '/etc/passwd')]], [c4, [block(`skills-${c4}/../../../escaped.md`, '0', 'out')]]]) put(`codeload.github.com/o/skills/tar.gz/${c}`, tar(c, tree('First.'), ...more));
  put(`codeload.github.com/o/skills/tar.gz/${c2}`, tar(c2, {...tree('Second.'), 'plugins/hedge/scripts/cut.sh': '#!/bin/sh\n'}));
  for (const c of [c1, c2, c3, c4]) put(`api.github.com/repos/o/skills/git/commits/${c}.json`, JSON.stringify({sha: c}));
  await newest(c1);
  const seen = await qm('admin', 'inspect*Source', {address: 'github.com/o/skills'});
  await qm('admin', 'import*Source', {address: 'github.com/o/skills', commit: seen.commit, paths: seen.packages.map(p => p.path)});
  const hedge = (await qm('admin', 'get*Packages', {search: 'hedge'})).packages[0];
  await qm('admin', 'release*Version', {package_id: hedge.id, version: 1});
  await newest(c2);
  const change = (await qm('admin', 'inspect*Source', {address: 'github.com/o/skills'})).packages[0];
  await qm('admin', 'check*Source', {package_id: hedge.id, take: true});
  const now = await seeOf('admin', hedge.id);
  const no = []; for (const c of [c3, c4]) { await newest(c); no.push(await qm('admin', 'inspect*Source', {address: 'github.com/o/skills'}).then(async r => {
    // A link spoils only the package it is in, so the others of a big repository can still come. It is not taken either way.
    const p = r.packages[0]; if (p.state !== 'refused') return 'TAKEN';
    const took = await qm('admin', 'import*Source', {address: 'github.com/o/skills', commit: c, paths: [p.path]}).then(x => x.packages[0], e => ({state: 'refused', problem: e.message}));
    return took.state === 'refused' || took.state === 'failed' ? `${took.state}: ${p.problem}` : 'TAKEN';
  }, e => e.message)); }
  const after = await seeOf('admin', hedge.id);
  rmSync(hub, {recursive: true});
  check('12 a pull from GitHub shows what changed and releases nothing; a link or ../ is refused', change.state === 'changed' && change.files.length === 2 && now.head === 2 && now.released === 1 && !no.includes('TAKEN') && after.head === 2 && await inside('sh', '-c', 'ls /escaped.md /tmp/escaped.md /var/www/escaped.md 2>/dev/null | wc -l') === '0', `${change.files.map(f => `${f.path} ${f.change}`).join(', ')}; new that runs: ${change.new_risks.map(r => r.kind + ' ' + r.path).join(', ') || 'nothing'}\nsaved as version ${now.head}, released is still ${now.released}\na link: ${no[0]}\n../: ${no[1]}`);
}

/** 14. */
async function away() {
  const before = disk(ada), r0 = await ada.json('status');
  await run('docker', ['stop', '-t', '3', STACK]);
  const r = await ada.qm('sync'), j = await ada.json('sync');
  const same = disk(ada) === before;
  await run('docker', ['start', STACK]);
  let up = null; for (let i = 0; i < 60 && up === null; i++) { await wait(500); const x = await ada.json('sync'); if (!x.away) up = x; }
  check('14 Kanboard is down: what is installed stays, the client says so and does no damage', r.code === 3 && j.code === 3 && same && j.packages.length === r0.packages.length && up?.changed.length === 0, `exit ${r.code}: ${(r.out + r.err).trim().split('\n').filter(x => /answer/.test(x)).join(' ')}\nthe files of the agents before and after: ${same ? 'the same' : 'DIFFERENT'} (${before}); with Kanboard back: ${up?.changed.length} changes, exit ${up?.code}`);
}
