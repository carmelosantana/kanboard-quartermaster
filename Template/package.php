<?php
use Kanboard\Plugin\Quartermaster\Model\Risks;
$qm = $this->quartermaster; $p = $package; $id = ['package_id' => $p['id']]; $git = $p['owner'] === 'git'; $me = (int) $this->user->getId();
$saves = !$git && $p['may_edit'];
$draft = $p['head'] > $p['released'] && $version['state'] === 'saved';
$runs = Risks::programs($version['risks']);
$list = array_map(static fn (array $f): array => [$f['path'], $f['executable'], $f['size'], $f['sha256']], $version['files']);
$folder = 'skills/'.($version['skills'][0]['name'] ?? $p['name']);
?>
<div class="qm" data-qm-page="package">
<?= $this->render('Quartermaster:parts/head', ['heading' => $p['name'], 'page' => '', 'waits' => $waits, 'projects' => $projects, 'sub' => $qm->owner($p['owner']).' · '.($p['project_id'] === 0 ? t('For the whole Kanboard') : $qm->raw($p['project']))]) ?>
<div class="qm-row qm-origin"><div>
    <?php if ($git): ?><strong><?= t('Proposals go to Git') ?></strong> · <?= $qm->raw($p['source']['label']) ?><div class="qm-meta"><?= $version['commit'] === '' ? '' : '<code>'.$qm->raw(substr($version['commit'], 0, 10)).'</code> · ' ?><?= $p['checked_at'] > 0 ? t('Checked').' '.$qm->time($p['checked_at']).'. ' : '' ?><?= t('Only a merge in Git changes the source.') ?></div>
    <?php elseif ($saves): ?><strong><?= t('The board owns these files.') ?></strong> <?= t('Saving creates a draft. Release it separately when it’s ready.') ?>
    <?php else: ?><strong><?= t('The board owns these files.') ?></strong> <?= t('What you change becomes a proposal for the managers.') ?><?php endif ?></div>
    <div data-slot="toolbar"><?= $p['released'] > 0 ? $qm->pill(t('Released v%d', $p['released']), 'success', 'released') : $qm->pill(t('Unreleased')) ?>
    <?php if ($draft): ?><?= $qm->look($p['may_manage'] && !$p['is_agent'] ? t('Review & release v%d', $p['head']) : t('See draft v%d', $p['head']), 'compare', $id + ['from' => $p['released'], 'to' => $p['head']]) ?><?php endif ?></div>
</div>
<?php if ($p['trouble'] !== ''): ?><div class="qm-gap" data-slot="callout" data-tone="error"><?= $qm->raw($p['trouble']) ?></div><?php endif ?>

