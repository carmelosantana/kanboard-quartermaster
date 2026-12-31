/* The file editor of a package: every change stays in a draft here until one save sends all of it. Without this file the
 * same form saves one file at a time. */
(function () {
	'use strict';
	var Q = Quartermaster, D = QuartermasterDraft, make = Q.make;

	function editor(host) {
		var tree = host.querySelector('[data-qm-tree]'), pane = host.querySelector('[data-qm-pane]'), form = host.querySelector('[data-qm-form]');
		if (!form) return;
		var name = host.querySelector('[data-qm-name]'), area = form.elements.text, may = form.elements.executable, note = form.elements.note, save = form.querySelector('[data-qm=save]'), label = save.textContent;
		var button = what => host.querySelector('[data-qm-do=' + what + ']');
		var d = D.start(Number(host.dataset.base), JSON.parse(host.dataset.files).map(f => ({ path: f[0], executable: f[1], size: f[2], sha256: f[3] })));
		var active = form.elements.path.value, texts = new Map(), closed = new Set(), asked = 0, sent = false;
		var notice = make('div', { class: 'qm-gap' }), empty = make('div', { 'data-slot': 'empty' });
		host.before(notice);
		Q.all('[data-qm-bytes]', form).forEach(e => { if (e !== save) e.remove(); });
		area.before(empty);
		if (!area.disabled) texts.set(d.number + ':' + active, area.value);
		area.disabled = false;

		var url = (base, query) => base + '&' + new URLSearchParams(query);
		var json = address => fetch(address, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' }).then(r => { if (!r.ok) throw new Error('The board did not answer. Try again.'); return r.json(); });
		/* The text of a file in a version, as a text area holds it, or null when it is not text. */
		function text(number, path) {
			var key = number + ':' + path;
			return texts.has(key) ? Promise.resolve(texts.get(key)) : json(url(host.dataset.read, { path: path, version: number })).then(f => { var t = f.text === null ? null : f.text.replace(/\r\n?/g, '\n'); texts.set(key, t); return t; });
		}
		var file = path => d.files.find(f => f.path === path);
		var tell = error => { notice.replaceChildren(Q.problem(error.message)); notice.scrollIntoView({ block: 'nearest' }); };
		var tried = work => { try { notice.replaceChildren(); return work(); } catch (error) { tell(error); } };

		/* ---- What is shown ---- */
		function draw() {
			var changed = new Set(D.changes(d).map(c => c.path)), root = {};
			d.files.forEach(f => { var at = root, parts = f.path.split('/'), last = parts.pop(); parts.forEach(p => { at = at[p + '/'] = at[p + '/'] || {}; }); at[last] = f; });
			var nodes = (level, before) => Object.keys(level).map(key => {
				var path = before + key.replace(/\/$/, '');
				if (!key.endsWith('/')) return make('button', { type: 'button', class: 'qm-file', draggable: 'true', 'data-path': path, 'aria-current': path === active ? 'true' : null }, Q.icon(level[key].executable ? 'terminal' : 'file-text-o'), make('span', {}, key), changed.has(path) && make('span', { class: 'qm-dot', role: 'img', 'aria-label': 'Changed' }, '●'));
				return make('details', { open: !closed.has(path), toggle: e => { e.target.open ? closed.delete(path) : closed.add(path); } }, make('summary', { draggable: 'true', 'data-path': path, 'data-folder': path }, Q.icon('folder-open-o'), ' ' + key.slice(0, -1)), make('div', {}, nodes(level[key], path + '/')));
			});
			var focus = tree.contains(document.activeElement) && document.activeElement.dataset.path;
			tree.replaceChildren(make('div', { class: 'qm-meta qm-root', 'data-folder': '' }, Q.icon('cube'), ' Package root'), ...nodes(root, ''));
			if (focus) Q.all('.qm-file', tree).filter(e => e.dataset.path === focus).forEach(e => e.focus());
			numbers();
		}
		function numbers() {
			var n = D.changes(d).length;
			button('changes').textContent = Q.count(n, 'change');
			button('changes').disabled = n === 0;
			button('undo').hidden = !d.gone.length;
			button('folders').hidden = !D.folders(d).length;
		}
		function none(...children) { empty.replaceChildren(...children); empty.hidden = !children.length; area.hidden = children.length > 0; }

		/* Opens a file. The draft has every change already, so nothing is lost on the way. */
		function open(path, focus) {
			var f = file(path) || d.files[0], mine = ++asked;
			active = f ? f.path : '';
			draw();
			name.textContent = active;
			Q.all('[data-qm-do=rename], [data-qm-do=move], [data-qm-do=delete]', host).concat(may).forEach(e => { e.disabled = !f; });
			if (!f) return none(Q.icon('file-o'), make('h3', {}, 'No files'), make('p', {}, 'Add a SKILL.md to get started.'));
			may.checked = f.executable;
			area.setAttribute('aria-label', 'Edit ' + f.path);
			var put = t => {
				if (mine !== asked) return;
				area.readOnly = false;
				if (t === null) return none(make('p', {}, 'This file is not text.'), f.from !== null && !D.written(f) && make('p', {}, make('a', { class: 'btn', href: url(host.dataset.download, { path: f.from, version: d.number }) }, 'Download')));
				none();
				area.value = t;
				if (focus) area.focus();
			};
			if (f.text !== undefined) put(f.text.replace(/\r\n?/g, '\n'));
			else if (f.content_base64 !== undefined) put(null);
			else if (texts.has(d.number + ':' + f.from)) put(texts.get(d.number + ':' + f.from));
			else { area.readOnly = true; none(); area.value = ''; text(d.number, f.from).then(put).catch(tell); }
		}
		function done(message, path) { open(path === undefined ? active : path); Q.say(message); }

		/* ---- Files ---- */
		var field = (words, attributes) => make('label', {}, words, make('input', Object.assign({ type: 'text', name: 'path', maxlength: '200' }, attributes)));
		var dirname = path => path.split('/').slice(0, -1).join('/'), basename = path => path.split('/').pop();
		var acts = {
			add: () => Q.ask('Add file', field('Path from package root', { required: true, value: (active && dirname(active) || host.dataset.folder) + '/', placeholder: host.dataset.folder + '/notes.md' }), 'Add file', f => { var path = f.elements.path.value.trim(); D.add(d, path, { text: '' }); done('File added.', path); }),
			rename: () => Q.ask('Rename ' + basename(active), field('File name', { required: true, value: basename(active) }), 'Rename', f => {
				var to = f.elements.path.value.trim();
				if (to.includes('/')) throw new Error('Choose a file name without a slash. Use Move for another folder.');
				to = [dirname(active), to].filter(Boolean).join('/');
				D.move(d, active, to);
				done('Renamed to ' + basename(to) + '.', to);
			}),
			move: () => Q.ask('Move ' + basename(active), [field('Destination folder', { value: dirname(active), list: 'qm-folders', placeholder: 'Package root' }), make('datalist', { id: 'qm-folders' }, D.folders(d).map(f => make('option', { value: f }))), make('p', { class: 'qm-muted' }, 'Leave it empty for the root, or type a new folder.')], 'Move', f => {
				var to = [f.elements.path.value.trim().replace(/^\/+|\/+$/g, ''), basename(active)].filter(Boolean).join('/');
				D.move(d, active, to);
				done('Moved to ' + to + '.', to);
			}),
			delete: () => { D.remove(d, active); done('Deleted. Undo is there until you save.', ''); button('undo').focus(); },
			undo: () => { var path = D.undo(d); done('Restored.', path === null ? undefined : path); },
			folders: () => {
				var list = D.folders(d), to = field('New path from package root', { required: true, value: list[0] }), from = make('select', { name: 'from', change: () => { to.querySelector('input').value = from.value; } }, list.map(f => make('option', { value: f }, f)));
				var dialog = Q.ask('Manage folders', [make('label', {}, 'Folder', from), to, make('p', { class: 'qm-muted' }, 'Moving or renaming this folder also moves everything in it.')], 'Move folder', f => {
					var path = f.elements.path.value.trim().replace(/\/+$/, '');
					D.move(d, from.value, path);
					done('Moved to ' + path + '.', active.startsWith(from.value + '/') ? path + active.slice(from.value.length) : active);
				}, make('button', { type: 'button', class: 'btn', click: () => { D.remove(d, from.value); dialog.close(); done('Deleted. Undo is there until you save.'); } }, 'Delete folder'));
			},
			changes: () => preview().then(body => Q.ask('Unsaved changes', body, '', () => {}).classList.add('is-wide')).catch(tell),
		};
		host.addEventListener('click', e => {
			var what = e.target.closest('[data-qm-do]'), item = e.target.closest('.qm-file'), adding = e.target.closest('.qm-add');
			if (adding && !e.ctrlKey && !e.metaKey && !e.shiftKey) { e.preventDefault(); tried(acts.add); }
			else if (what) tried(acts[what.dataset.qmDo]);
			else if (item) open(item.dataset.path, true);
		});
		area.addEventListener('input', () => { var f = file(active); if (f) { D.edit(d, active, area.value, texts.get(d.number + ':' + f.from)); mark(); } });
		may.addEventListener('change', () => { D.run(d, active, may.checked); draw(); });
		/* Typing redraws only when the mark of the file has to change. */
		function mark() {
			var item = Q.all('.qm-file', tree).find(e => e.dataset.path === active), is = D.changes(d).some(c => c.path === active);
			item && Boolean(item.querySelector('.qm-dot')) !== is ? draw() : numbers();
		}

		/* Files dragged between folders, and files dropped from the computer. */
		var drag = '', zone = e => e.target.closest('[data-folder]') || (e.target.closest('.qm-file') && { dataset: { folder: dirname(e.target.closest('.qm-file').dataset.path) }, classList: e.target.closest('.qm-file').classList }) || { dataset: { folder: '' }, classList: tree.classList };
		var unmark = () => { tree.classList.remove('qm-over'); Q.all('.qm-over', tree).forEach(e => e.classList.remove('qm-over')); };
		tree.addEventListener('dragstart', e => { var item = e.target.closest('[data-path]'); if (item) { drag = item.dataset.path; e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', drag); } });
		tree.addEventListener('dragend', () => { drag = ''; unmark(); });
		tree.addEventListener('dragleave', unmark);
		tree.addEventListener('dragover', e => { if (drag || Q.over(e)) { e.preventDefault(); unmark(); zone(e).classList.add('qm-over'); } });
		tree.addEventListener('drop', e => {
			if (!drag && !Q.over(e)) return;
			e.preventDefault();
			unmark();
			var folder = zone(e).dataset.folder, from = drag, to = [folder, basename(from)].filter(Boolean).join('/');
			drag = '';
			if (!from) return Q.dropped(e.dataTransfer).then(Q.read).then(files => bring(files, folder)).catch(tell);
			if (from !== to) tried(() => { D.move(d, from, to); done('Moved to ' + to + '.', active === from || active.startsWith(from + '/') ? to + active.slice(from.length) : active); });
		});
		function bring(files, folder) {
			if (files.length === 1 && /\.zip$/i.test(files[0].path)) throw new Error('Use Upload for a zip file.');
			if (!files.length) return;
			if (files.reduce((n, f) => n + f.bytes.length, 0) * 1.4 > Number(host.dataset.most)) throw new Error('That is too much for one save. Use Upload.');
			var paths = D.place(files.map(f => f.path), folder), trial = structuredClone(d);
			files.forEach((f, i) => { var t = Q.text(f.bytes); D.put(trial, paths[i], t !== null ? { text: t } : { content_base64: btoa(Array.from(f.bytes, b => String.fromCharCode(b)).join('')) }); });
			d = trial;
			done(Q.count(files.length, 'file') + ' added to the draft.', paths[0]);
		}

		/* ---- Saving ---- */
		function send(address) {
			var body = new FormData();
			Object.entries({ csrf_token: form.elements.csrf_token.value, package_id: host.dataset.id, base: d.number, note: note.value, changes: JSON.stringify(D.payload(d)) }).forEach(([k, v]) => body.append(k, v));
			return fetch(address, { method: 'POST', body: body, headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' }).catch(() => { throw new Error('The board did not answer. Nothing was saved, and your text is still here.'); }).then(r => r.json().catch(() => { throw new Error('Kanboard did not take it (' + r.status + '). You may be signed out, or it is too large for this server. Nothing was saved, and your text is still here.'); }));
		}
		function preview() {
			return send(host.dataset.preview).then(got => {
				if (got.problem) throw new Error(got.problem);
				var body = make('div'); /* made by the server from a template, with every text escaped */
				body.append(...new DOMParser().parseFromString(got.html, 'text/html').body.childNodes);
				Q.ready(body);
				return body;
			});
		}
		form.addEventListener('submit', e => {
			e.preventDefault();
			notice.replaceChildren();
			if (!D.changes(d).length) return Q.say('Nothing is different from v' + d.number + '.');
			save.disabled = true;
			save.textContent = 'Saving…';
			send(host.dataset.save).then(got => {
				if (got.stale) return conflict(got.stale);
				if (got.problem) throw new Error(got.problem);
				sent = true;
				Q.leave();
				location.assign(got.to + (got.to.includes('action=package') && active ? '&path=' + encodeURIComponent(active) : ''));
			}).catch(tell).finally(() => { if (!sent) { save.disabled = false; save.textContent = label; } });
		});
		form.addEventListener('keydown', e => { if ((e.ctrlKey || e.metaKey) && e.key === 's') { e.preventDefault(); form.requestSubmit(); } });
		Q.unsaved.push(() => !sent && D.changes(d).length > 0);

		/* ---- Someone saved first ---- */
		function conflict(stale) {
			var theirs = make('div'), mine = make('div');
			var panel = make('div', { 'data-slot': 'callout', 'data-tone': 'warning', role: 'alert', tabindex: '-1', class: 'qm-conflict' },
				make('h3', {}, stale.by + ' saved v' + stale.newest + ' first. Your text is still here.'), make('p', {}, 'Changes in separate files go together. You choose what to keep where edits overlap.'),
				make('h4', {}, 'Their changes since v' + stale.base), theirs, make('h4', {}, 'Your changes'), mine, make('div', {}, make('button', { type: 'button', class: 'btn btn-primary', click: () => resolve(stale).catch(tell) }, 'Resolve changes')));
			notice.replaceChildren(panel);
			panel.focus();
			Q.part(url(host.dataset.compare, { from: stale.base, to: stale.newest }), '[data-qm-files]').then(found => { theirs.append(found); Q.ready(found); }).catch(() => theirs.append('They did not load.'));
			preview().then(found => mine.append(found)).catch(error => mine.append(error.message));
		}
		function resolve(stale) {
			return json(url(host.dataset.read, { version: stale.newest })).then(newest => {
				var met = D.rebase(d, newest.number, newest.files);
				var finish = next => { d = next; notice.replaceChildren(); done('Combined. Review and save when ready.', file(active) ? active : ''); area.focus(); };
				if (!met.overlaps.length) return finish(D.settle(met, []));
				return Promise.all(met.overlaps.map(o => Promise.all([
					!o.mine || o.mine.content_base64 !== undefined ? null : o.mine.text !== undefined ? o.mine.text : text(o.mine.was.version, o.mine.was.path),
					o.theirs ? text(newest.number, o.theirs.path) : null,
				]))).then(both => {
					var rows = met.overlaps.map((o, i) => {
						var [ours, other] = both[i], words = (f, t) => f ? t === null ? 'This file is not text.' : t : 'Deleted';
						var area = o.mine && ours !== null ? make('textarea', { rows: '8', spellcheck: 'false' }) : null;
						if (area) area.value = ours;
						/* What only moved and is not text has nothing here to keep: theirs is taken, and it can be moved again. */
						var kept = !o.mine || area || o.mine.content_base64 !== undefined;
						var pick = make('select', {}, kept && make('option', { value: 'mine' }, o.mine ? area ? 'My edited copy' : 'My copy' : 'My deletion'), make('option', { value: 'theirs' }, o.theirs ? 'Their copy' : 'Their deletion'));
						return { pick: pick, area: area, o: o, box: make('div', { class: 'qm-overlap' }, make('h4', {}, o.path), make('p', { class: 'qm-meta' }, 'Their v' + newest.number), make('pre', {}, words(o.theirs, other)), area ? make('label', {}, 'Your copy. Edit it to combine both', area) : [make('p', { class: 'qm-meta' }, 'Yours'), make('pre', {}, words(o.mine, ours))], make('label', {}, 'Use', pick)) };
					});
					Q.ask('Resolve changes', [make('p', {}, 'Separate files are combined. Check each overlap before you save.'), rows.map(r => r.box)], 'Continue editing', () => finish(D.settle(met, rows.map(r => r.pick.value === 'theirs' ? 'theirs' : r.area ? { text: r.area.value } : 'mine')))).classList.add('is-wide');
				});
			});
		}

		open(active);
	}
	var start = () => Q.all('[data-qm-editor]').forEach(editor);
	document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', start) : start();
})();
