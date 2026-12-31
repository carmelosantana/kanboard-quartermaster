// The editor's draft, without a browser: what was changed, what is sent, and how it meets a version someone saved first.
import {test} from 'node:test';
import assert from 'node:assert/strict';
import draft from '../../Assets/js/draft.js';

const file = (path, sha = path, executable = false) => ({path, executable, size: 3, sha256: sha});
const base = () => draft.start(1, [file('skills/a/SKILL.md'), file('skills/a/notes.md'), file('skills/a/run.sh', 'run', true), file('top.md')]);
const kinds = d => draft.changes(d).map(c => `${c.kind} ${c.path}`);
const paths = d => d.files.map(f => f.path);

test('nothing typed is no change, and typing the old text again is none either', () => {
  const d = base();
  assert.deepEqual(kinds(d), []);
  draft.edit(d, 'top.md', 'two', 'one');
  assert.deepEqual(kinds(d), ['changed top.md']);
  assert.deepEqual(draft.payload(d), {files: [{path: 'top.md', from: 'top.md', content: 'two', executable: false}], leave_out: []});
  draft.edit(d, 'top.md', 'one', 'one');
  assert.deepEqual(kinds(d), []);
  assert.deepEqual(draft.payload(d), {files: [], leave_out: []});
});

test('a file and a folder move with everything in them, and keep what they are', () => {
  const d = base();
  draft.move(d, 'top.md', 'skills/a/top.md');
  draft.move(d, 'skills/a', 'skills/b');
  assert.deepEqual(paths(d), ['skills/b/SKILL.md', 'skills/b/notes.md', 'skills/b/run.sh', 'skills/b/top.md']);
  const sent = draft.payload(d);
  assert.deepEqual(sent.files.find(f => f.path === 'skills/b/run.sh'), {path: 'skills/b/run.sh', from: 'skills/a/run.sh', executable: true});
  assert.deepEqual(sent.leave_out, ['skills/a/SKILL.md', 'skills/a/notes.md', 'skills/a/run.sh', 'top.md']);
  draft.move(d, 'skills/b', 'skills/a');
  draft.move(d, 'skills/a/top.md', 'top.md');
  assert.deepEqual(kinds(d), [], 'back where it was');
});

test('a name that is taken, or that cannot be one, is refused and nothing moves', () => {
  const d = base(), before = JSON.stringify(d);
  for (const [from, to] of [['top.md', 'skills/a/notes.md'], ['top.md', 'SKILLS/a/Notes.md'], ['top.md', 'skills'], ['skills/a', 'skills/a/b'], ['top.md', '../x'], ['top.md', '/x'], ['top.md', 'a//b'], ['top.md', 'a:b'], ['top.md', 'a/./b'], ['top.md', ''], ['top.md', 'top.md/x/y/'], ['gone.md', 'x.md']]) {
    assert.throws(() => draft.move(d, from, to), Error, `${from} to ${to}`);
  }
  assert.throws(() => draft.add(d, 'skills/a', {text: ''}), /folder/i);
  assert.throws(() => draft.add(d, 'top.md/more.md', {text: ''}));
  assert.equal(JSON.stringify(d), before);
  draft.move(d, 'top.md', 'TOP.md');
  assert.deepEqual(kinds(d), ['moved TOP.md'], 'only its case changes');
});

test('a delete can be undone, one step at a time, and a new file leaves no trace', () => {
  const d = base();
  draft.remove(d, 'top.md');
  draft.remove(d, 'skills/a');
  assert.deepEqual(kinds(d), ['gone skills/a/SKILL.md', 'gone skills/a/notes.md', 'gone skills/a/run.sh', 'gone top.md']);
  assert.equal(draft.undo(d), 'skills/a/SKILL.md');
  assert.equal(draft.undo(d), 'top.md');
  assert.equal(draft.undo(d), null);
  assert.deepEqual(kinds(d), []);
  draft.add(d, 'new.md', {text: 'New'});
  draft.remove(d, 'new.md');
  assert.deepEqual(kinds(d), []);
  draft.add(d, 'new.md', {text: 'Other'});
  assert.throws(() => draft.undo(d), /new\.md/, 'its name is taken now');
});

test('a file may run, and dropped bytes replace a text', () => {
  const d = base();
  draft.run(d, 'top.md', true);
  assert.deepEqual(draft.payload(d).files, [{path: 'top.md', from: 'top.md', executable: true}]);
  draft.run(d, 'top.md', false);
  assert.deepEqual(kinds(d), []);
  draft.put(d, 'skills/a/run.sh', {content_base64: 'AAE=', executable: null});
  assert.deepEqual(draft.payload(d).files, [{path: 'skills/a/run.sh', content_base64: 'AAE=', executable: true}], 'a known file keeps that it may run');
  draft.put(d, 'x/new.sh', {text: '#!/bin/sh\n', executable: null});
  assert.equal(draft.payload(d).files[1].executable, true, 'a new one that begins like a script may run');
});