<section class="panel qm-work" id="files" data-qm-editor data-id="<?= $p['id'] ?>" data-base="<?= $version['number'] ?>" data-folder="<?= $qm->raw($folder) ?>" data-most="<?= $most ?>" data-files="<?= $qm->raw((string) json_encode($list, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) ?>"
    data-read="<?= $qm->href('read', $id) ?>" data-compare="<?= $qm->href('compare', $id) ?>" data-download="<?= $qm->href('download', $id) ?>" data-save="<?= $this->url->href('QuartermasterSaveController', 'saveAll', ['plugin' => 'Quartermaster']) ?>" data-preview="<?= $this->url->href('QuartermasterSaveController', 'preview', ['plugin' => 'Quartermaster']) ?>">
    <aside><div class="qm-row"><h3><?= t('Files') ?></h3><?= $qm->link($qm->icon('plus').' '.t('Add'), 'file', $id, 'btn qm-text qm-add') ?></div>
        <div class="qm-tree" data-qm-tree><div class="qm-meta qm-root"><?= $qm->icon('cube') ?> <?= t('Package root') ?></div><?= $this->render('Quartermaster:parts/tree', ['tree' => $qm->tree($version['files']), 'id' => $id, 'active' => $file['path'] ?? '']) ?></div>
        <p class="qm-meta" data-qm-js hidden><?= t('Drag files to a folder or use Move. Add a folder by typing its path.') ?></p>
        <div data-slot="toolbar"><button type="button" class="btn qm-text" data-qm-do="folders" data-qm-js hidden><?= $qm->icon('folder-o') ?> <?= t('Manage folders') ?></button><a href="#upload" class="btn qm-text" role="button" data-qm-open><?= $qm->icon('upload') ?> <?= t('Upload') ?></a><button type="button" class="btn" data-qm-do="undo" hidden><?= $qm->icon('undo') ?> <?= t('Undo delete') ?></button></div>
    </aside>
    <div class="qm-edit" data-qm-pane>
        <?php if ($file === null): ?><div data-slot="empty"><?= $qm->icon('file-o') ?><h3><?= t('No files') ?></h3><p><?= t('Add a SKILL.md to get started.') ?></p></div>
        <?php else: ?>
        <div class="qm-row"><strong data-qm-name><?= $qm->raw($file['path']) ?></strong><div data-slot="toolbar">
            <a href="<?= $qm->href('file', $id + ['path' => $file['path']]) ?>" class="btn qm-text" data-qm-plain><?= t('Rename or delete') ?></a>
            <span data-qm-js hidden><button type="button" class="btn qm-text" data-qm-do="rename"><?= t('Rename') ?></button><button type="button" class="btn qm-text" data-qm-do="move"><?= t('Move') ?></button><button type="button" class="btn qm-text" data-qm-do="delete"><?= t('Delete') ?></button></span></div></div>
        <?= $qm->form('save', $id + ['base' => $version['number'], 'was' => $file['path'], 'path' => $file['path']], 'data-qm-form') ?>
            <?php if ($file['text'] === null): ?><div data-slot="empty" data-qm-bytes><p><?= t('This file is not text (%s).', $qm->bytes($file['size'])) ?></p><p><?= $qm->link(t('Download'), 'download', $id + ['path' => $file['path']], 'btn') ?></p></div><?php endif ?>
            <textarea name="text" spellcheck="false" data-qm="editor" aria-label="<?= t('Edit %s', $file['path']) ?>"<?= $file['text'] === null ? ' hidden disabled' : '' ?>><?= "\n".$qm->raw((string) $file['text']) ?></textarea>
            <div data-slot="toolbar" class="qm-save">
                <input type="text" name="note" maxlength="300" aria-label="<?= t('Save note (optional)') ?>" placeholder="<?= t('What changed? (optional)') ?>">
                <label><input type="checkbox" name="executable" value="1"<?= $file['executable'] ? ' checked' : '' ?>> <?= t('May run') ?></label>
                <button type="button" class="btn qm-text" data-qm-do="changes" data-qm-js hidden><?= t('0 changes') ?></button>
                <button type="submit" class="btn btn-primary" data-qm="save"<?= $file['text'] === null ? ' data-qm-bytes' : '' ?>><?= $saves ? t('Save draft') : t('Send proposal') ?></button>
            </div>
        </form>
        <?php endif ?>
    </div>
</section>
<?= $qm->dialog('upload', t('Upload into this package')) ?>
    <?= $qm->form('upload', $id + ['base' => $version['number']], 'enctype="multipart/form-data" data-qm-ask') ?>
        <?= $this->render('Quartermaster:parts/upload') ?>
        <label><?= t('Put them in this folder (leave it empty for the top)') ?><input type="text" name="folder" placeholder="<?= $qm->raw($folder) ?>"></label>
        <?php if ($saves): ?><label class="qm-check"><input type="checkbox" name="whole" value="1"> <?= t('This is the whole package: leave out every file that is not in it') ?></label><?php endif ?>
        <label><?= t('What changed? (optional)') ?><input type="text" name="note" maxlength="300"></label>
        <div data-slot="toolbar"><button type="submit" class="btn btn-primary"><?= $saves ? t('Save as a draft') : t('Send proposal') ?></button><?= $qm->close(t('Cancel')) ?></div>
    </form>
</dialog>

<?php if ($proposals !== []): ?><h3><?= t('Open proposals') ?> <span><?= count($proposals) ?></span></h3><?= $this->render('Quartermaster:parts/proposals', ['proposals' => $proposals, 'named' => false]) ?><?php endif ?>

