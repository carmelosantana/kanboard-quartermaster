// The client itself: asks the board what this person's computers should have, and brings this one in step.
//
//  - It owns only what its lock file names. Anything else that is in the way is left alone and reported.
//  - A copy that someone edited is kept, and the whole package stands still on this computer until they decide.
//  - Folders are written beside their place and swapped in. A journal names every swap first, so a run that was killed
//    is finished by the next one.
import {existsSync, lstatSync, mkdirSync, readFileSync, readlinkSync, rmdirSync, symlinkSync} from 'node:fs';
import {arch, hostname, release} from 'node:os';
import {basename, dirname, join} from 'node:path';
import {Away, Board, Refused, address} from './board.mjs';
import {CONVERTER, back, market, unmarked} from './convert.mjs';
import {NEXT, TITLES, copyOf, detect, lacking, places} from './agents.mjs';
import {Env, real} from './env.mjs';
import {clearAway, differences, flush, flushTree, keepCopy, listHash, listOf, readTree, remove, rename, sha, writeFile, writeTree} from './files.mjs';
import {State} from './state.mjs';
import {MOST, checkList, plain, takeSet} from './trust.mjs';
import {branch, push, repository, treeAt} from './git.mjs';
import {excludes} from './checkouts.mjs';
import {oldInstaller} from './old.mjs';
import {clear, obstacles} from './takeover.mjs';

export const VERSION = '0.1.1';
const STAGE = '.quartermaster-stage';
const SIZE = 'A file has another size than Kanboard announced. Nothing was installed from it.';
const keyOf = e => `${e.package_id}:${e.project_id}`;

export class Client {
  constructor({env = new Env(), say = () => {}} = {}) {
    this.env = env;
    this.say = say;
    this.state = new State(env);
    this.folders = {market: join(env.data, 'market'), calm: join(env.data, 'calm'), scoped: join(env.data, 'scoped'), stage: join(env.data, 'stage'), kept: join(env.data, 'kept')};
  }

  // Signing in

  enrolled() { const c = this.state.config(); return Boolean(c.token && c.url); }

  /** With a one-time code from "My computers". `by` is the program that asks, if it is not the person's own command line. */
  async enrol({url, code, name = '', by = ''}) {
    this.#free(url);
    const board = new Board({url});
    // A name typed here counts most, then one typed on Kanboard, then what this computer calls itself.
    const own = String(name || hostname()).slice(0, 80);
    const got = await board.ask('enrol', {body: {code, name: own, named: Boolean(name), client: VERSION, platform: this.platform()}});
    return this.connect({url, token: got.token, user: plain(got.user, 200), device: plain(got.name, 80) || own, device_id: got.device_id, by});
  }

  /** With a token that Kanboard already gave, as Beige Code does it. */
  connect({url, token, user = '', device = hostname(), device_id = 0, by = ''}) {
    this.#free(url, user);
    const {checkouts, watch, ...rest} = this.state.config(), {board} = this.state.lock();
    // The numbers of projects are another Kanboard's own, and what this computer sent to one is not for the other.
    const same = !board || board === address(url) ? {checkouts, watch} : {};
    this.state.saveConfig({...rest, ...same, url: address(url), token, user, device, device_id, by: by || undefined, signed_out: undefined});
    return {url: address(url), user, device};
  }

