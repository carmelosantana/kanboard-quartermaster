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
const HARBOR = !process.env.NO_HARBOR; // Harbor moves the link from the dashboard's side menu to its launcher
async function login(user, view = views.desk, options = {}) {
  const context = await browser.newContext({viewport: {width: view.width, height: view.height}, colorScheme: view.dark ? 'dark' : 'light', isMobile: view.width < 500, hasTouch: view.width < 500, ...options});
  const page = await context.newPage();
  page.on('console', m => ['error', 'warning'].includes(m.type()) && !/409 \(Conflict\)/.test(m.text()) && problems.push(`${page.url()} ${m.text()}`));
  page.on('pageerror', e => problems.push(`${page.url()} ${e.message}`));
  await page.goto(URL_BOARD + 'login');
  await page.fill('input[name=username]', user);
  await page.fill('input[name=password]', user === 'admin' ? 'admin' : `${user}-password`);
  await Promise.all([page.waitForNavigation(), page.click('button[type=submit]')]);
  page.setDefaultTimeout(15000);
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
    for (const el of root.querySelectorAll('*')) { const box = el.getBoundingClientRect(); if (box.width && box.right > innerWidth + 1 && !el.closest('pre, svg, .qm-vh')) { bad.push(`cut off: ${el.tagName}.${el.className} ${Math.round(box.right)}`); break; } }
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
      if (!Array.from(el.childNodes).some(n => n.nodeType === 3 && n.data.trim()) || !el.getBoundingClientRect().height || el.closest('.qm-vh, :disabled') || (el.matches('.btn-red') && !harbor)) continue; // Kanboard's own red button is what it is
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

const version = async (id, n) => qm('admin', 'get*Version', {package_id: id, ...(n ? {version: n} : {})});
const head = async id => (await qm('admin', 'get*Package', {package_id: id})).head;
const text = async (id, path) => (await qm('admin', 'get*File', {package_id: id, path})).text;
/** Clicks something that loads another page, and waits for that page. */
const go = async (page, target) => { await Promise.all([page.waitForNavigation(), typeof target === 'string' ? page.click(target) : target()]); await page.waitForLoadState(); };
const open = page => page.locator('dialog[open]');

// 1. With JavaScript switched off, everything still works.
if (!have.size) {
  const page = await login('ben', views.desk, {javaScriptEnabled: false}), other = await login('ada', views.desk, {javaScriptEnabled: false});
  await page.goto(url('waiting'));
  await go(page, 'text=Accept 1 text update');
  check('without JavaScript: one button takes what is only text', await page.locator(`[data-qm=waiting][data-id="${words.id}"]`).count() === 0 && await page.locator(`[data-qm=waiting][data-id="${tools.id}"]`).count() === 1, await said(page));
  await other.goto(url('waiting') + `#no-${tools.id}-1`);
  await other.fill(`#no-${tools.id}-1 textarea`, 'We have no scales.');
  await go(other, `#no-${tools.id}-1 button[type=submit]`);
  await page.goto(url('package', {package_id: tools.id}));
  const manager = await login('admin', views.desk, {javaScriptEnabled: false});
  await manager.goto(url('package', {package_id: tools.id}));
  check('without JavaScript: a no with its reason, which only managers read', (await manager.content()).includes('We have no scales.') && !(await page.content()).includes('We have no scales.'), await said(other));
  await manager.context().close();
  const desk = new Computer('desk', ['cursor', 'opencode']);
  await desk.enrol('ben');
  await desk.qm('sync');
  const rows = {package_id: local.id, path: 'skills/rows/SKILL.md'}, now = async () => { const p = await qm('ada', 'get*Package', {package_id: local.id}); return `${p.head} ${p.released}`; };
  await other.goto(url('package', rows));
  await other.fill('textarea[name=text]', skill('rows', 'Plant five metres apart.'));
  await other.fill('.qm-save input[name=note]', 'More room');
  await go(other, 'text=Save draft');
  check('without JavaScript: a save makes a version that is not released', await now() === '2 0', await said(other));
  await page.goto(url('package', rows));
  check('a member is not offered to save', await page.locator('text=Save draft').count() === 0);
  await page.fill('textarea[name=text]', skill('rows', 'Plant six metres apart.'));
  await page.fill('.qm-save input[name=note]', 'Room for the cart');
  await go(page, '.qm-save >> text=Send proposal');
  const [asked] = (await qm('ada', 'get*Proposals', {package_id: local.id})).proposals;
  check('without JavaScript: a member proposes, and nothing is saved yet', asked?.author === 'ben' && await now() === '2 0', await said(page));
  await other.goto(url('proposal', {proposal_id: asked.id}));
  await go(other, 'text=Accept as a new draft');
  check('without JavaScript: a manager accepts the proposal', await now() === '3 0', await said(other));
  await other.goto(url('package', {package_id: local.id}));
  await go(other, 'text=Review & release v3');
  await go(other, 'button:has-text("Release v3")');
  check('without JavaScript: a release', await now() === '3 3', await said(other));
  await page.goto(url('waiting') + '#connect');
  await page.fill('#connect input[name=name]', 'Attic');
  await go(page, 'text=Make a code');
  check('without JavaScript: a code for a computer', new RegExp(`node quartermaster\\.mjs enrol ${URL_BOARD.replaceAll('.', '\\.')} [A-Z2-9]{4}-`).test(await page.content()));
  // For the pictures: an edited copy, a newer version, an agent's draft, a proposal, a package that Git owns, and an answer.
  desk.write('.cursor/skills/orchard-notes-prune/notes.md', 'Sharpen the saw twice.\n');
  await qm('admin', 'save*Version', {package_id: words.id, base: 1, files: {'skills/prune/notes.md': 'Sharpen the saw.\nOil it.\n'}, note: 'Oil'});
  await qm('admin', 'release*Version', {package_id: words.id, version: 2});
  await desk.qm('sync');
  await qm('robo', 'save*Version', {package_id: local.id, base: 3, files: {'skills/rows/SKILL.md': skill('rows', 'Plant six metres apart.\nLeave a path every ten trees.')}, note: 'A path'});
  await qm('ben', 'propose*Change', {package_id: tools.id, base: 1, title: 'Weigh in grams', files: {'skills/weigh/tools/weigh.py': '#!/usr/bin/env python3\nprint("12000 g")\n'}});
  const git = await make('admin', 'commit-style', {'skills/commits/SKILL.md': skill('commits', 'One change in each commit.', 'Use this before a commit.')});
  await qm('admin', 'release*Version', {package_id: git.id, version: 1});
  await qm('admin', 'set*Owner', {package_id: git.id, owner: 'git', repo: 'git.example.org/ada/skills', path: 'commit-style', ref: 'main'});
  await qm('admin', 'assign*Package', {package_id: git.id, scope: 'user', target: ids.ben});
  await page.context().close(); await other.context().close();
}

// 2. Every page, four times.
const suggestion = (await qm('admin', 'get*Proposals')).proposals[0].id;
const pages = [['admin', 'index'], ['admin', 'add'], ['admin', 'package', {package_id: words.id}], ['admin', 'file', {package_id: words.id, path: 'skills/prune/SKILL.md'}], ['admin', 'compare', {package_id: words.id, from: 1, to: 2}], ['admin', 'history', {package_id: words.id}], ['ben', 'waiting'], ['ben', 'decide', {package_id: tools.id, version: 1}], ['admin', 'proposal', {proposal_id: suggestion}], ['ada', 'waiting'], ['ada', 'package', {package_id: local.id}], ['ada', 'project', {project_id: ids.Orchard}]];
if (!process.env.PARTS) await Promise.all(Object.entries(views).map(([size, view]) => Promise.all(['admin', 'ben', 'ada'].map(async user => {
  const page = await login(user, view);
  for (const [who, action, query] of pages) if (who === user) {
    await page.goto(url(action, query));
    await page.evaluate(() => document.querySelectorAll('.qm details:not([data-qm-load])').forEach((d, i) => { if (d.closest('.qm-device, .qm-decisions, #who')) d.open = true; }));
    await look(page, `${action}${user === 'ada' ? '-ada' : ''}-${size}`);
  }
  if (user === 'ben') {
    await page.goto(URL_BOARD);
    check(`the dashboard says that something waits (${size})`, /waits? for your answer/.test(await page.locator('.qm-line').innerText()) && (HARBOR ? await page.locator('a[data-app="quartermaster.mine"]').count() === 1 : /My skills \(\d+\)/.test(await page.locator('.sidebar').innerText())));
    await page.screenshot({path: join(shots, `dashboard-${size}.png`)});
  }
  if (user === 'ada') { // the dialogs
    for (const [name, id] of [['assign', '#assign'], ['connect', '#connect']]) { await page.goto(url(name === 'assign' ? 'project' : 'waiting', name === 'assign' ? {project_id: ids.Orchard} : {}) + id); await open(page).waitFor(); await look(page, `dialog-${name}-${size}`); }
    await page.goto(url('project', {project_id: ids.Orchard}));
    await page.click('text=Review draft');
    await open(page).locator('text=Release v4').first().waitFor();
    await look(page, `dialog-release-${size}`);
  }
  await page.context().close();
}))));

// 3. What the script adds. Each part has its own package, so they run side by side.
const fresh = async (name, files, more = {}) => (await qm('admin', 'create*Package', {name: `${name}-${Date.now().toString(36)}`, files, ...more})).package.id;
const drop = (page, target, tree) => page.evaluate(([target, tree]) => {
  const entry = ([name, body]) => typeof body === 'string' ? {isFile: true, isDirectory: false, name, file: yes => yes(new File([body], name))} : {isFile: false, isDirectory: true, name, createReader: () => { const all = Object.entries(body).map(entry), parts = [all.slice(0, 25), all.slice(25), []]; return {readEntries: yes => yes(parts.shift())}; }};
  const event = new Event('drop', {bubbles: true, cancelable: true});
  event.dataTransfer = {types: ['Files'], items: Object.entries(tree).map(e => ({webkitGetAsEntry: () => entry(e)})), files: []};
  [...document.querySelectorAll(target[0])].find(e => !target[1] || e.dataset.path === target[1]).dispatchEvent(event);
}, [target, tree]);
const item = (page, path) => page.locator(`.qm-tree [data-path="${path}"]`);
const tree = page => page.locator('.qm-tree .qm-file').evaluateAll(all => all.map(e => e.dataset.path));
const parts = {
  async editor() {
    const id = await fresh('editor', {'skills/graft/SKILL.md': skill('graft', 'Match the bark.'), 'skills/graft/a.md': 'One.\n', 'skills/graft/b.md': 'Two.\n', 'skills/graft/c.md': 'Three.\n'});
    const page = await login('admin'), target = url('package', {package_id: id}), area = page.locator('[data-qm=editor]');
    await page.goto(target);
    await area.press('Control+End'); await area.pressSequentially(' More words.');
    const typed = await area.inputValue(), asked = [];
    page.on('dialog', d => { asked.push(d.type()); d.dismiss(); });
    await page.click('.qm-heading nav a >> nth=0').catch(() => {});
    await page.waitForTimeout(300);
    check('leaving with typed text asks first, and staying keeps it', asked[0] === 'beforeunload' && page.url() === target && await area.inputValue() === typed, asked.join());
    await item(page, 'skills/graft/a.md').click();
    await page.waitForFunction(() => document.querySelector('[data-qm=editor]').value === 'One.\n');
    await area.fill('One and a half.\n');
    await item(page, 'skills/graft/SKILL.md').click();
    check('another file, and back: nothing typed is lost', await area.inputValue() === typed);
    await item(page, 'skills/graft/b.md').click();
    await page.click('text=Rename >> visible=true'); await open(page).locator('input').fill('two.md'); await open(page).locator('button[type=submit]').click();
    await page.click('[data-qm-do=move]'); await open(page).locator('input').fill('skills/graft/refs'); await page.screenshot({path: join(shots, 'editor-move.png')}); await open(page).locator('button[type=submit]').click();
    await item(page, 'skills/graft/c.md').click();
    await page.click('[data-qm-do=delete]');
    check('a deleted file is gone from the tree, and undo is there', !(await tree(page)).includes('skills/graft/c.md') && await page.isVisible('[data-qm-do=undo]'));
    await page.click('[data-qm-do=undo]');
    await item(page, 'skills/graft/c.md').dragTo(item(page, 'skills/graft/refs'));
    await page.click('.qm-add'); await open(page).locator('input').fill('../x.md'); await open(page).locator('button[type=submit]').click();
    check('a name that cannot be one is refused in the dialog', await open(page).locator('[role=alert]').innerText().then(t => t.includes('cannot be used')));
    await open(page).locator('input').fill('skills/graft/new.md'); await open(page).locator('button[type=submit]').click();
    await area.fill('New.\n');
    await drop(page, ['.qm-tree [data-folder]', 'skills/graft/refs'], {'tool.sh': '#!/bin/sh\necho hi\n'});
    await item(page, 'skills/graft/refs/tool.sh').waitFor();
    await page.click('[data-qm-do=changes]');
    const seen = await open(page).innerText();
    check('the changes are shown before a save, with what is new and can run', seen.includes('new thing can run') && seen.includes('+New.') && await page.locator('[data-qm-do=changes]').innerText() === '6 changes', seen.slice(0, 200));
    await page.screenshot({path: join(shots, 'editor-changes.png')});
    await page.keyboard.press('Escape');
    await page.screenshot({path: join(shots, 'editor-draft.png'), fullPage: true});
    await page.fill('.qm-save input[name=note]', 'All at once');
    await go(page, '[data-qm=save]');
    const v = await version(id);
    check('one save, one version, with every change in it and no question', v.number === 2 && asked.length === 1 && v.note === 'All at once' && v.files.map(f => f.path + (f.executable ? '*' : '')).join() === 'skills/graft/SKILL.md,skills/graft/a.md,skills/graft/new.md,skills/graft/refs/c.md,skills/graft/refs/tool.sh*,skills/graft/refs/two.md', v.files.map(f => f.path).join());
    check('the texts arrived', await text(id, 'skills/graft/a.md') === 'One and a half.\n' && await text(id, 'skills/graft/refs/two.md') === 'Two.\n');
    await page.click('[aria-label="Restore version 1"]');
    await go(page, () => open(page).locator('button[type=submit]').click());
    check('restoring an old version makes a new draft', await head(id) === 3 && await text(id, 'skills/graft/a.md') === 'One.\n', await said(page));
    const folder = join(mkdtempSync(join(process.env.QM_HOMES ?? tmpdir(), 'qm-up-')), 'juice');
    mkdirSync(join(folder, 'refs'), {recursive: true});
    for (let i = 0; i < 25; i++) writeFileSync(join(folder, 'refs', `${i}.md`), `${i}\n`);
    writeFileSync(join(folder, 'SKILL.md'), skill('juice', 'Chill it.'));
    await page.click('a:has-text("Upload")');
    await page.setInputFiles('#upload input[webkitdirectory]', folder);
    await page.waitForFunction(() => document.querySelector('#upload [data-qm-chosen]').textContent.startsWith('26'));
    await go(page, '#upload button[type=submit]');
    const next = await version(id);
    check('a chosen folder goes beside the other skill', next.number === 4 && next.skills.map(s => s.name).join() === 'graft,juice' && next.files.length === 30, `${next.files.length} files; ${await said(page)}`);
  },
  async conflict() {
    const id = await fresh('conflict', {'skills/graft/SKILL.md': skill('graft', 'Match the bark.'), 'skills/graft/a.md': 'One.\n', 'skills/graft/b.md': 'Two.\n'});
    const page = await login('admin'), area = page.locator('[data-qm=editor]');
    await page.goto(url('package', {package_id: id, path: 'skills/graft/a.md'}));
    await area.fill('Mine.\n');
    await item(page, 'skills/graft/b.md').click(); await page.waitForFunction(() => document.querySelector('[data-qm=editor]').value === 'Two.\n'); await area.fill('Two, mine.\n');
    await qm('robo', 'save*Version', {package_id: id, base: 1, files: {'skills/graft/a.md': 'Theirs.\n', 'skills/graft/SKILL.md': skill('graft', 'Match the bark on both sides.')}}).catch(() => qm('admin', 'save*Version', {package_id: id, base: 1, files: {'skills/graft/a.md': 'Theirs.\n', 'skills/graft/SKILL.md': skill('graft', 'Match the bark on both sides.')}}));
    await page.click('[data-qm=save]');
    await page.locator('.qm-conflict ins').first().waitFor();
    await page.locator('.qm-conflict ins:has-text("Two, mine.")').waitFor();
    check('someone saved first: the text stays, and both sets of changes are shown', (await page.locator('.qm-conflict').innerText()).includes('saved v2 first. Your text is still here.') && await area.inputValue() === 'Two, mine.\n' && await head(id) === 2);
    await look(page, 'conflict-desk');
    await page.click('text=Resolve changes');
    await open(page).locator('.qm-overlap').first().waitFor();
    check('only the file both changed is asked about', await open(page).locator('.qm-overlap h4').allInnerTexts().then(t => t.join()) === 'skills/graft/a.md');
    await open(page).locator('textarea').fill('Theirs and mine.\n');
    await look(page, 'dialog-resolve-desk');
    await open(page).locator('button[type=submit]').click();
    await go(page, '[data-qm=save]');
    check('the joined version has all of it', await head(id) === 3 && await text(id, 'skills/graft/a.md') === 'Theirs and mine.\n' && await text(id, 'skills/graft/b.md') === 'Two, mine.\n' && (await text(id, 'skills/graft/SKILL.md')).includes('both sides'), await said(page));
  },
  async library() {
    const page = await login('admin'), name = 'dropped-' + Date.now().toString(36);
    await page.goto(url('index'));
    await page.fill('.qm input[type=search]', 'weigh');
    check('typing finds a package by its skill', await page.locator('[data-qm-package]:visible').evaluateAll(a => a.map(e => e.dataset.qmPackage).join()) === 'harvest-tools');
    await page.fill('.qm input[type=search]', 'zzz');
    check('nothing found is said', await page.isVisible('text=No packages match.'));
    await page.fill('.qm input[type=search]', '');
    await page.selectOption('select[name=owner]', 'git');
    check('the owner filter shows what Git owns', await page.locator('[data-qm-package]:visible').evaluateAll(a => a.every(e => e.dataset.owner === 'git') && a.length > 0));
    await drop(page, ['[data-qm-drop]'], {press: {'SKILL.md': '---\nname: press\ndescription: Press apples.\n---\nPress <b>hard</b>.\n', tools: {'press.sh': '#!/bin/sh\necho press\n'}, pages: Object.fromEntries(Array.from({length: 40}, (_, i) => [`page-${i}.md`, `Page ${i} äöü\n`])), '.git': {config: 'secret'}}});
    await page.locator('[data-qm-preview]').waitFor();
    check('dropped files are shown before anything is sent', await page.locator('[data-qm-counts]').innerText() === '1 skill · 42 files' && await page.inputValue('[data-qm-preview] input[name=name]') === 'press' && !(await qm('admin', 'get*Packages', {search: 'press'})).packages.some(p => p.name === 'press'));
    await page.click('[data-qm-found] summary >> nth=0');
    check('a file opens as text', (await page.locator('[data-qm-found] pre').first().innerText()).includes('Press <b>hard</b>.'));
    await look(page, 'preview-desk');
    await page.fill('[data-qm-preview] input[name=name]', name);
    await go(page, 'text=Add as draft');
    const [made] = (await qm('admin', 'get*Packages', {search: name})).packages, v = made && await version(made.id);
    check('a dropped folder of 42 files arrives whole, without its .git', v?.files.length === 42 && v.files.some(f => f.path === 'skills/press/tools/press.sh' && f.executable) && !v.files.some(f => f.path.includes('.git')), `${v?.files.length} files; ${await said(page)}`);
    await page.goto(url('index'));
    await drop(page, ['[data-qm-drop]'], {'notes.md': 'Only words.\n'});
    check('one Markdown file becomes one skill', await page.locator('[data-qm-counts]').innerText() === '1 skill · 1 file' && await page.inputValue('[data-qm-preview] input[name=name]') === 'notes');
    await page.click('[data-qm-cancel]');
    check('Cancel puts it away', !await page.isVisible('[data-qm-preview]'));
    await page.click('text=From GitHub');
    await look(page, 'dialog-github-desk');
  },
  async answers() {
    const text1 = await fresh('answers', {'skills/graft/SKILL.md': skill('graft', 'Match the bark.')}), runs = await fresh('runs', [{path: 'skills/run/SKILL.md', content: skill('run', 'Run it.')}, {path: 'skills/run/go.sh', content: '#!/bin/sh\n', executable: true}]);
    for (const id of [text1, runs]) { await qm('admin', 'release*Version', {package_id: id, version: 1}); await qm('admin', 'assign*Package', {package_id: id, scope: 'user', target: ids.ada}); }
    const page = await login('ada', views.phone);
    await page.goto(url('waiting'));
    const offer = page.locator(`[data-qm=waiting][data-id="${runs}"]`);
    check('what can run is not under the one button', (await page.locator('.qm-batch').innerText()).includes('answers-') && !(await page.locator('.qm-batch').innerText()).includes('runs-') && (await offer.innerText()).includes('1 new thing can run.'));
    await offer.locator('details[data-qm-load] summary').click();
    await offer.locator('ins').first().waitFor();
    check('the files load where they are asked for', (await offer.innerText()).includes('skills/run/go.sh'));
    await offer.locator('[data-qm=decline]').click();
    await look(page, 'dialog-decline-phone');
    await go(page, () => open(page).locator('button[type=submit]').click());
    await page.click('text=/Previous answers/');
    check('a no needs no reason', /Declined\s/.test(await page.locator(`.qm-record[data-id="${runs}"]`).innerText()), await said(page));
    await page.locator(`.qm-record[data-id="${runs}"] >> text=Review again`).click();
    await open(page).locator('[data-qm=decline]').click();
    await open(page).last().locator('textarea').waitFor();
    await open(page).last().locator('textarea').fill('Not on my computers.');
    await go(page, () => open(page).last().locator('button[type=submit]').click());
    if (!await page.locator('.qm-decisions .qm-record').first().isVisible()) await page.click('text=/Previous answers/');
    check('the no is under the previous answers with its reason', (await page.locator('.qm-decisions').innerText()).includes('Not on my computers.'));
    await page.locator(`.qm-record[data-id="${runs}"] >> text=Review again`).click();
    await open(page).locator('[data-qm=accept]').waitFor();
    await look(page, 'dialog-again-phone');
    await go(page, () => open(page).locator('[data-qm=accept]').click());
    await go(page, '[data-qm="accept-all"]');
    const mine = (await qm('ada', 'get*Waiting')).packages.map(p => p.package_id);
    check('another answer, and the one button', !mine.includes(runs) && !mine.includes(text1), await said(page));
    const auto = page.locator(`.qm-record[data-id="${text1}"] input[name=on]`);
    if (!await auto.isVisible()) await page.click('text=/Previous answers/');
    await go(page, () => auto.click());
    check('the switch saves by itself, and the list stays open', await auto.isChecked() && await auto.isVisible(), await said(page));
  },
  async project() {
    const id = await fresh('project', {'skills/graft/SKILL.md': skill('graft', 'Match the bark.')});
    await qm('admin', 'release*Version', {package_id: id, version: 1});
    const page = await login('ada');
    await page.goto(url('project', {project_id: ids.Orchard}));
    await page.click('text=Assign package');
    await open(page).locator('select[name=package_id]').selectOption(String(id));
    await open(page).locator('input[name=required]').check();
    await go(page, () => open(page).locator('button[type=submit]').click());
    const row = page.locator(`.qm-assignment[data-id="${id}"]`);
    check('a package is assigned to the project', (await row.innerText()).includes('Required') && (await row.innerText()).includes('Follows releases'), await said(page));
    await row.locator('text=Edit').click();
    await open(page).locator('select[name=version]').selectOption('1');
    await look(page, 'dialog-edit-desk');
    await go(page, () => open(page).locator('text=Save assignment').click());
    check('and changed', (await row.innerText()).includes('Pinned to v1') && (await row.innerText()).includes('Optional') === false, await row.innerText());
    await row.locator('text=Edit').click();
    await go(page, () => open(page).locator('text=Take back').click());
    check('and taken back', await row.count() === 0, await said(page));
  },
};
const chosen = process.env.PARTS?.split(',') ?? Object.keys(parts);
await Promise.all(chosen.map(name => parts[name]().catch(e => check(`the part "${name}" went through`, false, e.stack.slice(0, 900)))));
for (const [i, page] of browser.contexts().flatMap(c => c.pages()).entries()) if (process.env.LAST) await page.screenshot({path: join(shots, `last-${i}.png`)});
await browser.close();
check('no page has a mistake at 1280 and 390 wide, light and dark', problems.length === 0, problems.slice(0, 60).join('\n'));
finish();
