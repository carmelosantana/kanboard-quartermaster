/* Quartermaster: dropping files, and a question before typed text is lost. Every page works without this file. */
(function () {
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

	function drop(box) {
		var form = box.closest('form'), archive = box.querySelector('input[name=archive]'), files = all('input[name="files[]"]', box), said = box.querySelector('[data-qm-chosen]');
		all('[data-qm-only]', box).forEach(e => { e.hidden = false; });
		var put = file => { var list = new DataTransfer(); list.items.add(file); archive.files = list.files; files.forEach(f => { f.value = ''; }); form.dispatchEvent(new Event('input')); };
		var tell = names => { said.textContent = names.length ? names.length + ': ' + names.slice(0, 12).join(', ') + (names.length > 12 ? ' …' : '') : ''; };
		var take = found => {
			found = found.filter(f => !LITTER.test(f.path));
			if (found.length === 1 && /\.zip$/i.test(found[0].path)) { put(found[0].file); return tell([found[0].path]); }
			return Promise.all(found.map(f => f.file.arrayBuffer().then(b => ({ path: f.path, bytes: new Uint8Array(b) })))).then(list => { if (list.length) put(zip(list)); tell(list.map(f => f.path)); });
		};
		var over = 0;
		box.addEventListener('dragover', e => { e.preventDefault(); });
		box.addEventListener('dragenter', e => { e.preventDefault(); over++; box.classList.add('is-over'); });
		box.addEventListener('dragleave', () => { if (--over < 1) { over = 0; box.classList.remove('is-over'); } });
		box.addEventListener('drop', e => {
			e.preventDefault();
			over = 0;
			box.classList.remove('is-over');
			var entries = Array.from(e.dataTransfer.items || []).map(i => i.webkitGetAsEntry && i.webkitGetAsEntry()).filter(Boolean);
			(entries.length ? Promise.all(entries.map(x => walk(x, ''))).then(l => l.flat()) : Promise.resolve(Array.from(e.dataTransfer.files, f => ({ path: f.name, file: f })))).then(take).catch(error => { said.textContent = String(error.message || error); });
		});
		/* The same for a chosen folder or a long list. */
		files.forEach(input => input.addEventListener('change', () => { if (input.files.length) take(Array.from(input.files, f => ({ path: f.webkitRelativePath || f.name, file: f }))); }));
		archive.addEventListener('change', () => tell(Array.from(archive.files, f => f.name)));
	}

	/* Asks before typed text is lost, whichever way the page is left. Saving is not leaving. */
	function guard(forms) {
		var state = new Map(forms.map(form => [form, form.hasAttribute('data-qm-dirty')])), leaving = false;
		forms.forEach(form => {
			form.addEventListener('input', () => state.set(form, true));
			form.addEventListener('submit', () => { leaving = !Array.from(state).some(([other, dirty]) => dirty && other !== form); });
			form.addEventListener('keydown', e => { if ((e.ctrlKey || e.metaKey) && e.key === 's') { e.preventDefault(); form.requestSubmit(); } });
		});
		addEventListener('beforeunload', e => { if (!leaving && Array.from(state.values()).some(Boolean)) { e.preventDefault(); e.returnValue = ''; } });
		addEventListener('pageshow', () => { leaving = false; });
	}

	function start() {
		all('[data-qm-drop]').forEach(drop);
		var forms = all('form[data-qm-ask]');
		if (forms.length) guard(forms);
	}
	document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', start) : start();
})();
