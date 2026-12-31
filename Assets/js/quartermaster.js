/* Quartermaster: dialogs, dropping files, and a question before typed text is lost. Every page works without this file. */
var Quartermaster = (function () {
	'use strict';
	var all = (selector, root) => Array.from((root || document).querySelectorAll(selector));
	var encoder = new TextEncoder();
	var LITTER = /(^|\/)(\.git|node_modules|__MACOSX|\.DS_Store|Thumbs\.db)(\/|$)/;

	/* One zip out of many files: PHP takes only a few files at a time and drops the rest. The files are stored as they are. */
	var table = Array.from({ length: 256 }, (_, n) => { for (var i = 0; i < 8; i++) n = n & 1 ? 0xedb88320 ^ (n >>> 1) : n >>> 1; return n >>> 0; });
	var crc = bytes => { var c = 0xffffffff; for (var i = 0; i < bytes.length; i++) c = table[(c ^ bytes[i]) & 255] ^ (c >>> 8); return (c ^ 0xffffffff) >>> 0; };
	function zip(files) {
		var parts = [], list = [], at = 0;
		var record = fields => { var out = new DataView(new ArrayBuffer(fields.reduce((n, f) => n + f[0], 0))), p = 0; fields.forEach(f => { f[0] === 4 ? out.setUint32(p, f[1], true) : out.setUint16(p, f[1], true); p += f[0]; }); return new Uint8Array(out.buffer); };
		files.forEach(file => {
			var name = encoder.encode(file.path), size = file.bytes.length, both = [[2, 0x0800], [2, 0], [2, 0], [2, 0x21], [4, crc(file.bytes)], [4, size], [4, size], [2, name.length], [2, 0]];
			var script = file.bytes[0] === 35 && file.bytes[1] === 33; /* #! */
			parts.push(record([[4, 0x04034b50], [2, 20]].concat(both)), name, file.bytes);
			list.push(record([[4, 0x02014b50], [2, 0x0314], [2, 20]].concat(both, [[2, 0], [2, 0], [2, 0], [4, ((script ? 0o100755 : 0o100644) << 16) >>> 0], [4, at]])), name);
			at += 30 + name.length + size;
		});
		var size = list.reduce((n, p) => n + p.length, 0);
		return new File(parts.concat(list, [record([[4, 0x06054b50], [2, 0], [2, 0], [2, files.length], [2, files.length], [4, size], [4, at], [2, 0]])]), 'files.zip', { type: 'application/zip' });
	}

	/* Everything below a dropped folder. */
	function walk(entry, before) {
		if (entry.isFile) return new Promise((yes, no) => entry.file(f => yes([{ path: before + f.name, file: f }]), no));
		var reader = entry.createReader(), found = [];
		return new Promise((yes, no) => {
			var more = () => reader.readEntries(some => { if (!some.length) return yes(found); found = found.concat(some); more(); }, no);
			more();
		}).then(entries => Promise.all(entries.map(e => walk(e, before + entry.name + '/')))).then(lists => lists.flat());
	}

	/* An element with its attributes and children. A text child is only ever text. */
	function make(tag, attributes, ...children) {
		var e = document.createElement(tag);
		Object.entries(attributes || {}).forEach(([k, v]) => { if (typeof v === 'function') e.addEventListener(k, v); else if (v === true) e.setAttribute(k, ''); else if (v !== false && v != null) e.setAttribute(k, v); });
		e.append(...children.flat(Infinity).filter(c => c != null && c !== false));
		return e;
	}
	var icon = name => make('i', { class: 'fa fa-' + name + ' fa-fw', 'aria-hidden': 'true' });
	var count = (n, word) => n + ' ' + word + (n === 1 ? '' : 's');
	var bytes = n => n < 1000 ? count(n, 'byte') : n < 1e6 ? Math.round(n / 100) / 10 + ' KB' : Math.round(n / 1e5) / 10 + ' MB';

	/* Says something for a moment, also to a screen reader. */
	var live, quiet;
	function say(text) {
		live = live || document.querySelector('.qm').appendChild(make('p', { class: 'qm-live', role: 'status' }));
		live.textContent = text;
		clearTimeout(quiet);
		quiet = setTimeout(() => { live.textContent = ''; }, 6000);
	}
	var problem = text => make('div', { 'data-slot': 'callout', 'data-tone': 'error', role: 'alert' }, text);

	/* ---- Dialogs ---- */
	function show(dialog) {
		if (!dialog.open) dialog.showModal();
		dialog.scrollTop = 0;
		var first = dialog.querySelector('[autofocus], input:not([type=hidden]):not([type=checkbox]), textarea, select');
		if (first) first.focus();
	}
	/* Kanboard's own keys wait while a dialog is open. It would take Escape away from the dialog too. */
	document.addEventListener('keydown', e => { if (document.querySelector('.qm dialog[open]')) e.stopPropagation(); });
	/* One that is made here and gone when it closes. work gets the form and may refuse by throwing. */
	function ask(title, body, action, work, extra) {
		var said = make('div'), id = 'qm-ask-title';
		var form = make('form', { submit: e => { e.preventDefault(); said.replaceChildren(); Promise.resolve().then(() => work(form)).then(() => dialog.close()).catch(error => said.replaceChildren(problem(error.message))); } },
			body, said, make('div', { 'data-slot': 'toolbar' }, action && make('button', { type: 'submit', class: 'btn btn-primary' }, action), extra, make('button', { type: 'button', class: 'btn', click: () => dialog.close() }, action ? 'Cancel' : 'Done')));
		var dialog = make('dialog', { class: 'qm-dialog', 'aria-labelledby': id, close: () => dialog.remove() },
			make('div', { class: 'qm-row' }, make('h3', { id: id }, title), make('button', { type: 'button', class: 'btn qm-text', 'aria-label': 'Close', click: () => dialog.close() }, icon('times'))), form);
		document.querySelector('.qm').append(dialog);
		show(dialog);
		return dialog;
	}

	/* The part of another page that can stand alone. When it is not there (signed out, say), the browser goes to that page. */
	function part(url, selector) {
		return fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' }).then(r => r.ok ? r.text() : '').then(html => {
			var found = new DOMParser().parseFromString(html, 'text/html').querySelector(selector);
			if (!found) throw new Error('That did not load.');
			return document.adoptNode(found);
		});
	}
	function view(url, dialog) {
		return part(url, '[data-qm-part]').then(found => {
			dialog = dialog && dialog.isConnected ? dialog : ask('', [], '', () => {});
			dialog.classList.add('is-wide');
			dialog.querySelector('h3').textContent = found.dataset.title;
			while (dialog.children.length > 1) dialog.lastChild.remove();
			found.className = '';
			dialog.append(found);
			ready(found);
			dialog.scrollTop = 0;
		}).catch(() => { location.href = url; });
	}
	document.addEventListener('click', e => {
		var a = e.target.closest && e.target.closest('.qm a[data-qm-open], .qm a[data-qm-close], .qm a[data-qm-view], .qm a[data-qm-pick]');
		if (!a || e.button || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
		var around = a.closest('dialog');
		if (a.hasAttribute('data-qm-close') && !(around && around.open)) return;
		e.preventDefault();
		if (a.hasAttribute('data-qm-open')) show(document.getElementById(a.hash.slice(1)));
		else if (a.hasAttribute('data-qm-close')) around.close();
		else if (a.hasAttribute('data-qm-view')) view(a.href, a.closest('dialog.is-wide'));
		else a.closest('[data-qm-drop]').querySelector('[data-qm-input=' + a.dataset.qmPick + ']').click();
	});

	/* ---- Files from this computer ---- */
	var over = e => e.dataTransfer && Array.from(e.dataTransfer.types || []).includes('Files');
	function dropped(transfer) {
		var entries = Array.from(transfer.items || []).map(i => i.webkitGetAsEntry && i.webkitGetAsEntry()).filter(Boolean);
		return (entries.length ? Promise.all(entries.map(x => walk(x, ''))).then(l => l.flat()) : Promise.resolve(Array.from(transfer.files, f => ({ path: f.name, file: f })))).then(files => files.filter(f => !LITTER.test(f.path)));
	}
	var chosen = input => Array.from(input.files, f => ({ path: f.webkitRelativePath || f.name, file: f })).filter(f => !LITTER.test(f.path));
	var read = files => Promise.all(files.map(f => f.file.arrayBuffer().then(b => ({ path: f.path, bytes: new Uint8Array(b) }))));
	/* The text of a file, or null when it is not one. */
	function text(bytes) { try { var t = new TextDecoder('utf-8', { fatal: true, ignoreBOM: true }).decode(bytes); return t.includes('\0') ? null : t; } catch (e) { return null; } }
	var isZip = files => files.length === 1 && /\.zip$/i.test(files[0].path);
	function hand(input, file) { var list = new DataTransfer(); list.items.add(file); input.files = list.files; }
	/* Lets files be dropped on a box. */
	function target(box, take) {
		var depth = 0;
		box.addEventListener('dragover', e => { if (over(e)) e.preventDefault(); });
		box.addEventListener('dragenter', e => { if (over(e)) { e.preventDefault(); depth++; box.classList.add('qm-over'); } });
		box.addEventListener('dragleave', () => { if (--depth < 1) { depth = 0; box.classList.remove('qm-over'); } });
		box.addEventListener('drop', e => { e.preventDefault(); depth = 0; box.classList.remove('qm-over'); take(dropped(e.dataTransfer)); });
	}

	/* An upload form: everything goes into its one zip. */
	function upload(box) {
		var form = box.closest('form'), archive = box.querySelector('input[name=archive]'), files = all('input[name="files[]"]', box), said = box.querySelector('[data-qm-chosen]');
		var tell = names => { said.textContent = names.length ? names.length + ': ' + names.slice(0, 12).join(', ') + (names.length > 12 ? ' …' : '') : ''; };
		var put = file => { hand(archive, file); files.forEach(f => { f.value = ''; }); form.dispatchEvent(new Event('input')); };
		var take = coming => Promise.resolve(coming).then(found => isZip(found) ? (put(found[0].file), tell([found[0].path])) : read(found).then(list => { if (list.length) put(zip(list)); tell(list.map(f => f.path)); })).catch(error => { said.textContent = error.message; });
		target(box, take);
		files.forEach(input => input.addEventListener('change', () => { if (input.files.length) take(chosen(input)); }));
		archive.addEventListener('change', () => tell(Array.from(archive.files, f => f.name)));
	}

	/* The library: dropped files are looked at first, and nothing leaves the browser before "Add as draft". */
	function library(box) {
		var panel = document.querySelector('[data-qm-preview]'), form = panel.querySelector('form'), list = panel.querySelector('[data-qm-found]'), most = Number(box.dataset.qmMost);
		var slug = name => name.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 48).replace(/-+$/, '');
		function row(f) {
			var body = make('pre'), t = null;
			return make('details', { toggle: () => { if (t === null) { t = text(f.bytes); body.textContent = t === null ? 'This file is not text (' + bytes(f.bytes.length) + ').' : t; } } }, make('summary', {}, icon('file-text-o'), ' ' + f.path), body);
		}
		function open(files) {
			var top = files[0].path.split('/'), said = '';
			var name = slug(top.length > 1 && !['skills', 'hooks', 'agents', 'commands'].includes(top[0]) ? top[0] : files[0].path.split('/').pop().replace(/\.[^.]*$/, ''));
			if (files.length === 1 && /\.md$/i.test(files[0].path) && !/(^|\/)SKILL\.md$/.test(files[0].path)) { said = 'One Markdown file becomes one skill.'; files = [{ path: 'SKILL.md', bytes: files[0].bytes }]; }
			var skills = files.filter(f => /(^|\/)SKILL\.md$/.test(f.path)), size = files.reduce((n, f) => n + f.bytes.length, 0);
			if (name === 'skill') name = '';
			if (skills.length === 1) { var front = /^\ufeff?\s*---[ \t]*\r?\n[\s\S]*?^name:[ \t]*["']?([a-z0-9-]+)/m.exec(text(skills[0].bytes) || ''); if (front) name = slug(front[1]); }
			if (size > most) throw new Error('That is ' + bytes(size) + ', and this server takes ' + bytes(most) + '.');
			begin(count(skills.length, 'skill') + ' · ' + count(files.length, 'file'), name, zip(files), [said && make('p', {}, said), !skills.length && make('p', { class: 'qm-bad' }, 'There is no SKILL.md in these files, so they cannot be a package yet.'), files.slice(0, 60).map(row), files.length > 60 && make('p', { class: 'qm-muted' }, 'And ' + (files.length - 60) + ' more.')]);
		}
		function begin(title, name, archive, body) {
			panel.querySelector('[data-qm-counts]').textContent = title;
			hand(form.elements.archive, archive);
			form.elements.name.value = name;
			list.replaceChildren(...body.flat().filter(Boolean));
			panel.hidden = false;
			form.dispatchEvent(new Event('input'));
			panel.focus();
			panel.scrollIntoView({ block: 'nearest' });
		}
		function take(coming) {
			all('[role=alert]', box).forEach(e => e.remove());
			Promise.resolve(coming).then(files => {
				if (!files.length) throw new Error('There are no files in it.');
				if (!isZip(files)) return read(files).then(open);
				if (files[0].file.size > most) throw new Error('That is ' + bytes(files[0].file.size) + ', and this server takes ' + bytes(most) + '.');
				begin('1 zip file', slug(files[0].path.replace(/\.zip$/i, '')), files[0].file, [make('p', {}, files[0].path + ' · ' + bytes(files[0].file.size) + '. You see its files after it is added as a draft.')]);
			}).catch(error => { panel.hidden = true; box.append(problem(error.message)); });
		}
		target(box, take);
		all('[data-qm-input]', box).forEach(input => input.addEventListener('change', () => { if (input.files.length) take(chosen(input)); input.value = ''; }));
		panel.querySelector('[data-qm-cancel]').addEventListener('click', () => { panel.hidden = true; form.reset(); form.dispatchEvent(new Event('qm-saved')); box.querySelector('[data-qm-pick]').focus(); });
	}

	/* Finds packages while typing. Enter also looks inside the files, on the server. */
	function filter(form) {
		if (form.getAttribute('data-qm-filter') === 'part') { form.elements.owner.addEventListener('change', () => form.requestSubmit()); return; }
		var rows = all('[data-qm-package]'), none = document.querySelector('[data-qm-none]');
		var update = () => {
			var words = form.elements.search.value.toLowerCase().trim(), owner = form.elements.owner.value, left = 0;
			rows.forEach(r => { r.hidden = Boolean(owner && r.dataset.owner !== owner) || !(r.querySelector('.qm-title').textContent + ' ' + r.dataset.words).toLowerCase().includes(words); if (!r.hidden) left++; });
			none.hidden = left > 0;
		};
		form.addEventListener('input', update);
		update();
	}

	/* ---- Before typed text is lost: each entry says whether it has some. Saving is not leaving. ---- */
	var unsaved = [], leaving = false;
	addEventListener('beforeunload', e => { if (!leaving && unsaved.some(has => has())) { e.preventDefault(); e.returnValue = ''; } });
	addEventListener('pageshow', () => { leaving = false; });
	function guard(form) {
		var dirty = form.hasAttribute('data-qm-dirty');
		var mine = () => dirty;
		unsaved.push(mine);
		form.addEventListener('input', () => { dirty = true; });
		form.addEventListener('qm-saved', () => { dirty = false; });
		form.addEventListener('submit', () => { leaving = !unsaved.some(has => has !== mine && has()); });
		form.addEventListener('keydown', e => { if ((e.ctrlKey || e.metaKey) && e.key === 's') { e.preventDefault(); form.requestSubmit(); } });
	}

	/* What was opened stays open when the same page comes back after a change. */
	function keep(details) {
		var key = 'qm-open:' + details.dataset.qmKeep;
		try { if (sessionStorage.getItem(key)) details.open = true; } catch (e) { return; }
		details.addEventListener('toggle', () => { try { details.open ? sessionStorage.setItem(key, '1') : sessionStorage.removeItem(key); } catch (e) { /* a full or closed store is no harm */ } });
	}

	/* Makes a page, or a part that came later, work. */
	function ready(root) {
		all('[data-qm-js]', root).forEach(e => { e.hidden = false; });
		all('[data-qm-plain]', root).forEach(e => { e.hidden = true; });
		all('form[data-qm-now]', root).forEach(form => form.addEventListener('change', () => form.requestSubmit()));
		all('form[data-qm-reload]', root).forEach(form => form.addEventListener('change', () => {
			var url = form.action.split('?')[0] + '?' + new URLSearchParams(new FormData(form)), dialog = form.closest('dialog');
			dialog ? view(url, dialog) : form.requestSubmit();
		}));
		all('details[data-qm-load]', root).forEach(details => details.addEventListener('toggle', () => {
			var url = details.dataset.qmLoad, body = details.lastElementChild;
			if (!details.open || !url) return;
			details.dataset.qmLoad = '';
			part(url, '[data-qm-files]').then(found => { body.replaceChildren(found); ready(found); }).catch(() => { details.dataset.qmLoad = url; });
		}));
		all('form[data-qm-ask]', root).forEach(guard);
		all('details[data-qm-keep]', root).forEach(keep);
	}

	/* An address can name a dialog. The browser does not load the page again when it is on it already. */
	function named() {
		var id = location.hash.slice(1), dialog = id && all('.qm dialog.qm-dialog[id]').find(d => d.id === id);
		if (dialog) { history.replaceState(null, '', location.pathname + location.search); show(dialog); }
	}

	function start() {
		var page = document.querySelector('.qm[data-qm-page]');
		if (!page) return;
		ready(page);
		all('[data-qm-drop=form]').forEach(upload);
		all('[data-qm-drop=new]').forEach(library);
		all('form[data-qm-filter]').forEach(filter);
		named();
		addEventListener('hashchange', named);
	}
	document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', start) : start();

	return { all, make, icon, count, bytes, say, problem, ask, part, view, ready, target, dropped, read, text, over, unsaved, leave: () => { leaving = true; } };
})();
