<?php
/** Changed files, line by line. $package_id and $number say where the whole file is; without them there is no link. */
$qm = $this->quartermaster;
$files = $qm->fits($files);
$open = count($files) <= 8;
$words = ['added' => t('added'), 'changed' => t('changed'), 'gone' => t('left out')];
?>
<?php if ($files === []): ?><p class="qm-dim"><?= t('No file is different.') ?></p><?php endif ?>
<?php foreach ($files as $f): ?>
<details class="qm-file"<?= $open && $f['shown'] ? ' open' : '' ?>>
    <summary><code><?= $qm->raw($f['path']) ?></code> <span class="qm-dim"><?= $words[$f['change']] ?><?php if ($f['change'] !== 'gone' && $f['executable'] !== $f['was_executable']): ?>, <?= $f['executable'] ? t('may run now') : t('may not run any more') ?><?php endif ?></span></summary>
    <?php if ($f['shown'] && $f['patch'] !== ''): ?><?= $qm->patch($f['patch']) ?>
    <?php elseif ($f['shown']): ?><p class="qm-dim"><?= t('The text is the same.') ?></p>
    <?php else: ?><p class="qm-dim"><?= $f['patch'] === null ? t('This file is not text, or it is too long to compare here.') : t('Too long for this page.') ?></p><?php endif ?>
    <?php if (isset($package_id) && $f['change'] !== 'gone'): ?><p><?= $qm->link(t('Open the whole file'), 'file', ['package_id' => $package_id, 'path' => $f['path'], 'version' => $number]) ?></p><?php endif ?>
</details>
<?php endforeach ?>
