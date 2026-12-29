// Every plain page in a real browser: looks for mistakes at four sizes, takes pictures, and walks through the forms with
// and without JavaScript. Run it against the throwaway stack:  PLAYWRIGHT=<folder of playwright> node Test/e2e/pages.mjs
import {createRequire} from 'node:module';
import {mkdirSync, mkdtempSync, writeFileSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {dirname, join} from 'node:path';
import {STACK, Computer, URL_BOARD, check, finish, out, people, qm, run} from './kit.mjs';
const {chromium} = createRequire(import.meta.url)(process.env.PLAYWRIGHT || 'playwright');

const shots = join(out, process.env.SHOTS ?? 'pages');
mkdirSync(shots, {recursive: true});
const views = {desk: {width: 1280, height: 900}, desk_dark: {width: 1280, height: 900, dark: true}, phone: {width: 390, height: 844}, phone_dark: {width: 390, height: 844, dark: true}};
const ids = await people();
const skill = (name, text, about = `Use this to ${name} fruit trees in late winter, before the buds open.`) => `---\nname: ${name}\ndescription: ${about}\n---\n\n# ${name}\n\n${text}\n`;

// Something to look at: words only, something with a hook and a program, a draft by the agent, a suggestion, a package from Git, computers.
const have = new Map((await qm('admin', 'get*Packages')).packages.map(p => [p.name, p]));
const make = async (user, name, files, project = 0) => have.get(name) ?? (await qm(user, 'create*Package', {name, files, project_id: project})).package;
const words = await make('admin', 'orchard-notes', {'skills/prune/SKILL.md': skill('prune', 'Cut the dead wood first. Then step back and look at the whole tree.'), 'skills/prune/notes.md': 'Sharpen the saw.\n', 'skills/graft/SKILL.md': skill('graft', 'Match the bark on one side at least.')});
const tools = await make('admin', 'harvest-tools', [{path: 'skills/weigh/SKILL.md', content: skill('weigh', 'Run `python3 tools/weigh.py` and read https://scales.example.org/setup first.')}, {path: 'skills/weigh/tools/weigh.py', content: '#!/usr/bin/env python3\nprint("12 kg")\n', executable: true}, {path: 'hooks/hooks.json', content: '{"hooks":{"SessionStart":[{"hooks":[{"type":"command","command":"${CLAUDE_PLUGIN_ROOT}/skills/weigh/tools/weigh.py"}]}]}}'}]);
const local = await make('ada', 'orchard-rules', {'skills/rows/SKILL.md': skill('rows', 'Plant four metres apart.')}, ids.Orchard);
if (!have.size) {
  for (const p of [words, tools]) { await qm('admin', 'release*Version', {package_id: p.id, version: 1}); await qm('admin', 'assign*Package', {package_id: p.id, scope: 'all'}); }
  await qm('ada', 'assign*Package', {package_id: local.id, scope: 'project', target: ids.Orchard});
}

// Follow the browser's light or dark, which Kanboard does only for people who chose it.
await run('docker', ['exec', STACK, 'php', '-r', '(new PDO("sqlite:/var/www/app/data/db.sqlite"))->exec("UPDATE users SET theme = \\"auto\\"");']);

const problems = [];
const browser = await chromium.launch();
async function login(user, view = views.desk, options = {}) {
  const context = await browser.newContext({viewport: {width: view.width, height: view.height}, colorScheme: view.dark ? 'dark' : 'light', isMobile: view.width < 500, hasTouch: view.width < 500, ...options});
  const page = await context.newPage();
  page.on('console', m => ['error', 'warning'].includes(m.type()) && problems.push(`${page.url()} ${m.text()}`));
  page.on('pageerror', e => problems.push(`${page.url()} ${e.message}`));
  await page.goto(URL_BOARD + 'login');
  await page.fill('input[name=username]', user);
  await page.fill('input[name=password]', user === 'admin' ? 'admin' : `${user}-password`);
  await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
  return page;
}
const url = (action, more = {}) => URL_BOARD + '?' + new URLSearchParams({controller: 'QuartermasterController', action, plugin: 'Quartermaster', ...more});
const said = page => page.locator('.alert, .toast, [role=status].alert').allInnerTexts().then(t => t.join(' '));

/** Looks for what is wrong with a page: sideways scrolling, things cut off, fields without a name, small buttons, weak contrast, headings. */
async function look(page, name) {
  const found = await page.evaluate(() => {
    const root = document.querySelector('.qm[data-qm-page]'), bad = [];
    if (!root) return ['no page: ' + document.body.innerText.slice(0, 200)];
    if (document.documentElement.scrollWidth > innerWidth + 1) bad.push('wider than the screen: ' + document.documentElement.scrollWidth);
    for (const el of root.querySelectorAll('*')) { const box = el.getBoundingClientRect(); if (box.width && box.right > innerWidth + 1 && !el.closest('.qm-tabs, pre, svg, .qm-vh')) { bad.push(`cut off: ${el.tagName}.${el.className} ${Math.round(box.right)}`); break; } }
    const seen = new Set();
    for (const el of root.querySelectorAll('[id]')) { if (seen.has(el.id)) bad.push('two of #' + el.id); seen.add(el.id); }
    for (const el of root.querySelectorAll('input:not([type=hidden]), select, textarea')) if (!el.labels?.length && !el.getAttribute('aria-label')) bad.push('no label: ' + el.name);
    for (const el of root.querySelectorAll('button, a')) if (!el.textContent.trim() && !el.getAttribute('aria-label')) bad.push('no words: ' + el.outerHTML.slice(0, 80));
    if (innerWidth < 500) for (const el of root.querySelectorAll('.btn')) { const box = el.getBoundingClientRect(); if (box.height && box.height < 32) { bad.push(`small button: ${el.textContent.trim().slice(0, 30)} ${Math.round(box.height)}`); break; } }
    const lum = c => { const [r, g, b] = c.map(v => (v /= 255) <= .04045 ? v / 12.92 : ((v + .055) / 1.055) ** 2.4); return .2126 * r + .7152 * g + .0722 * b; };
    const c = document.createElement('canvas').getContext('2d', {willReadFrequently: true});
    c.canvas.width = c.canvas.height = 1;
    const mix = list => { c.clearRect(0, 0, 1, 1); for (const v of list) { c.fillStyle = v; c.fillRect(0, 0, 1, 1); } return Array.from(c.getImageData(0, 0, 1, 1).data).slice(0, 3); };
    const harbor = Boolean(document.querySelector('link[href*="plugins/Harbor"]')), weak = new Set();
    for (const el of root.querySelectorAll('*')) {
      if (!Array.from(el.childNodes).some(n => n.nodeType === 3 && n.data.trim()) || !el.getBoundingClientRect().height || el.closest('.qm-vh, :disabled') || (el.matches('.btn') && !harbor)) continue; // Kanboard's own coloured buttons are what they are
      const back = [], style = getComputedStyle(el);
      for (let e = el; e; e = e.parentElement) back.unshift(getComputedStyle(e).backgroundColor);
      const b = mix(['#fff', ...back]), f = mix(['#fff', ...back, style.color]), [hi, lo] = [lum(b), lum(f)].sort((x, y) => y - x), ratio = (hi + .05) / (lo + .05), size = parseFloat(style.fontSize), big = size >= 24 || (size >= 18.6 && style.fontWeight >= 700);
      const key = el.tagName + el.className + style.color;
      if (ratio < (big ? 3 : 4.5) && !weak.has(key)) { weak.add(key); bad.push(`contrast ${ratio.toFixed(2)}: ${el.tagName}.${el.className} "${el.textContent.trim().slice(0, 30)}"`); }
    }
    return bad;
  });
  problems.push(...found.map(f => `${name}: ${f}`));
  await page.screenshot({path: join(shots, name + '.png'), fullPage: true});
}

// 1. With JavaScript switched off, everything still works.
if (!have.size) {
  const page = await login('ben', views.desk, {javaScriptEnabled: false});
  await page.goto(url('waiting'));
  await page.check(`input[name="yes[${words.id}-1]"]`);
  await page.click('text=Say yes to the chosen ones');
  check('without JavaScript: a yes on the page', !(await page.content()).includes(`yes[${words.id}-1]`) && (await page.content()).includes(`yes[${tools.id}-1]`), await said(page));
  const desk = new Computer('desk', ['cursor', 'opencode']);
  await desk.enrol('ben');
  await desk.qm('sync');
  const rows = {package_id: local.id, path: 'skills/rows/SKILL.md'}, now = async () => { const p = await qm('ada', 'get*Package', {package_id: local.id}); return `${p.head} ${p.released}`; };
  const other = await login('ada', views.desk, {javaScriptEnabled: false});
  await other.goto(url('file', rows));
  await other.fill('textarea[name=text]', skill('rows', 'Plant five metres apart.'));
  await other.fill('input[name=note]', 'More room');
  await other.click('text=Save as version 2');
  check('without JavaScript: a save makes a version that is not released', await now() === '2 0', await said(other));
  await page.goto(url('file', rows));
  check('a member is not offered to save', await page.locator('text=Save as version').count() === 0);
  await page.fill('textarea[name=text]', skill('rows', 'Plant six metres apart.'));
  await page.fill('input[name=note]', 'Room for the cart');
  await page.click('text=Suggest this change');
  const [asked] = (await qm('ada', 'get*Proposals', {package_id: local.id})).proposals;
  check('without JavaScript: a member suggests, and nothing is saved yet', asked?.author === 'ben' && await now() === '2 0', await said(page));
  await other.goto(url('proposal', {proposal_id: asked.id}));
  await other.click('text=Take it over as a new version');
  check('without JavaScript: a manager takes the suggestion over', await now() === '3 0', await said(other));
  await other.goto(url('package', {package_id: local.id}));
  await other.click('text=Release version 3');
  check('without JavaScript: a release', await now() === '3 3', await said(other));
  await page.goto(url('computers'));
  await page.fill('input[name=name]:not([value])', 'Attic');
  await page.click('text=Make a code');
  check('without JavaScript: a code for a computer', new RegExp(`node quartermaster\\.mjs enrol ${URL_BOARD.replaceAll('.', '\\.')} [A-Z2-9]{4}-`).test(await page.content()));
  // For the pictures: an edited copy, a newer version, an agent's draft, a suggestion, and a package that Git owns.
  desk.write('.cursor/skills/orchard-notes-prune/notes.md', 'Sharpen the saw twice.\n');
  await qm('admin', 'save*Version', {package_id: words.id, base: 1, files: {'skills/prune/notes.md': 'Sharpen the saw.\nOil it.\n'}, note: 'Oil'});
  await qm('admin', 'release*Version', {package_id: words.id, version: 2});
  await desk.qm('sync');
  await qm('robo', 'save*Version', {package_id: local.id, base: 3, files: {'skills/rows/SKILL.md': skill('rows', 'Plant six metres apart.\nLeave a path every ten trees.')}, note: 'A path'});
  await qm('ben', 'propose*Change', {package_id: tools.id, base: 1, title: 'Weigh in grams', files: {'skills/weigh/tools/weigh.py': '#!/usr/bin/env python3\nprint("12000 g")\n'}});
  await page.context().close(); await other.context().close();
}

// 2. Every page, four times.
const suggestion = (await qm('admin', 'get*Proposals')).proposals[0].id;
const pages = [['admin', 'index'], ['admin', 'add'], ['admin', 'package', {package_id: tools.id}], ['admin', 'file', {package_id: words.id, path: 'skills/prune/SKILL.md'}], ['admin', 'compare', {package_id: words.id, from: 1, to: 2}], ['admin', 'history', {package_id: words.id}], ['ben', 'waiting'], ['ben', 'decide', {package_id: tools.id, version: 1}], ['admin', 'proposal', {proposal_id: suggestion}], ['ben', 'computers'], ['ada', 'project', {project_id: ids.Orchard}]];
await Promise.all(Object.entries(views).map(async ([size, view]) => {
  for (const user of ['admin', 'ben', 'ada']) {
    const page = await login(user, view);
    for (const [who, action, query] of pages) if (who === user) { await page.goto(url(action, query)); await look(page, `${action}-${size}`); }
    if (user === 'ben') { await page.goto(URL_BOARD); check(`the dashboard says that something waits (${size})`, (await page.locator('.qm-line').innerText()).includes('waits for your yes') || (await page.locator('.qm-line').innerText()).includes('wait for your yes')); await page.screenshot({path: join(shots, `dashboard-${size}.png`)}); }
    await page.context().close();
  }
}));

// 3. What the script adds.
{
  const page = await login('admin');
  const target = url('file', {package_id: words.id, path: 'skills/graft/SKILL.md'});
  await page.goto(target);
  const asked = [];
  page.on('dialog', d => { asked.push(d.type()); d.dismiss(); });
  await page.locator('#qm-text').press('End');
  await page.locator('#qm-text').pressSequentially(' More words.');
  await page.click('.qm-tabs a >> nth=0').catch(() => {});
  await page.waitForTimeout(400);
  check('leaving with typed text asks first, and staying keeps it', asked[0] === 'beforeunload' && page.url() === target && (await page.inputValue('#qm-text')).includes('More words.'), asked.join());
  const before = (await qm('admin', 'get*Package', {package_id: words.id})).head;
  await page.click('text=Save as version');
  await page.waitForLoadState();
  check('saving does not ask', asked.length === 1 && (await qm('admin', 'get*Package', {package_id: words.id})).head === before + 1, await said(page));
  await page.goto(url('package', {package_id: words.id}));
  await page.click(`button[aria-label^="Bring back version 1 "]`);
  await page.waitForLoadState();
  check('bringing an old version back makes a new one', (await qm('admin', 'get*Package', {package_id: words.id})).head === before + 2, await said(page));

  // Two people at once: the second gets the text back and sees what the first did.
  const one = await login('admin'), two = await login('admin');
  const at = url('file', {package_id: words.id, path: 'skills/prune/notes.md'});
  await one.goto(at); await two.goto(at);
  await one.fill('#qm-text', 'First.\n'); await one.click('text=Save as version'); await one.waitForLoadState();
  await two.fill('#qm-text', 'Second.\n'); await two.click('text=Save as version'); await two.waitForLoadState();
  const page2 = await two.content();
  check('a save on an old version gives the text back beside what changed', (await two.inputValue('#qm-text')) === 'Second.\n' && page2.includes('Nothing was saved. Your text is below.') && page2.includes('<ins>+First.</ins>'));
  await two.screenshot({path: join(shots, 'conflict-desk.png'), fullPage: true});
  await look(two, 'conflict-desk');

  // A folder of 40 files, dropped: more than PHP takes in one go.
  const name = 'dropped-' + Date.now().toString(36);
  await page.goto(url('add'));
  await page.fill('#up-name', name);
  await page.evaluate(() => {
    const entry = (name, text) => ({isFile: true, isDirectory: false, name, file: yes => yes(new File([text], name))});
    const folder = (name, list) => ({isFile: false, isDirectory: true, name, createReader: () => { let parts = [list.slice(0, 25), list.slice(25), []]; return {readEntries: yes => yes(parts.shift())}; }});
    const files = Array.from({length: 40}, (_, i) => entry(`page-${i}.md`, `Page ${i} äöü\n`));
    const top = folder('press', [entry('SKILL.md', '---\nname: press\ndescription: Press apples.\n---\nPress.\n'), folder('tools', [entry('press.sh', '#!/bin/sh\necho press\n')]), folder('pages', files), folder('.git', [entry('config', 'secret')])]);
    const event = new Event('drop', {bubbles: true, cancelable: true});
    event.dataTransfer = {items: [{webkitGetAsEntry: () => top}], files: []};
    document.querySelector('[data-qm-drop]').dispatchEvent(event);
  });
  await page.waitForFunction(() => document.querySelector('[data-qm-chosen]').textContent.startsWith('42'));
  await page.screenshot({path: join(shots, 'drop-desk.png')});
  await page.click('section:has(#up-name) button[type=submit]');
  await page.waitForLoadState();
  const made = (await qm('admin', 'get*Packages', {search: name})).packages[0];
  const version = made && await qm('admin', 'get*Version', {package_id: made.id});
  check('a dropped folder of 42 files arrives whole, without its .git', version?.files.length === 42 && version.files.some(f => f.path === 'skills/press/tools/press.sh' && f.executable) && !version.files.some(f => f.path.includes('.git')), `${version?.files.length} files; ${await said(page)}`);
  // The same by choosing a folder.
  const folder = join(mkdtempSync(join(process.env.QM_HOMES ?? tmpdir(), 'qm-up-')), 'juice');
  for (let i = 0; i < 25; i++) { mkdirSync(join(folder, 'refs'), {recursive: true}); writeFileSync(join(folder, 'refs', `${i}.md`), `${i}\n`); }
  writeFileSync(join(folder, 'SKILL.md'), skill('juice', 'Chill it.'));
  await page.goto(url('package', {package_id: made.id}));
  await page.click('text=Add or replace files');
  await page.setInputFiles('input[webkitdirectory]', folder);
  await page.waitForFunction(() => document.querySelector('[data-qm-chosen]').textContent.startsWith('26'));
  await page.click('text=Save as a new version');
  await page.waitForLoadState();
  const next = await qm('admin', 'get*Version', {package_id: made.id});
  check('a chosen folder goes beside the other skill', next.number === 2 && next.skills.map(s => s.name).join() === 'juice,press' && next.files.length === 68, `${next.files.length} files`);
  await qm('admin', 'delete*Package', {package_id: made.id, name});
}
await browser.close();
check('no page has a mistake at 1280 and 390 wide, light and dark', problems.length === 0, problems.slice(0, 40).join('\n'));
finish();
