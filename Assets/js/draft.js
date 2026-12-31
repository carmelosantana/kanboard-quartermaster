/* The editor's draft: what a person changed in the files of one version, what is sent for it, and how it goes together with
 * a version someone else saved first. Only data goes in and out here, so it is tested without a browser. */
(function (root, make) {
	'use strict';
	if (typeof module === 'object' && module.exports) module.exports = make(); else root.QuartermasterDraft = make();
})(typeof self === 'object' ? self : this, function () {
	'use strict';
	var by = files => new Map(files.map(f => [f.path, f]));
	var order = (a, b) => a.path < b.path ? -1 : a.path > b.path ? 1 : 0;
	var same = (a, b) => Boolean(a && b) && a.sha256 === b.sha256 && a.executable === b.executable;
	var written = f => f.text !== undefined || f.content_base64 !== undefined;
	/* Two names that are one file on some computers. */
	var fold = path => path.normalize('NFC').toLowerCase().normalize('NFC');
	var script = c => c.text !== undefined ? c.text.startsWith('#!') : (c.content_base64 || '').startsWith('IyE');

	/* The server has the last word on names. This says it before anything is sent. */
	function check(path) {
		var parts = path.split('/');
		if (!path || path.length > 200 || /[\x00-\x1f\x7f\\:*?"<>|]/.test(path) || parts.some(p => !p || /[. ]$/.test(p) || p.toLowerCase() === '.git')) throw new Error('This file name cannot be used: ' + (path || '(empty)'));
	}

	/* Refuses two files with one name, and a file with the name of a folder. */
	function fits(files) {
		var seen = new Map(files.map(f => [fold(f.path), f.path]));
		if (seen.size < files.length) { var twice = files.find((f, i) => files.some((g, j) => j < i && fold(g.path) === fold(f.path))); throw new Error('There is already a file with this name: ' + twice.path); }
		files.forEach(f => {
			var parts = fold(f.path).split('/');
			for (var n = 1; n < parts.length; n++) if (seen.has(parts.slice(0, n).join('/'))) throw new Error('This is a file, so it cannot be a folder too: ' + seen.get(parts.slice(0, n).join('/')));
		});
	}

	/* A new file where the version has one is a change of that one. */
	function set(d, files) {
		fits(files);
		var used = new Set(files.map(f => f.from)), old = by(d.base);
		files.forEach(f => { if (f.from === null && old.has(f.path) && !used.has(f.path)) f.from = f.path; });
		d.files = files.sort(order);
	}

	function start(number, files) {
		return {number: number, base: files.slice().sort(order), files: files.map(f => ({path: f.path, from: f.path, executable: f.executable})).sort(order), gone: []};
	}

	/* The files a path stands for: one, or all in a folder. */
	function within(d, path) {
		var found = d.files.filter(f => f.path === path);
		if (!found.length) found = d.files.filter(f => f.path.startsWith(path + '/'));
		if (!path || !found.length) throw new Error('There is no such file: ' + path);
		return found;
	}
	var one = (d, path) => { var f = d.files.find(x => x.path === path); if (!f) throw new Error('There is no such file: ' + path); return f; };

	function write(f, contents) {
		delete f.text;
		delete f.content_base64;
		if (contents.text !== undefined) f.text = contents.text; else if (contents.content_base64 !== undefined) f.content_base64 = contents.content_base64;
	}

	function add(d, path, contents) {
		check(path);
		if (d.files.some(f => fold(f.path).startsWith(fold(path) + '/'))) throw new Error('There is a folder with this name: ' + path);
		var f = {path: path, from: null, executable: contents.executable == null ? script(contents) : contents.executable};
		write(f, contents);
		set(d, d.files.map(x => Object.assign({}, x)).concat(f));
	}

	/* A file from a computer, exactly as it is there. */
	function put(d, path, contents) {
		var f = d.files.find(x => x.path === path);
		if (!f) return add(d, path, contents);
		write(f, contents);
		f.whole = true;
		if (contents.executable != null) f.executable = contents.executable;
	}

	/* original is the text of the version, so that typing it again is no change. */
	function edit(d, path, text, original) {
		var f = one(d, path);
		write(f, f.from !== null && !f.whole && text === original ? {} : {text: text});
	}

	function run(d, path, executable) { one(d, path).executable = executable; }

	function move(d, from, to) {
		check(to);
		var moved = new Set(within(d, from));
		if (to.startsWith(from + '/')) throw new Error('A folder cannot go into itself.');
		set(d, d.files.map(f => Object.assign({}, f, moved.has(f) ? {path: to + f.path.slice(from.length)} : {})));
	}

	function remove(d, path) {
		var found = new Set(within(d, path));
		d.gone.push(Array.from(found));
		d.files = d.files.filter(f => !found.has(f));
	}

	/* Brings the last deleted ones back. Answers the first of them, or null. */
	function undo(d) {
		var last = d.gone[d.gone.length - 1];
		if (!last) return null;
		set(d, d.files.concat(last));
		d.gone.pop();
		return last.slice().sort(order)[0].path;
	}

	/* What is different from the version it began with. */
	function changes(d) {
		var old = by(d.base), used = new Set(d.files.map(f => f.from)), names = new Set(d.files.map(f => f.path));
		return d.files.map(f => {
			var o = old.get(f.from);
			return {path: f.path, from: f.from, kind: !o ? 'added' : f.path !== f.from ? 'moved' : written(f) || f.executable !== o.executable ? 'changed' : ''};
		}).filter(c => c.kind).concat(d.base.filter(f => !used.has(f.path) && !names.has(f.path)).map(f => ({path: f.path, from: f.path, kind: 'gone'}))).sort(order);
	}

	/* The same for the server. What is only moved is named and not sent. */
	function payload(d) {
		var names = new Set(d.files.map(f => f.path)), done = new Map(changes(d).map(c => [c.path, c]));
		return {
			files: d.files.filter(f => done.has(f.path)).map(f => Object.assign({path: f.path, executable: f.executable}, f.from === null || f.whole ? {} : {from: f.from}, f.text !== undefined ? {content: f.text} : {}, f.content_base64 !== undefined ? {content_base64: f.content_base64} : {})),
			leave_out: d.base.filter(f => !names.has(f.path)).map(f => f.path),
		};
	}

	/* Puts the draft on top of a newer version. Where both changed the same file, nothing is decided: it is an overlap. */
	function rebase(d, number, newer) {
		var old = by(d.base), now = by(newer), files = [], overlaps = [], met = new Set();
		var mine = f => Object.assign({path: f.path, executable: f.executable}, f.whole ? {whole: true} : {}, f.text !== undefined ? {text: f.text} : {}, f.content_base64 !== undefined ? {content_base64: f.content_base64} : {}, written(f) ? {} : {was: {version: d.number, path: f.from}});
		var overlap = (path, f, theirs) => { overlaps.push({path: path, mine: f && mine(f), theirs: theirs || null}); met.add(path); };
		var touched = new Set(changes(d).map(c => c.path));
		d.files.forEach(f => {
			var o = old.get(f.from), n = now.get(f.from), there = now.get(f.path);
			if (f.from !== null && !touched.has(f.path)) { if (n) files.push({path: n.path, from: n.path, executable: n.executable}); return; }
			if (f.from !== null && !same(o, n)) return overlap(f.from, f, n);
			if (f.path !== f.from && there && !same(old.get(f.path), there)) return overlap(f.path, f, there);
			files.push(Object.assign({}, f));
		});
		var used = new Set(d.files.map(f => f.from));
		d.base.forEach(o => { var n = now.get(o.path); if (!used.has(o.path) && !met.has(o.path) && n && !same(o, n)) overlap(o.path, null, n); });
		newer.forEach(n => { if (!old.has(n.path) && !met.has(n.path)) files.push({path: n.path, from: n.path, executable: n.executable}); });
		return {draft: {number: number, base: newer.slice().sort(order), files: files.sort(order), gone: []}, overlaps: overlaps.sort(order)};
	}

	/* The draft with every overlap decided: 'mine', 'theirs', or a text that joins both. */
	function settle(met, picks) {
		var d = Object.assign({}, met.draft, {gone: []}), files = met.draft.files.map(f => Object.assign({}, f));
		met.overlaps.forEach((o, i) => {
			var pick = picks[i];
			if (pick === 'theirs') { if (o.theirs) files.push({path: o.theirs.path, from: o.theirs.path, executable: o.theirs.executable}); return; }
			var f = pick === 'mine' ? o.mine : Object.assign({}, o.mine || {path: o.path, executable: Boolean(o.theirs && o.theirs.executable)}, {text: pick.text, content_base64: undefined, was: undefined});
			if (!f) return;
			if (!written(f)) throw new Error('The text of ' + f.path + ' is needed first.');
			var kept = {path: f.path, from: null, executable: f.executable};
			write(kept, f);
			if (f.whole && pick === 'mine') kept.whole = true;
			files.push(kept);
		});
		set(d, files);
		return d;
	}

	/* Where files from a computer go. A folder with a SKILL.md is a skill, so it goes where skills are. */
	function place(paths, folder) {
		var skills = paths.filter(p => /^[^/]+\/SKILL\.md$/.test(p)).map(p => p.slice(0, -8));
		return paths.map(p => (folder ? folder + '/' : skills.some(s => p.startsWith(s)) ? 'skills/' : '') + p);
	}

	/* Every folder, for a list to choose from. */
	function folders(d) {
		var all = new Set();
		d.files.forEach(f => { var parts = f.path.split('/'); while (parts.pop() !== undefined && parts.length) all.add(parts.join('/')); });
		return Array.from(all).sort();
	}

	return {start, add, put, edit, run, move, remove, undo, changes, payload, rebase, settle, place, folders, written};
});
