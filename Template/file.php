<?php
$qm = $this->quartermaster; $p = $package; $id = ['package_id' => $p['id']];
$newest = $version['number'] === $p['head']; $isNew = $file['path'] === ''; $asked = $draft !== [];
$path = $draft['path'] ?? $file['path']; $text = $draft['text'] ?? $file['text']; $executable = $draft['executable'] ?? $file['executable'];
$since = $draft['since'] ?? null;
?>
<div class="qm" data-qm-page="file">
<?= $this->render('Quartermaster:parts/head', ['heading' => $isNew ? t('New file') : basename($file['path']), 'tab' => $tab, 'waits' => $waits, 'sub' => $qm->link($qm->raw($p['name']), 'package', $id).($isNew ? '' : ' / '.$qm->raw($file['path'])).' · '.t('version %d', $version['number'])]) ?>
<?php if (isset($draft['problem'])): ?><p class="qm-note" data-tone="bad" role="alert"><?= $qm->icon('warn') ?><span><b><?= t('Nothing was saved. Your text is below.') ?></b> <?= $qm->raw($draft['problem']) ?></span></p><?php endif ?>
<?php if ($since !== null): ?>
<section class="qm-card"><h3><?= t('What changed from version %d to %d', $since['from'], $since['to']) ?></h3>
    <?php if ($since['files'] === []): ?><p><?= t('This file did not change. Others did, so saving again is safe.') ?></p><?php else: ?><?= $this->render('Quartermaster:parts/changes', ['files' => $since['files']]) ?><p><?= t('Take over what you want to keep. If you save now, your text replaces theirs in this file.') ?></p><?php endif ?>
    <p><?= $qm->link(t('Compare the versions'), 'compare', $id + ['from' => $since['from'], 'to' => $since['to']]) ?></p>
</section>
<?php endif ?>
<?php if (!$newest && !$asked): ?>
<p class="qm-note" data-tone="busy"><?= $qm->icon('clock') ?><span><?= t('This is an old version, so it is only shown.') ?> <?= $qm->link(t('Open the newest'), 'file', $id + ['path' => $file['path']]) ?></span></p>
<?php endif ?>
<?php if ($text === null): ?>
<div class="qm-card qm-none"><p><?= t('This file is not text (%s).', $qm->bytes($file['size'])) ?></p><p><?= $qm->link(t('Download'), 'download', $id + ['path' => $file['path'], 'version' => $version['number']], 'btn') ?></p></div>
<?php elseif (!$newest && !$asked): ?>
<pre class="qm-code"><?= $qm->raw($text) ?></pre>
<?php else: ?>
<?php if (!$saves): ?><p class="qm-note" data-tone="busy"><?= $qm->icon('ask') ?><span><?= $p['owner'] === 'git' ? t('Git owns this package (%s). What you change here becomes a suggestion with a patch for it.', $p['source']['label']) : t('You may read this package. What you change becomes a suggestion for its managers.') ?></span></p><?php endif ?>
<?= $qm->form('save', $id + ['base' => $version['number'], 'was' => $file['path']], 'data-qm-ask'.($asked ? ' data-qm-dirty' : '')) ?>
    <label for="qm-path"><?= t('Name and folder') ?></label>
    <input type="text" name="path" id="qm-path" value="<?= $qm->raw($path) ?>" required maxlength="200" placeholder="skills/<?= $qm->raw($version['skills'][0]['name'] ?? $p['name']) ?>/notes.md">
    <label for="qm-text"><?= t('Text') ?></label>
    <textarea name="text" id="qm-text" class="qm-text" rows="24" spellcheck="false"><?= "\n".$qm->raw($text) ?></textarea>
    <label class="qm-check"><input type="checkbox" name="executable" value="1"<?= $executable ? ' checked' : '' ?>> <?= t('This file may run') ?></label>
    <label for="qm-note"><?= t('What is new') ?></label>
    <input type="text" name="note" id="qm-note" value="<?= $qm->raw($draft['note'] ?? '') ?>" maxlength="300">
    <p class="qm-acts"><button type="submit" class="btn btn-blue"><?= $saves ? ($since !== null ? t('Save my text on top of version %d', $version['number']) : t('Save as version %d', $p['head'] + 1)) : t('Suggest this change') ?></button>
    <?php if (!$isNew): ?><?= $qm->link(t('Download'), 'download', $id + ['path' => $file['path']], 'btn') ?><?php endif ?></p>
</form>
<?php endif ?>
<?php if (!$isNew && $newest): ?>
<details class="qm-more"><summary><?= t('Leave this file out') ?></summary><?= $qm->form('leaveOut', $id + ['base' => $version['number'], 'path' => $file['path']]) ?><p><?= $saves ? t('The next version is without it. Older versions keep it.') : t('This becomes a suggestion too.') ?></p><p class="qm-acts"><button type="submit" class="btn btn-red"><?= $saves ? t('Leave it out') : t('Suggest to leave it out') ?></button></p></form></details>
<?php endif ?>
</div>
