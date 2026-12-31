<?php $waits = $this->quartermaster->waits((int) $user['id']); ?>
<?php if ($waits > 0): ?>
<p class="qm qm-line"><?= $this->quartermaster->icon('graduation-cap') ?> <?= $waits === 1 ? t('1 new version of your skills waits for your answer.') : t('%d new versions of your skills wait for your answer.', $waits) ?> <?= $this->quartermaster->link(t('Look at it'), 'waiting') ?></p>
<?php endif ?>