test('changes in other files go together with what someone saved first', () => {
  const d = base();
  draft.edit(d, 'skills/a/notes.md', 'mine', 'old');
  draft.move(d, 'skills/a/run.sh', 'skills/a/go.sh');
  draft.add(d, 'mine.md', {text: 'mine'});
  const newer = draft.start(4, [file('skills/a/SKILL.md', 'theirs'), file('skills/a/notes.md'), file('skills/a/run.sh', 'run', true), file('skills/a/more.md')]).base;
  const met = draft.rebase(d, 4, newer);
  assert.deepEqual(met.overlaps, []);
  assert.equal(met.draft.number, 4);
  assert.deepEqual(paths(met.draft), ['mine.md', 'skills/a/SKILL.md', 'skills/a/go.sh', 'skills/a/more.md', 'skills/a/notes.md'], 'theirs is new, mine moved, theirs without top.md');
  assert.deepEqual(kinds(met.draft), ['added mine.md', 'moved skills/a/go.sh', 'changed skills/a/notes.md']);
  assert.deepEqual(kinds(d), ['added mine.md', 'moved skills/a/go.sh', 'changed skills/a/notes.md'], 'the old draft is untouched');
});

test('where both changed the same file, a person chooses', () => {
  const mine = () => {
    const d = base();
    draft.edit(d, 'top.md', 'mine', 'old');
    draft.remove(d, 'skills/a/notes.md');
    draft.edit(d, 'skills/a/SKILL.md', 'mine too', 'old');
    draft.add(d, 'both.md', {text: 'mine'});
    return d;
  };
  const newer = [file('skills/a/SKILL.md', 'theirs'), file('skills/a/notes.md', 'theirs'), file('skills/a/run.sh', 'run', true), file('both.md', 'theirs')];
  const met = draft.rebase(mine(), 2, newer);
  assert.deepEqual(met.overlaps.map(o => [o.path, o.mine?.text ?? null, o.theirs?.path ?? null]), [['both.md', 'mine', 'both.md'], ['skills/a/SKILL.md', 'mine too', 'skills/a/SKILL.md'], ['skills/a/notes.md', null, 'skills/a/notes.md'], ['top.md', 'mine', null]]);
  const kept = draft.settle(met, met.overlaps.map(() => 'mine'));
  assert.deepEqual(kinds(kept), ['changed both.md', 'changed skills/a/SKILL.md', 'gone skills/a/notes.md', 'added top.md']);
  assert.deepEqual(draft.payload(kept).leave_out, ['skills/a/notes.md']);
  const taken = draft.settle(draft.rebase(mine(), 2, newer), met.overlaps.map(() => 'theirs'));
  assert.deepEqual(kinds(taken), []);
  assert.deepEqual(paths(taken), ['both.md', 'skills/a/SKILL.md', 'skills/a/notes.md', 'skills/a/run.sh']);
  const both = draft.settle(draft.rebase(mine(), 2, newer), ['mine', {text: 'ours'}, 'theirs', 'theirs']);
  assert.equal(draft.payload(both).files.find(f => f.path === 'skills/a/SKILL.md').content, 'ours');
});

test('a file I moved and they changed is mine or theirs, never both and never lost', () => {
  const move = () => { const d = base(); draft.move(d, 'top.md', 'skills/a/top.md'); return d; };
  const newer = [file('skills/a/SKILL.md'), file('skills/a/notes.md'), file('skills/a/run.sh', 'run', true), file('top.md', 'theirs')];
  const met = draft.rebase(move(), 2, newer);
  assert.deepEqual(met.overlaps.map(o => [o.path, o.mine.path, o.theirs.path, o.mine.was]), [['top.md', 'skills/a/top.md', 'top.md', {version: 1, path: 'top.md'}]], 'mine has no text of its own: it is read from version 1');
  assert.throws(() => draft.settle(met, ['mine']), /text/, 'nothing is guessed');
  const kept = draft.settle(draft.rebase(move(), 2, newer), [{text: 'one'}]);
  assert.deepEqual(kinds(kept), ['added skills/a/top.md', 'gone top.md']);
  assert.deepEqual(kinds(draft.settle(draft.rebase(move(), 2, newer), ['theirs'])), []);
});

test('files from a computer land in the folder they are dropped on, a skill with its folder', () => {
  assert.deepEqual(draft.place(['notes.md'], 'skills/a'), ['skills/a/notes.md']);
  assert.deepEqual(draft.place(['prune/SKILL.md', 'prune/refs/x.md'], ''), ['skills/prune/SKILL.md', 'skills/prune/refs/x.md']);
  assert.deepEqual(draft.place(['prune/SKILL.md'], 'skills'), ['skills/prune/SKILL.md']);
  assert.deepEqual(draft.place(['skills/prune/SKILL.md', 'README.md'], ''), ['skills/prune/SKILL.md', 'README.md']);
});
