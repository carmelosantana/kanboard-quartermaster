<?php $qm = $this->quartermaster; ?>
<div class="qm-head">
    <div>
        <h2><?= $qm->e($heading) ?></h2>
        <?php if (($sub ?? '') !== ''): ?><p class="qm-sub"><?= $sub ?></p><?php endif ?>
    </div>
    <?php if (($buttons ?? '') !== ''): ?><div class="qm-acts"><?= $buttons ?></div><?php endif ?>
</div>
<?php if (isset($tab)): ?>
<nav class="qm-tabs" aria-label="<?= t('Skills') ?>">
    <?php foreach (['index' => t('Library'), 'waiting' => t('Waiting for me'), 'computers' => t('My computers')] as $id => $label): ?>
    <a href="<?= $qm->href($id) ?>"<?= $id === $tab ? ' aria-current="page"' : '' ?>><?= $label ?><?php if ($id === 'waiting' && $waits > 0): ?> <b class="qm-n"><?= $waits ?></b><?php endif ?></a>
    <?php endforeach ?>
</nav>
<?php endif ?>
