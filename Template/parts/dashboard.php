<?php $waits = $this->quartermaster->waits((int) $user['id']); ?>
<?php if ($waits > 0): ?>
<p class="qm qm-line"><?= $this->quartermaster->icon('ask') ?> <?= $waits === 1 ? t('1 new version of your skills waits for your yes.') : t('%d new versions of your skills wait for your yes.', $waits) ?> <?= $this->quartermaster->link(t('Look at it'), 'waiting') ?></p>
<?php endif ?>