<div class="qm-sub" id="versions"><h3><?= t('Version history') ?> <span><?= $p['head'] ?></span></h3><?php if (count($versions) > 1): ?><?= $qm->look($qm->icon('exchange').' '.t('Compare versions'), 'compare', $id + ['from' => $versions[1]['number'], 'to' => $versions[0]['number']]) ?><?php endif ?></div>
<div class="panel qm-list"><?php foreach ($versions as $v): $n = $v['number']; $may = $p['may_manage'] && !$p['is_agent']; ?>
    <div class="qm-row qm-history" data-qm="version" data-n="<?= $n ?>"><div><strong>v<?= $n ?> · <?= $v['note'] === '' ? t('No note') : $qm->raw($v['note']) ?></strong>
        <?= $n === $p['released'] ? $qm->state('released', t('Released')) : ($v['state'] === 'recalled' ? $qm->state('recalled', t('Taken back')) : ($v['state'] === 'saved' && $n > $p['released'] ? $qm->state('saved', t('Draft')) : '')) ?>
        <div class="qm-meta"><?= $qm->raw($v['author']) ?><?= $v['by_agent'] ? ' ('.t('agent').')' : '' ?> · <?= $qm->time($v['created_at']) ?><?= $v['commit'] === '' ? '' : ' · <code>'.$qm->raw(substr($v['commit'], 0, 10)).'</code>' ?><?= $v['reason'] === '' ? '' : ' · '.$qm->raw($v['reason']) ?></div></div>
        <div data-slot="toolbar"><?= $qm->look(t('View'), 'compare', $id + ['from' => $v['base'], 'to' => $n], 'btn qm-text', t('View version %d', $n)) ?>
            <?php if ($may && $v['state'] === 'released'): ?><a href="#recall-<?= $n ?>" class="btn qm-text" role="button" data-qm-open aria-label="<?= t('Take back version %d', $n) ?>"><?= t('Take back') ?></a><?php endif ?>
            <?php if ($n < $p['head']): ?><a href="#restore-<?= $n ?>" class="btn" role="button" data-qm-open aria-label="<?= t('Restore version %d', $n) ?>"><?= $saves ? t('Restore') : t('Propose restore') ?></a><?php endif ?></div>
    </div>
    <?php if ($n < $p['head']): ?><?= $qm->dialog("restore-$n", t('Restore v%d', $n)) ?><?= $qm->form('restore', $id + ['version' => $n]) ?><p><?= $saves ? t('This makes a new draft with the files of v%d. The release stays in place.', $n) : t('This sends the files of v%d as a proposal.', $n) ?> <?= $qm->link(t('See the difference'), 'compare', $id + ['from' => $p['head'], 'to' => $n]) ?></p><div data-slot="toolbar"><button type="submit" class="btn btn-primary"><?= $saves ? t('Restore as draft') : t('Send proposal') ?></button><?= $qm->close(t('Cancel')) ?></div></form></dialog><?php endif ?>
    <?php if ($may && $v['state'] === 'released'): ?><?= $qm->dialog("recall-$n", t('Take back v%d?', $n)) ?><?= $qm->form('recall', $id + ['version' => $n]) ?><p><?= t('Computers go back to the release before it on their next sync.') ?></p><label><?= t('Why? (optional)') ?><input type="text" name="reason" maxlength="190"></label><div data-slot="toolbar"><button type="submit" class="btn btn-red"><?= t('Take back version %d', $n) ?></button><?= $qm->close(t('Cancel')) ?></div></form></dialog><?php endif ?>
<?php endforeach ?></div>

<div class="qm-about">
<section class="panel" id="risks">
    <h3><?= t('What is in it') ?></h3>
    <dl class="qm-skills"><?php foreach ($version['skills'] as $s): ?><dt><?= $qm->raw($s['name']) ?></dt><dd><?= $s['about'] === '' ? '<span class="qm-bad">'.t('It has no description, so some agents do not load it.').'</span>' : $qm->raw($s['about']) ?></dd><?php endforeach ?></dl>
    <p><?= $runs === [] ? t('Nothing in it runs. It is text for an agent.') : $qm->count(count($runs), '1 thing in it can run.', '%d things in it can run.') ?></p>
    <?php if ($version['risks'] !== []): ?><details<?= count($version['risks']) <= 8 ? ' open' : '' ?>><summary><?= t('What it can do') ?></summary><?= $this->render('Quartermaster:parts/warnings', ['risks' => $version['risks']]) ?></details><?php endif ?>