  #free(url, user) {
    const c = this.state.config();
    if (c.token && (c.url !== address(url) || (user && c.user && c.user !== user))) throw new Error(`This computer already belongs to ${c.user} on ${c.url}. Run "quartermaster leave" there first.`);
  }

  /**
   * Forgets the board and asks it to forget this computer. What is installed stays unless clear is set.
   * @returns {Promise<object>} {left, kept: packages of which an edited copy was saved, folder: where, told: whether the board knows}
   */
  async leave({clear = false, wait = 0} = {}) {
    return this.state.alone(async () => {
      await this.#recover();
      const lock = this.state.lock(), config = this.state.config();
      const kept = clear ? await this.#clear(lock) : [];
      if (clear) excludes(lock, {}, this.env);
      let told = true;
      if (config.token) try { await new Board(config).ask('leave', {body: {}}); } catch (e) { told = e instanceof Refused && e.status === 401; }
      const {token, url, user, device, device_id, by, signed_out, checkouts, watch, ...rest} = config;
      this.state.saveConfig(clear ? rest : {...rest, checkouts, watch});
      lock.set = {number: 0, hash: ''};
      this.state.saveLock(lock);
      return {left: url ?? '', kept, folder: this.env.short(this.folders.kept), told};
    }, {wait});
  }

  /** Takes everything off this computer that the board gave it. Edited copies are saved first. */
  async #clear(lock) {
    const ctx = this.#context(lock), kept = [];
    for (const key of Object.keys(lock.packages)) {
      const {name} = lock.packages[key], {edited} = this.inspect(lock.packages[key]);
      if (edited.length) { this.#keep(lock.packages[key], edited); kept.push(name); }
      await this.#drop(ctx, lock, key, true);
    }
    await this.#shelf(lock);
    for (const its of ['allowed', 'here', 'board']) delete lock[its];
    return kept;
  }

  /** Says where the checkouts of a project lie on this computer. Its packages go there on the next run. */
  link(project, folder, on = true) {
    const config = this.state.config(), path = this.env.short(this.env.expand(folder)), all = config.checkouts ?? {};
    const list = (all[project] ?? []).filter(p => p !== path);
    this.state.saveConfig({...config, checkouts: {...all, [project]: on ? [...list, path] : list}});
    return on ? [...list, path] : list;
  }

  /**
   * Takes over what the old installer put in the way. Lists it, and changes it only with apply.
   * @returns {Promise<object>} {rows, applied, sync}
   */
  async takeover({agents = [], apply = false, changed = false, anyway = false} = {}) {
    if (!apply) { const lock = this.state.lock(); return {rows: obstacles(this.env, lock, agents), applied: [], timer: oldInstaller(this.env).timer}; }
    if (oldInstaller(this.env).timer && !anyway) throw new Error('The old installer still runs every 15 minutes and would write into the same folders again. Switch it off first: systemctl --user disable --now skills-sync.timer');
    const applied = await this.state.alone(async () => {
      await this.#recover();
      const lock = this.state.lock();
      const rows = obstacles(this.env, lock, agents).filter(r => r.take || changed);
      const done = await clear(this.env, this.state.config(), rows, this.folders.kept, this.say);
      for (const r of done) { const place = lock.packages[r.key].places[r.id]; place.blocked = place.blocked.filter(b => b !== r.what); if (!place.blocked.length) delete place.blocked; }
      this.state.saveLock(lock);
      return done;
    });
    return {rows: applied, applied, sync: await this.sync()};
  }

  /** With this on, every new version also waits for a word on this computer, whatever the board says. */
  confirm(on) { this.state.saveConfig({...this.state.config(), confirm: on}); return on; }

  // Sending

  /** Sends the packages of a checkout's newest commit. With watch, every run of this client looks for new commits there. */
  async push(folder, {only = [], project = 0, force = false, watch = false} = {}) {
    const board = this.#board();
    const result = await push(this.env, board, folder, {only, project, force, say: this.say});
    if (watch) {
      const config = this.state.config(), at = this.env.short((await repository(this.env, folder)).root);
      this.state.saveConfig({...config, watch: [...(config.watch ?? []).filter(w => w.folder !== at), {folder: at, project, only, commit: result.commit}]});
    }
    return result;
  }

  /** New commits of the checkouts this computer watches. */
  async #watched() {
    const config = this.state.config(), out = [];
    for (const w of config.watch ?? []) {
      try {
        const at = await repository(this.env, this.env.expand(w.folder));
        if (at.commit === w.commit) continue;
        const r = await push(this.env, this.#board(), at.root, {only: w.only ?? [], project: w.project ?? 0});
        const bad = r.packages.filter(p => p.state === 'failed');
        if (!bad.length) w.commit = at.commit;
        out.push(...r.packages.filter(p => p.state === 'new').map(p => ({name: p.name, version: p.version})));
        this.troubles.push(...bad.map(p => `${p.name} could not be sent from ${w.folder}: ${p.note}`));
      } catch (e) { this.troubles.push(`Nothing was sent from ${w.folder}: ${e.message}`); }
    }
    if (config.watch?.length) this.state.saveConfig(config);
    return out;
  }

  #board() {
    const config = this.state.config();
    if (!config.token) throw new Error('This computer is not enrolled yet. Make a code under "My computers" on your Kanboard and run: quartermaster enrol <address> <code>');
    return new Board(config);
  }

  /** Sends what someone changed in a copy here as a suggestion for its package. The copy stays as it is. */
  async propose(name, {title, note = '', into = '', to = ''} = {}) {
    const {record, changes, clash} = this.edits(name);
    if (!changes.size) throw new Error(`Nothing of "${name}" is changed here.`);
    if (clash.length) throw new Error(`Two copies here have different changes in the same file: ${clash.join(', ')}. Make them the same first.`);
    const files = [...changes].filter(([, f]) => f !== null).map(([path, f]) => ({path, content_base64: f.bytes.toString('base64'), executable: f.x}));
    const r = await this.#board().ask('propose', {body: {package_id: record.id, base: record.version, title: title || `Changes to ${name} from ${this.state.config().device}`, note, files, leave_out: [...changes].filter(([, f]) => f === null).map(([p]) => p)}});
    const entry = (this.state.lock().set.entries ?? []).find(x => x.package_id === record.id), offered = Number(entry?.offered?.version) || 0;
    const out = {id: Number(r.id) || 0, url: plain(r.url), title: plain(r.title), old: offered > record.version ? offered : 0, files: [...changes.keys()], elsewhere: (r.patches ?? []).filter(p => p.copied).map(p => ({repo: plain(p.repo), files: p.files.map(f => plain(f))}))};
    if (into) {
      if (entry?.install?.owner !== 'git') throw new Error('The board owns this package, so there is no repository to write a branch in.');
      const path = /, folder (.*?)(?:, branch|$)/.exec(entry.install.source)?.[1] ?? '';
      out.branch = await branch(this.env, this.env.expand(into), {name, commit: r.commit, path, branch: to || `quartermaster/${name}-${out.id}`, title: out.title, changes});
    }
    return out;
  }

  platform() { return `${this.env.platform} ${release().split('.')[0]} ${arch()}`; }

  #context(lock) {
    const config = this.state.config();
    return {env: this.env, config, folders: this.folders, agents: detect(this.env, config), lock};
  }

  // The run

  /**
   * @returns {Promise<object>} {packages, warnings, changed, away, number, traffic}
   */
  async sync({acceptOlder = false, wait = 0, only = null, restore = null, undo = null, resume = null, allow = null} = {}) {
    return this.state.alone(async () => {
      const config = this.state.config();
      if (!config.token) throw new Error('This computer is not enrolled yet. Make a code under "My computers" on your Kanboard and run: quartermaster enrol <address> <code>');
      await this.#recover();
      const lock = this.state.lock();
      const board = new Board(config);
      const changed = [];
      let away = '';
      this.troubles = [];
      const sent = await this.#watched();
      try {
        await this.#ask(board, lock, acceptOlder);
        if (config.signed_out) this.state.saveConfig({...this.state.config(), signed_out: undefined});
      } catch (e) {
        // Taken off the list on Kanboard. The token is kept, in case an old backup was restored only for a moment.
        if (e instanceof Refused && e.status === 401) this.state.saveConfig({...this.state.config(), signed_out: true});
        if (!(e instanceof Away)) throw e;
        away = e.message;
      }
      if (!away) {
        // The packages of another Kanboard have the same numbers, so none of them may be taken for one of this one.
        if (lock.board && lock.board !== config.url) await this.#clear(lock);
        lock.board = config.url;
      }
      const ctx = this.#context(lock);
      const failed = new Map();
      if (!away) try { await this.#fetch(board, lock, failed); } catch (e) { if (!(e instanceof Away)) throw e; away = e.message; }
      this.#tell(lock, {undo, resume, restore});
      const entries = lock.set.entries ?? [];
      const wanted = new Map(entries.filter(e => e.install).map(e => [keyOf(e), e]));
      lock.here = {};
      if (config.confirm) for (const [key, e] of wanted) {
        const p = lock.packages[key];
        if (allow === e.name) lock.allowed = {...lock.allowed, [key]: e.install.tree};
        if (p?.tree === e.install.tree || lock.allowed?.[key] === e.install.tree) continue;
        lock.here[key] = e.install.version;
        // What is there stays there. Its entry goes on with the version it has.
        if (p) wanted.set(key, {...e, install: {...e.install, version: p.version, tree: p.tree}}); else wanted.delete(key);
      }

      // Folders first, all of them, then the marketplace that names them, then the agents' own commands.
      const work = [];
      for (const [key, e] of wanted) {
        try {
          const done = failed.has(key) ? null : await this.#folders(ctx, lock, key, e, restore);
          if (done) work.push(done);
          if (done?.changed) changed.push({name: e.name, version: this.#target(lock, key, e).version});
        } catch (error) { if (error instanceof Crash) throw error; failed.set(key, error.message); }
      }
      if (!away) for (const key of Object.keys(lock.packages)) if (!wanted.has(key) && !lock.here[key]) {
        const name = lock.packages[key].name;
        try { if (await this.#drop(ctx, lock, key)) changed.push({name, version: 0}); } catch (error) { failed.set(key, error.message); }
      }
      await this.#shelf(lock);
      excludes(lock, config, this.env);
      await this.#tools(ctx, lock, work, failed);
      this.state.saveLock(lock);

      const report = this.#report(ctx, lock, failed);
      if (!away) away = await this.#send(board, lock, report);
      this.#sweep(lock);
      this.state.saveLock(lock);
      return {...report, changed, sent, away, traffic: board.traffic, waiting: this.waiting(lock)};
    }, {wait});
  }

  /** The small question, and the whole answer when something is new. */
  async #ask(board, lock, acceptOlder) {
    const last = lock.set;
    const small = await board.ask('check', {query: {n: last.number, h: last.hash.slice(0, 16)}});
    if (small.same && last.entries) return;
    const set = await board.ask('set');
    if (set.complete !== true || !Array.isArray(set.entries) || set.entries.length !== set.count || !Number.isInteger(set.number)) throw new Away('Kanboard sent only a part of the list. Nothing was changed.');
    let taken;
    try { taken = takeSet(set); } catch (e) { throw new Away(e.message); }
    if (!acceptOlder && last.entries && (set.number < last.number || (set.number === last.number && set.hash !== last.hash)))
      throw new Error(`Kanboard went back in time: it is at list ${set.number}, and this computer already saw ${last.number}. A backup may have been restored. Nothing was changed. If that is right, run: quartermaster sync --accept-older`);
    lock.set = {...taken, at: new Date().toISOString()};
  }

  /** Brings every missing content here. A package with a wrong list or a wrong byte fails alone. */
  async #fetch(board, lock, failed) {
    const need = new Map(); // hash => the packages that want it, each with the size its list says
    for (const e of lock.set.entries ?? []) {
      if (!e.install) continue;
      const list = lock.set.trees[e.install.tree];
      try {
        checkList(list, e.install.tree);
        const git = await this.#git(e);
        if (git) throw new Error(git);
      } catch (error) { failed.set(keyOf(e), error.message); continue; }
      for (const [, , size, hash] of list) if (!this.state.has(hash)) (need.get(hash) ?? need.set(hash, []).get(hash)).push({key: keyOf(e), size});
    }
    const left = [...need.keys()];
    while (left.length) {
      const {files} = await board.ask('files', {body: {hashes: left.slice(0, 500)}});
      const got = Object.keys(files ?? {}).filter(h => need.has(h) && left.includes(h));
      if (!got.length) throw new Away('Kanboard did not send the files it named.');
      for (const hash of got) {
        const text = String(files[hash]), fits = text.length <= Math.ceil(MOST.file / 3) * 4;
        try {
          if (!fits) throw new Error(SIZE);
          const bytes = Buffer.from(text, 'base64');
          this.state.put(hash, bytes);
          for (const {key, size} of need.get(hash)) if (size !== bytes.length) failed.set(key, SIZE);
        } catch (error) { for (const {key} of need.get(hash)) failed.set(key, error.message); }
        left.splice(left.indexOf(hash), 1);
      }
    }
  }

  /** A package that Git owns is compared with Git itself where this computer has that commit, so the board alone cannot slip something in. */
  async #git(e) {
    if (e.install.owner !== 'git' || !e.install.commit) return '';
    const seen = await treeAt(this.env, this.state.config(), e.name, e.install.source, e.install.commit);
    return seen === null || seen === e.install.tree ? '' : `The files Kanboard sent are not the ones Git has at ${e.install.commit.slice(0, 10)}. Nothing was installed from it.`;
  }

  #tell(lock, {undo, resume, restore}) {
    const find = name => Object.entries(lock.packages).filter(([, p]) => p.name === name);
    for (const name of [undo, resume, restore]) if (name && !find(name).length) throw new Error(`"${name}" is not installed here.`);
    if (undo) for (const [, p] of find(undo)) {
      if (!p.previous) throw new Error(`There is no earlier version of "${undo}" on this computer.`);
      p.hold = {not: p.tree, use: p.previous};
    }
    if (resume) for (const [, p] of find(resume)) delete p.hold;
  }

  /** The version this computer should have: the board's, unless its person went back to the one before. */
  #target(lock, key, e) {
    const have = lock.packages[key];
    if (have?.hold && have.hold.not === e.install.tree) return {...have.hold.use, held: true};
    return {version: e.install.version, tree: e.install.tree, list: lock.set.trees[e.install.tree] ?? have?.list};
  }

  #package(e, target) {
    return {key: keyOf(e), name: e.name, project: e.project_id, projectName: e.project, agents: e.agents, tree: target.tree, version: target.version, files: new Map(target.list.map(([path, x, size, hash]) => [path, {bytes: this.#content(hash, size), x: Boolean(x)}]))};
  }

  #content(hash, size) {
    const bytes = this.state.get(hash);
    if (bytes.length !== size) throw new Error(SIZE);
    return bytes;
  }

  /**
   * What became of the copies the lock file names.
   * @returns {{edited: object[], gone: string[]}}
   */
  inspect(record) {
    const edited = [], gone = [];
    for (const [id, place] of Object.entries(record.places)) {
      for (const [dir, unit] of Object.entries(place.units ?? {})) {
        if (unit.link) { if (linkTo(dir) !== unit.link) (exists(dir) ? edited.push({id, dir, files: ['']}) : gone.push(id)); continue; }
        const now = existsSync(dir) ? readTree(dir, unit.files.map(f => f[0])) : null;
        if (now === null) gone.push(id);
        else { const files = differences(unit.files, listOf(now)); if (files.length) edited.push({id, dir, files}); }
      }
      const copy = place.copy && existsSync(place.copy.dir) ? differences(place.copy.files, listOf(readTree(place.copy.dir, place.copy.files.map(f => f[0])))) : [];
      if (copy.length) edited.push({id, dir: place.copy.dir, files: copy});
    }
    return {edited, gone: [...new Set(gone)]};
  }

  /** Writes the folders of one package. Answers null when nothing may be touched. */
  async #folders(ctx, lock, key, e, restore) {
    const have = lock.packages[key];
    const target = this.#target(lock, key, e);
    const pkg = this.#package(e, target);
    const all = places(ctx, pkg);
    const seen = have ? this.inspect(have) : {edited: [], gone: []};
    const force = restore === e.name;
    if (have) this.#settled(have, all, seen);
    if (have) {
      have.edited = seen.edited.map(({id, dir, files}) => ({id, dir, files}));
      if (force && seen.edited.length) this.#keep(have, seen.edited);
      if (!force && seen.edited.length) { have.conflict = target.tree !== have.tree ? {version: target.version, tree: target.tree} : null; this.state.saveLock(lock); return null; }
      delete have.conflict;
      if (force) have.edited = [];
    }
    const next = {id: e.package_id, project: e.project_id, projectName: e.project, name: e.name, agents: e.agents, version: target.version, tree: target.tree, list: target.list, places: {}, edited: [],
      previous: have ? (have.tree === target.tree ? have.previous : target.held ? null : {version: have.version, tree: have.tree, list: have.list}) : null, ...(have?.hold ? {hold: have.hold} : {}), at: have?.at ?? ''};
    if (have?.hold && !target.held) delete next.hold;

    const steps = [];
    const stage = this.#stages();
    const undone = new Set(force ? seen.edited.map(e => e.dir) : []); // right by the lock file, but not on the disk
    for (const place of all) {
      const old = have?.places[place.id];
      const row = next.places[place.id] = {agent: place.agent, home: place.home, shown: place.shown, parts: place.parts, ...(place.by ? {by: place.by} : {}), ...(place.cannot ? {cannot: place.cannot} : {}), ...(place.trust ? {trust: place.trust} : {}), units: {}};
      // Whoever removed a copy by hand does not want it back. The client's own folder is no one's choice.
      const removed = !force && old && place.id !== 'root' && (old.removed || seen.gone.includes(place.id));
      if (removed) { row.removed = true; continue; }
      for (const unit of place.units ?? []) {
        const files = unit.link ? null : unit.files;
        const was = old?.units?.[unit.dir];
        const record = unit.link ? {link: unit.link} : {files: listOf(files)};
        const here = exists(unit.dir);
        if (!was && here) { (row.blocked ??= []).push(unit.dir); continue; } // someone else's
        row.units[unit.dir] = record;
        const same = was && here && !undone.has(unit.dir) && (unit.link ? was.link === unit.link && linkTo(unit.dir) === unit.link : !was.link && listHash(was.files) === listHash(record.files));
        if (!same) steps.push({dir: unit.dir, staged: stage(unit.dir), old: stage(unit.dir), files, link: unit.link ?? null});
      }
      if (place.tool) { row.tool = true; if (old?.tool && old.copy) row.copy = old.copy; if (old?.ours) row.ours = true; }
      if (force) delete row.copy;
    }
    // Folders the package no longer has.
    const kept = new Set(Object.values(next.places).flatMap(p => Object.keys(p.units)));
    for (const [id, place] of Object.entries(have?.places ?? {})) for (const dir of Object.keys(place.units ?? {}))
      if (!kept.has(dir) && !seen.gone.includes(id) && exists(dir)) steps.push({dir, staged: null, old: stage(dir)});
    // Agents that no longer get it, or get it another way.
    const leaving = Object.entries(have?.places ?? {}).filter(([id, p]) => p.tool && p.ours && !next.places[id]?.tool).map(([id]) => id);

    const moved = have?.tree !== next.tree || steps.length > 0;
    if (moved) next.at = new Date().toISOString();
    if (steps.length) this.#swap(lock, key, next, steps); else { lock.packages[key] = next; this.state.saveLock(lock); }
    return {key, pkg, all, changed: moved, leaving, before: have};
  }

  /** An edit that came back as the new version is no edit any more. The lock file learns what is there, and the swap finds it done. */
  #settled(have, all, seen) {
    const coming = new Map(all.flatMap(p => (p.units ?? []).filter(u => u.files).map(u => [u.dir, u.files])));
    seen.edited = seen.edited.filter(({id, dir}) => {
      const want = coming.get(dir), now = existsSync(dir) ? readTree(dir) : null;
      if (!want || !now || !have.places[id]?.units?.[dir] || differences(listOf(unmarked(want)), listOf(unmarked(now))).length) return true;
      have.places[id].units[dir] = {files: listOf(now)};
      return false;
    });
  }

  /** Names for folders on the same disk as their target, but outside every folder an agent searches. */
  #stages() {
    let n = 0;
    return dir => {
      const up = dirname(dir);
      const parent = dir.startsWith(this.env.data) ? this.env.data : existsSync(up) ? dirname(real(up)) : real(existing(up));
      return join(parent, STAGE, `${process.pid}-${++n}`);
    };
  }

  #swap(lock, key, next, steps) {
    const roots = [...new Set(steps.flatMap(s => [s.staged, s.old]).filter(Boolean).map(dirname))];
    this.state.saveJournal({phase: 'stage', roots});
    for (const s of steps) {
      if (!s.staged) continue;
      mkdirSync(dirname(s.staged), {recursive: true});
      if (s.link) link(s.link, s.staged); else writeTree(s.staged, s.files);
      this.#crash('staging');
    }
    for (const root of roots) { flush(root); flush(dirname(root)); }
    this.state.saveJournal({phase: 'swap', roots, key, next, steps: steps.map(({dir, staged, old}) => ({dir, staged, old}))});
    this.#crash('journal');
    this.#finish(this.state.journal(), lock);
  }

  /** Does the swaps a journal names, from wherever they stopped. */
  #finish(journal, lock) {
    for (const s of journal.steps) {
      if (s.staged && !exists(s.staged)) continue; // done before
      if (exists(s.dir)) { mkdirSync(dirname(s.old), {recursive: true}); if (exists(s.old)) remove(s.old); clearAway(s.dir, s.old); }
      this.#crash('between');
      if (s.staged) { mkdirSync(dirname(s.dir), {recursive: true}); rename(s.staged, s.dir); }
      this.#crash('swapped');
    }
    for (const up of new Set(journal.steps.map(s => dirname(s.dir)))) flush(up);
    if (journal.next === null) delete lock.packages[journal.key]; else lock.packages[journal.key] = journal.next;
    this.state.saveLock(lock);
    this.#crash('locked');
    for (const root of journal.roots) remove(root);
    this.state.saveJournal(null);
  }

  async #recover() {
    const journal = this.state.journal();
    if (!journal) return;
    if (journal.phase === 'swap') { this.say('The last run was cut short. Finishing it.'); this.#finish(journal, this.state.lock()); return; }
    for (const root of journal.roots) remove(root);
    this.state.saveJournal(null);
  }

  /** Only for tests: stops as if the power went. */
  #crash(point) {
    const want = this.env.testing ? this.env.env.QM_CRASH_AT : undefined;
    if (!want) return;
    const [name, times = '1'] = want.split(':');
    if (name !== point) return;
    this.crashes = (this.crashes ?? 0) + 1;
    if (this.crashes < Number(times)) return;
    if (this.env.env.QM_CRASH_HARD) process.kill(process.pid, 'SIGKILL');
    throw new Crash(point);
  }

  /** The marketplace folder names the packages that are there now. */
  async #shelf(lock) {
    const list = Object.values(lock.packages).filter(p => !p.project).map(p => ({name: p.name}));
    const file = join(this.folders.market, '.claude-plugin', 'marketplace.json');
    const text = market(list);
    if (readText(file) !== text) writeFile(file, text, 0o644);
  }

  /** Lets the agents that have a plugin command make their copies, and reads each back. */
  async #tools(ctx, lock, work, failed) {
    const lines = new Map();
    for (const {key, pkg, all, leaving, before} of work) {
      const record = lock.packages[key];
      for (const id of leaving) {
        const old = places({...ctx, agents: detect(this.env, {})}, {...pkg, agents: before.agents ?? {}}).find(p => p.id === id);
        if (old?.tool) queue(lines, old.tool.line, () => old.tool.remove());
      }
      for (const place of all) {
        const row = record.places[place.id];
        if (!place.tool || row.removed) continue;
        queue(lines, place.tool.line, async () => {
          try { await this.#tool(place, row, record, before?.places[place.id]); } catch (error) { row.failed = error.message; }
          this.state.saveLock(lock);
          this.#crash('tool');
        });
      }
    }
    await Promise.all([...lines.values()].map(async jobs => { for (const job of jobs) await job(); }));
    for (const {key} of work) {
      const bad = Object.values(lock.packages[key]?.places ?? {}).find(p => p.failed);
      if (bad) failed.set(key, bad.failed);
    }
  }

  async #tool(place, row, record, old) {
    delete row.failed;
    const other = place.tool.other();
    if (other) { row.blocked = [other]; delete row.ours; return; }
    const at = place.tool.find();
    if (at === null && old?.ours && old.tree) { row.removed = true; return; } // taken out with the agent's own command
    const folder = place.tool.folder;
    if (!old?.ours && folder && exists(folder)) { row.blocked = [folder]; return; } // someone else's
    const root = Object.keys(record.places.root.units)[0];
    const given = readTree(place.agent === 'grok' && existsSync(join(this.folders.calm, record.name)) ? join(this.folders.calm, record.name) : root);
    if (old?.ours && old.tree === record.tree && old.converter === CONVERTER && at !== null && (place.tool.shared ? place.tool.fresh() : row.copy)) {
      Object.assign(row, {ours: true, tree: old.tree, converter: old.converter});
      return;
    }
    row.ours = true;
    await place.tool.install();
    const made = place.tool.find();
    if (made === null) throw new Error(`${TITLES[place.agent]} says it installed ${record.name}, but its copy is not there.`);
    if (place.tool.shared) { if (!place.tool.fresh()) throw new Error(`${TITLES[place.agent]} still has the version before.`); } else {
      const copy = readTree(made, listOf(given).map(f => f[0]));
      const lacks = lacking(place, given, copy);
      if (lacks.length) throw new Error(`${TITLES[place.agent]} has other files than it was given: ${lacks.slice(0, 3).join(', ')}`);
      flushTree(made);
      row.copy = {dir: made, files: listOf(copy)};
    }
    Object.assign(row, {tree: record.tree, converter: CONVERTER});
  }

  /** Takes a package off this computer. Answers false when an edited copy stays, unless even that goes. */
  async #drop(ctx, lock, key, all = false) {
    const record = lock.packages[key];
    const {edited, gone} = this.inspect(record);
    record.edited = edited;
    if (edited.length && !all) { record.leaving = true; this.state.saveLock(lock); return false; }
    // The agents let go of it first, while the folder they read it from is still there.
    const pkg = {key, name: record.name, project: record.project, projectName: record.projectName, agents: record.agents ?? {}, tree: record.tree, version: record.version, files: new Map(record.list.map(([path, x, , hash]) => [path, {bytes: this.#maybe(hash), x: Boolean(x)}]))};
    for (const place of places({...ctx, agents: detect(this.env, {})}, pkg)) if (place.tool && record.places[place.id]?.ours && !record.places[place.id].removed) {
      await place.tool.remove();
    }
    const stage = this.#stages();
    const steps = Object.entries(record.places).filter(([id]) => !gone.includes(id) || id === 'root').flatMap(([, p]) => Object.keys(p.units ?? {})).filter(exists).map(dir => ({dir, staged: null, old: stage(dir)}));
    if (steps.length) this.#swap(lock, key, null, steps); else delete lock.packages[key];
    this.state.saveLock(lock);
    for (const s of steps) try { rmdirSync(dirname(s.dir)); } catch { /* something else is in it */ }
    return true;
  }

  #maybe(hash) { try { return this.state.get(hash); } catch { return Buffer.alloc(0); } }

  /** A copy of what someone wrote, before anything replaces it. */
  #keep(record, edited) {
    const at = join(this.folders.kept, `${record.name}-${new Date().toISOString().replace(/[:.]/g, '-')}`);
    edited.forEach((e, i) => { if (exists(e.dir)) keepCopy(e.dir, at, `${i + 1}-${basename(e.dir)}`); });
    this.say(`Your edited copy of ${record.name} is in ${this.env.short(at)}.`);
    return at;
  }

  // Telling

  /** Released versions without a yes: the ones nobody answered yet, and the ones that got a no. */
  waiting(lock = this.state.lock()) {
    const offered = said => {
      const seen = new Set();
      return (lock.set.entries ?? []).filter(e => e.offered && e.decision === said && !seen.has(e.package_id) && seen.add(e.package_id)).map(e => ({package_id: e.package_id, name: e.name, version: e.offered.version, project_id: e.project_id, project: e.project}));
    };
    return {url: lock.set.waiting_url ?? '', packages: offered(''), declined: offered('no')};
  }

  #report(ctx, lock, failed) {
    const packages = [];
    const entries = new Map((lock.set.entries ?? []).map(e => [keyOf(e), e]));
    for (const [key, p] of Object.entries(lock.packages)) {
      const row = this.#row(p, entries.get(key), failed.get(key));
      if (lock.here?.[key] && row.state === 'current') Object.assign(row, {state: 'behind', note: `Version ${lock.here[key]} waits for a word on this computer: quartermaster allow ${p.name}`});
      packages.push(row);
    }
    for (const [key, version] of Object.entries(lock.here ?? {})) if (!lock.packages[key] && entries.has(key)) { const e = entries.get(key); packages.push({package_id: e.package_id, project_id: e.project_id, name: e.name, version: 0, tree: '', state: 'behind', note: `Version ${version} waits for a word on this computer: quartermaster allow ${e.name}`, places: []}); }
    for (const [key, message] of failed) if (!lock.packages[key] && entries.has(key)) { const e = entries.get(key); packages.push({package_id: e.package_id, project_id: e.project_id, name: e.name, version: 0, tree: '', state: 'failed', note: message, places: []}); }
    packages.sort((a, b) => a.name < b.name ? -1 : 1);
    return {number: lock.set.number, client: VERSION, platform: this.platform(), agents: ctx.agents.map(a => ({agent: a.agent, home: this.env.short(a.home)})), warnings: this.warnings(ctx), packages};
  }

  #row(p, entry, failure) {
    const rows = [];
    for (const [id, place] of Object.entries(p.places)) {
      if (id === 'root') continue;
      const from = place.by ? p.places[place.by] : place;
      const mine = (p.edited ?? []).filter(e => e.id === id || (e.id === 'root' && from?.tool && place.agent === 'claude')).flatMap(e => e.files);
      const [state, note] = failure && place.failed ? ['failed', place.failed]
        : place.cannot ? ['unsupported', place.cannot]
        : place.removed ? ['edited', 'You removed it here, so it stays away. "quartermaster restore" brings it back.']
        : place.blocked ? ['unsupported', `Left alone, because it is not from Quartermaster: ${place.blocked.map(b => this.env.short(b)).join(', ')}`]
        : mine.length ? [p.conflict ? 'conflict' : 'edited', `Changed here: ${mine.slice(0, 5).join(', ')}${mine.length > 5 ? ` and ${mine.length - 5} more` : ''}`]
        : place.parts?.length ? ['current', `Not for this agent: ${place.parts.join(', ')}`] : ['current', ''];
      const lists = Object.values((from?.units && Object.keys(from.units).length ? from.units : null) ?? {});
      const files = place.copy ? place.copy.files : lists.flatMap((u, i) => (u.files ?? []).map(f => [`${i}/${f[0]}`, ...f.slice(1)]));
      const hash = files.length ? listHash(files) : from?.tool ? listHash(Object.values(p.places.root.units)[0].files) : '';
      rows.push({agent: place.agent, folder: place.shown, state, hash, converter: CONVERTER, note: [note, place.by ? `Reads the copy in ${from?.shown}.` : '', place.trust ?? ''].filter(Boolean).join(' '), next: state === 'current' && Date.now() - Date.parse(p.at || 0) < 86400000 ? NEXT[place.agent] ?? 'Start a new session.' : ''});
    }
    const states = rows.map(r => r.state);
    const edited = (p.edited?.length ?? 0) > 0 || rows.some(r => r.state === 'edited' && !/removed it/.test(r.note)) ;
    const newer = p.conflict || (edited && entry?.install && entry.install.tree !== p.tree);
    const state = failure && !edited ? 'failed' : edited ? (newer ? 'conflict' : 'edited') : p.hold ? 'behind' : states.length && states.every(s => s === 'unsupported') ? 'unsupported' : states.length && states.every(s => s === 'edited') ? 'edited' : 'current';
    const note = failure ? failure : p.leaving ? 'You no longer have this package, but you changed this copy, so it stays.' : p.hold ? `Held at version ${p.version} on this computer.` : edited && newer ? 'You changed this copy, and there is a newer version. Send your changes back or restore it.' : edited ? 'You changed this copy. It is kept.' : '';
    return {package_id: p.id, project_id: p.project, name: p.name, project: p.projectName, version: p.version, tree: p.tree, state, note, places: rows};
  }

  async #send(board, lock, report) {
    const body = {...report, packages: report.packages.map(({name, version, project, ...p}) => p)};
    const {url, device_id} = this.state.config(), hash = sha(JSON.stringify([url, device_id, body]));
    if (lock.told?.hash === hash && Date.now() - Date.parse(lock.told.at) < 86400000) return '';
    try { await board.ask('report', {body}); lock.told = {hash, at: new Date().toISOString()}; return ''; } catch (e) { if (e instanceof Away || e instanceof Refused) return `The report did not get through: ${e.message}`; throw e; }
  }

  warnings(ctx = this.#context(this.state.lock())) {
    const out = [...this.troubles ?? []], newest = ctx.lock.set.client;
    if (newest && newest !== VERSION) out.push(`Kanboard has another version of this client (${newest}, here ${VERSION}). "My computers" shows the line that installs it.`);
    const old = oldInstaller(this.env);
    if (old.timer) out.push('The old installer still runs every 15 minutes (skills-sync.timer) and writes into the same folders. Switch it off before you take skills over.');
    for (const a of ctx.agents) for (const folder of a.linked ?? []) {
      const plugins = join(folder, 'plugins');
      if (real(plugins) !== real(join(a.home, 'config', 'plugins'))) out.push(`An Antigravity account of T3 Code has its own plugins folder and does not see these skills: ${this.env.short(folder)}`);
    }
    return out;
  }

  /** What is here, from the lock file and the disk. No network and no change. */
  status() {
    const lock = this.state.lock(), config = this.state.config(), ctx = this.#context(lock);
    for (const p of Object.values(lock.packages)) p.edited = this.inspect(p).edited;
    const report = this.#report(ctx, lock, new Map(Object.entries(lock.packages).flatMap(([k, p]) => { const bad = Object.values(p.places).find(x => x.failed); return bad ? [[k, bad.failed]] : []; })));
    return {enrolled: Boolean(config.token), signed_out: config.signed_out === true, url: config.url ?? '', user: config.user ?? '', device: config.device ?? '', by: config.by ?? '', told_at: lock.told?.at ?? '', asked_at: lock.set.at ?? '', unfinished: this.state.journal() !== null, ...report, waiting: this.waiting(lock)};
  }

  /** The edits of one package on this computer, in the package's own words. */
  edits(name) {
    const lock = this.state.lock();
    const found = Object.entries(lock.packages).filter(([, p]) => p.name === name);
    if (!found.length) throw new Error(`"${name}" is not installed here.`);
    const ctx = this.#context(lock), changes = new Map(), clash = [];
    for (const [key, p] of found) {
      const entry = {package_id: p.id, project_id: p.project, project: p.projectName, name: p.name, agents: p.agents ?? {}};
      const pkg = this.#package(entry, p);
      const where = new Map();
      for (const place of places(ctx, pkg)) {
        for (const u of place.units ?? []) if (u.as) where.set(u.dir, {...u.as, given: u.files});
        const copy = p.places[place.id]?.copy;
        if (copy) where.set(copy.dir, {...place.as, agent: place.agent});
      }
      const root = Object.keys(p.places.root.units)[0];
      for (const {dir, files} of this.inspect(p).edited) {
        const as = where.get(dir), now = existsSync(dir) ? readTree(dir) : new Map();
        if (!as) continue;
        for (const path of files) {
          if (as.agent === 'antigravity' && !path.startsWith('skills/')) continue; // files agy made up
          const change = back(pkg.files, path, now.get(path) ?? null, as, as.given ?? where.get(root).given);
          if (!change) continue;
          const before = changes.get(change.path);
          if (before !== undefined && (before === null ? change.f !== null : change.f === null || !before.bytes.equals(change.f.bytes))) clash.push(change.path);
          changes.set(change.path, change.f);
        }
      }
      if (changes.size) return {key, record: p, files: pkg.files, changes, clash};
    }
    return {key: found[0][0], record: found[0][1], files: new Map(), changes, clash};
  }

  #sweep(lock) {
    const keep = new Set();
    const add = list => { for (const f of list ?? []) keep.add(f[3]); };
    for (const list of Object.values(lock.set.trees ?? {})) add(list);
    for (const p of Object.values(lock.packages)) { add(p.list); add(p.previous?.list); add(p.hold?.use?.list); }
    this.state.sweep(keep);
  }
}

export class Crash extends Error { constructor(point) { super('Stopped on purpose at: ' + point); } }

const queue = (lines, line, job) => (lines.get(line) ?? lines.set(line, []).get(line)).push(job);
const exists = path => { try { lstatSync(path); return true; } catch { return false; } };
const linkTo = path => { try { return lstatSync(path).isSymbolicLink() ? realLink(path) : null; } catch { return null; } };
const realLink = path => { const to = readlinkSync(path); return to.startsWith('/') || /^[A-Za-z]:/.test(to) ? to : join(dirname(path), to); };
const existing = path => { while (!existsSync(path) && dirname(path) !== path) path = dirname(path); return path; };
/** On Windows a junction, which needs no administrator rights. */
function link(to, at) { process.platform === 'win32' ? symlinkSync(to, at, 'junction') : symlinkSync(to, at); }
const readText = file => { try { return readFileSync(file, 'utf8'); } catch { return null; } };
