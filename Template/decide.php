<?php $qm = $this->quartermaster; ?>
<div class="qm" data-qm-page="decide">
<?= $this->render('Quartermaster:parts/head', ['heading' => $package['name'], 'page' => '', 'waits' => $waits, 'projects' => $projects, 'sub' => $qm->owner($package['owner'])]) ?>
<div data-qm-part data-title="<?= t('Review %s v%d', $package['name'], $number) ?>">
<?php if ($ask === null): ?><div data-slot="empty"><?= $qm->icon('check-circle-o') ?><h3><?= t('Nothing to answer') ?></h3><p><?= t('Version %d is not offered to you, or a newer one took its place.', $number) ?></p><p><?= $qm->link(t('See what waits'), 'waiting', [], 'btn') ?></p></div>
<?php else: ?><?= $this->render('Quartermaster:parts/offer', ['a' => $ask, 'agent' => $agent, 'difference' => $difference]) ?><?php endif ?>
</div>
</div>