</section>
<section class="panel" id="mine">
    <h3><?= t('For you') ?></h3>
    <?php if ($mine === []): ?>
        <p><?= $p['released'] === 0 ? t('Nobody gets it yet: no version is released.') : t('You do not get this package.') ?></p>
        <?php if ($p['released'] > 0 && !$p['is_agent']): ?><?= $qm->button(t('Give it to me'), 'give', $id + ['scope' => 'user', 'target' => $me]) ?><?php endif ?>
    <?php else: $e = $mine[0]; ?>
        <p><?= $e['install'] === null ? t('Nothing of it is installed on your computers.') : t('Your computers get v%d.', $e['install']['version']) ?>
        <?php if ($e['offered'] !== null): $at = $id + ['version' => $e['offered']['version']]; ?><?= $e['decision'] === '' ? $qm->look(t('v%d needs your answer', $e['offered']['version']), 'decide', $at, '') : ($e['decision'] === 'no' ? t('You declined v%d.', $e['offered']['version']).' ' : '').$qm->look(t('Review again'), 'decide', $at, '') ?><?php endif ?></p>
        <?php if (!$p['is_agent']): ?><?= $qm->form('byItself', $id, 'data-qm-now') ?><label><input type="checkbox" name="on" value="1"<?= $auto ? ' checked' : '' ?>> <?= t('Update this by itself') ?></label> <button type="submit" class="btn" data-qm-plain><?= t('Save') ?></button></form>
        <p class="qm-muted"><?= t('Only text updates can be automatic. We ask about code and new access every time.') ?></p><?php endif ?>
    <?php endif ?>
</section>
<section class="panel" id="who">
    <div class="qm-row"><h3><?= t('Who gets it') ?></h3><?php if ($targets['projects'] !== [] || $targets['people'] !== [] || $site): ?><a href="#give" class="btn" role="button" data-qm-open><?= $qm->icon('plus') ?> <?= t('Assign') ?></a><?php endif ?></div>
    <?php if ($p['released'] === 0): ?><p class="qm-muted"><?= t('Nobody gets it yet: no version is released.') ?></p><?php elseif ($assignments === []): ?><p class="qm-muted"><?= t('Nobody yet.') ?></p><?php endif ?>
    <?php foreach ($assignments as $a): $mayTake = match ($a['scope']) { 'all' => $site, 'project' => isset($targets['projects'][$a['target']]), default => $p['may_manage'] || $a['target'] === $me }; ?>
    <div class="qm-record qm-row"><div><?= $a['scope'] === 'all' ? t('Everyone') : $qm->raw($a['scope'] === 'project' ? preg_replace('/^the project /', '', $a['to']) : $a['to']) ?><div class="qm-meta"><?= $a['pinned'] > 0 ? t('Stays on v%d', $a['pinned']) : t('Follows releases') ?> · <?= $a['required'] ? t('Required') : t('Optional') ?></div></div><?= $mayTake ? $qm->button(t('Take back'), 'takeBack', $id + ['assignment_id' => $a['id']], 'btn qm-text', t('Take back from %s', $a['to'])) : '' ?></div>
    <?php endforeach ?>
    <?php if ($people !== null && $people !== []): ?>
    <details data-qm-keep="people"><summary><?= t('People and their computers (%d)', count($people)) ?></summary>
        <?php foreach ($people as $one): ?><div class="qm-record"><div class="qm-person"><span><?= $qm->e($one['name'] ?: $one['username']) ?></span> <?= $qm->state($one['decision'], $one['decision'] === 'accepted' ? t('Accepted v%d', $one['offered']) : ($one['decision'] === 'declined' ? t('Declined v%d', $one['offered']) : t('Waiting'))) ?></div>
        <?php if ($one['reason'] !== ''): ?><p><?= $qm->raw($one['reason']) ?></p><?php endif ?>
        <?php if ($one['devices'] === []): ?><p class="qm-muted"><?= t('No computer yet') ?></p><?php endif ?><?php foreach ($one['devices'] as $d): ?><div class="qm-person qm-muted"><span><?= $qm->raw($d['name']) ?></span> <?= $qm->state($d['state']) ?></div><?php endforeach ?></div><?php endforeach ?>
    </details>
    <?php endif ?>
