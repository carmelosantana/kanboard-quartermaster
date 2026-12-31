<?php
/** Changed files, line by line. $package_id and $number say where the whole file is; without them there is no link. */
$qm = $this->quartermaster;
$files = $qm->fits($files);
$open = count($files) <= 8;
$words = ['added' => t('Added'), 'changed' => t('Changed'), 'gone' => t('Deleted')];
?>
<div data-qm-files>
<?php if ($files === []): ?><p class="qm-muted"><?= t('These files are identical.') ?></p><?php endif ?>
<?php foreach ($files as $f): ?>
<details class="qm-diff"<?= $open && $f['shown'] ? ' open' : '' ?>>
    <summary><b><?= $words[$f['change']] ?></b> <span><?= $qm->raw($f['path']) ?></span><?php if ($f['change'] !== 'gone' && $f['executable'] !== $f['was_executable']): ?> <?= $qm->pill($f['executable'] ? t('May run now') : t('May not run any more'), 'warning') ?><?php endif ?></summary>
    <?php if ($f['shown'] && $f['patch'] !== ''): ?><?= $qm->patch($f['patch']) ?>
    <?php elseif ($f['shown']): ?><p class="qm-muted"><?= t('The text is the same.') ?></p>
    <?php else: ?><p class="qm-muted"><?= $f['patch'] === null ? t('This file is not text, or it is too long to compare here.') : t('Too long for this page.') ?></p><?php endif ?>
    <?php if (isset($package_id) && $f['change'] !== 'gone'): ?><p class="qm-meta"><?= $qm->link(t('Open the whole file'), 'file', ['package_id' => $package_id, 'path' => $f['path'], 'version' => $number]) ?></p><?php endif ?>
</details>
<?php endforeach ?>
</div>
