<?php
/** One file by itself: an old version, a new file, and what was typed when it could not be saved. */
$qm = $this->quartermaster; $p = $package; $id = ['package_id' => $p['id']];
$newest = $version['number'] === $p['head']; $isNew = $file['path'] === ''; $asked = $draft !== [];
$path = $draft['path'] ?? $file['path']; $text = $draft['text'] ?? $file['text']; $executable = $draft['executable'] ?? $file['executable'];
$since = $draft['since'] ?? null;
?>
<div class="qm" data-qm-page="file">
<?= $this->render('Quartermaster:parts/head', ['heading' => $isNew ? t('New file') : basename($file['path']), 'page' => '', 'waits' => $waits, 'projects' => $projects, 'sub' => $qm->link($qm->raw($p['name']), 'package', $id).($isNew ? '' : ' / '.$qm->raw($file['path'])).' · v'.$version['number']]) ?>
<?php if (isset($draft['problem'])): ?><div class="qm-gap" data-slot="callout" data-tone="error" role="alert"><strong><?= t('Nothing was saved. Your text is still here.') ?></strong> <?= $qm->raw($draft['problem']) ?></div><?php endif ?>
<?php if ($since !== null): ?>
<section class="panel"><h3><?= t('Their changes since v%d', $since['from']) ?></h3>
    <?php if ($since['files'] === []): ?><p><?= t('This file did not change. Others did, so saving again is safe.') ?></p><?php else: ?><?= $this->render('Quartermaster:parts/changes', ['files' => $since['files']]) ?><p><?= t('Take over what you want to keep. If you save now, your text replaces theirs in this file.') ?></p><?php endif ?>
    <p><?= $qm->look(t('Compare v%d and v%d', $since['from'], $since['to']), 'compare', $id + ['from' => $since['from'], 'to' => $since['to']], '') ?></p>
</section>
<?php endif ?>
<?php if (!$newest && !$asked): ?><div class="qm-gap" data-slot="callout" data-tone="info"><span><?= t('This is an old version, so it is only shown.') ?> <?= $qm->link(t('Open the newest'), 'package', $id + ['path' => $file['path']]) ?></span></div><?php endif ?>
<?php if ($text === null): ?>
<div data-slot="empty"><?= $qm->icon('file-o') ?><p><?= t('This file is not text (%s).', $qm->bytes($file['size'])) ?></p><p><?= $qm->link(t('Download'), 'download', $id + ['path' => $file['path'], 'version' => $version['number']], 'btn') ?></p></div>
<?php elseif (!$newest && !$asked): ?>
<pre class="qm-code"><?= $qm->raw($text) ?></pre>
<?php else: ?>
<?php if (!$saves): ?><div class="qm-gap" data-slot="callout" data-tone="info"><?= $p['owner'] === 'git' ? t('Git owns this package (%s). What you change here becomes a proposal with a patch for it.', $p['source']['label']) : t('You may read this package. What you change becomes a proposal for its managers.') ?></div><?php endif ?>
<section class="panel"><?= $qm->form('save', $id + ['base' => $version['number'], 'was' => $file['path']], 'data-qm-ask'.($asked ? ' data-qm-dirty' : '')) ?>
    <label><?= t('Name and folder') ?><input type="text" name="path" value="<?= $qm->raw($path) ?>" required maxlength="200" placeholder="skills/<?= $qm->raw($version['skills'][0]['name'] ?? $p['name']) ?>/notes.md"></label>
    <label><?= t('Text') ?><textarea name="text" data-qm="editor" spellcheck="false"><?= "\n".$qm->raw($text) ?></textarea></label>
    <label class="qm-check"><input type="checkbox" name="executable" value="1"<?= $executable ? ' checked' : '' ?>> <?= t('May run') ?></label>
    <label><?= t('What changed? (optional)') ?><input type="text" name="note" value="<?= $qm->raw($draft['note'] ?? '') ?>" maxlength="300"></label>
    <div data-slot="toolbar"><button type="submit" class="btn btn-primary"><?= $saves ? ($since !== null ? t('Save my text on top of v%d', $version['number']) : t('Save draft')) : t('Send proposal') ?></button>
    <?php if (!$isNew): ?><?= $qm->link(t('Download'), 'download', $id + ['path' => $file['path']], 'btn') ?><?php endif ?> <?= $qm->link(t('Cancel'), 'package', $id, 'btn') ?></div>
</form></section>
<?php endif ?>
<?php if (!$isNew && $newest): ?>
<details><summary><?= t('Delete this file') ?></summary><?= $qm->form('leaveOut', $id + ['base' => $version['number'], 'path' => $file['path']]) ?><p><?= $saves ? t('The next version is without it. Older versions keep it.') : t('This becomes a proposal too.') ?></p><button type="submit" class="btn btn-red"><?= $saves ? t('Delete it') : t('Propose to delete it') ?></button></form></details>
<?php endif ?>
</div>