</section>
<?php if ($p['may_manage']): ?>
<section class="panel" id="settings">
    <h3><?= t('Settings') ?></h3>
    <?php $which = $p['agents']['only'] !== [] ? 'only' : ($p['agents']['not'] !== [] ? 'not' : ''); $named = $which === '' ? [] : $p['agents'][$which]; ?>
    <details><summary><?= t('For which agents') ?>: <?= $which === '' ? t('all') : ($which === 'only' ? t('only') : t('all but')).' '.implode(', ', array_map($qm->agent(...), $named)) ?></summary>
    <?= $qm->form('agents', $id) ?>
        <fieldset><legend class="qm-vh"><?= t('For which agents') ?></legend><?php foreach (['' => t('Every agent'), 'only' => t('Only the chosen ones'), 'not' => t('All but the chosen ones')] as $value => $label): ?><label class="qm-check"><input type="radio" name="which" value="<?= $value ?>"<?= $value === $which ? ' checked' : '' ?>> <?= $label ?></label><?php endforeach ?></fieldset>
        <fieldset><legend class="qm-vh"><?= t('Agents') ?></legend><?php foreach ($qm->agents() as $name => $label): ?><label class="qm-check"><input type="checkbox" name="agents[]" value="<?= $name ?>"<?= in_array($name, $named, true) ? ' checked' : '' ?>> <?= $label ?></label><?php endforeach ?></fieldset>
        <button type="submit" class="btn"><?= t('Save') ?></button>
    </form></details>
    <?php if (!$p['is_agent']): ?>
    <details><summary><?= t('Who owns it') ?>: <?= $git ? $qm->raw($p['source']['label']) : t('this Kanboard') ?></summary>
    <?php if ($git && ($p['source']['kind'] ?? '') === 'github'): ?><p><?= t('Last look for new commits:') ?> <?= $qm->time($p['checked_at']) ?> <?= $qm->button(t('Look now'), 'check', $id) ?></p><?php endif ?>
    <?php if ($git): ?><p><?= t('If this Kanboard takes it over, it is edited here, and the repository no longer counts.') ?></p><?= $qm->button(t('Edit it here from now on'), 'owner', $id + ['owner' => 'board']) ?>
    <?php else: ?><?= $qm->form('owner', $id + ['owner' => 'git']) ?><p><?= t('If Git takes it over, it is only read here, and changes made here are proposals.') ?></p>
        <label><?= t('Repository') ?><input type="text" name="repo" required placeholder="github.com/owner/skills"></label><label><?= t('Folder in it') ?><input type="text" name="path" placeholder="plugins/<?= $qm->raw($p['name']) ?>"></label><label><?= t('Branch') ?><input type="text" name="ref" placeholder="main"></label>
        <button type="submit" class="btn"><?= t('Give it to Git') ?></button></form><?php endif ?>
    </details>
    <details><summary><?= t('Delete it') ?></summary>
    <?= $qm->form('delete', $id) ?><p><?= t('Every version goes, and computers remove it on their next sync. This cannot be undone.') ?></p>
        <label><?= t('Type the name to be sure') ?><input type="text" name="name" required autocomplete="off" placeholder="<?= $qm->raw($p['name']) ?>"></label>
        <button type="submit" class="btn btn-red"><?= t('Delete it for everyone') ?></button></form></details>
    <?php endif ?>
</section>
<?php endif ?>
</div>
<?php if ($targets['projects'] !== [] || $targets['people'] !== [] || $site): ?>
<?= $qm->dialog('give', t('Assign %s', $p['name'])) ?>
    <?= $qm->form('give', $id) ?>
        <label><?= t('Give to') ?><select name="scope">
            <?php if ($site && $p['project_id'] === 0): ?><option value="all"><?= t('Everyone') ?></option><?php endif ?>
            <?php if ($targets['projects'] !== []): ?><optgroup label="<?= t('Projects') ?>"><?php foreach ($targets['projects'] as $to => $name): ?><option value="project:<?= $to ?>"><?= $qm->e($name) ?></option><?php endforeach ?></optgroup><?php endif ?>
            <?php if ($targets['people'] !== []): ?><optgroup label="<?= t('People') ?>"><?php foreach ($targets['people'] as $to => $name): ?><option value="user:<?= $to ?>"><?= $qm->e($name) ?></option><?php endforeach ?></optgroup><?php endif ?>
        </select></label>
        <label><?= t('Version') ?><select name="version"><option value="0"><?= $p['released'] > 0 ? t('Follow releases · v%d', $p['released']) : t('Follow releases') ?></option><?php foreach ($versions as $v): if ($v['state'] === 'released'): ?><option value="<?= $v['number'] ?>"><?= t('Stay on v%d', $v['number']) ?></option><?php endif; endforeach ?></select></label>
        <label class="qm-check"><input type="checkbox" name="required" value="1"> <?= t('Required') ?></label>
        <p class="qm-muted"><?= t('Each person still gets to review and decline.') ?></p>
        <div data-slot="toolbar"><button type="submit" class="btn btn-primary"><?= t('Assign package') ?></button><?= $qm->close(t('Cancel')) ?></div>
    </form>
</dialog>
<?php endif ?>
<p class="qm-meta"><?= $qm->link(t('Everything that happened'), 'history', $id) ?> · <?= $qm->bytes($version['size']) ?></p>
</div>
