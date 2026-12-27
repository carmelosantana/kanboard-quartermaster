<?php $qm = $this->quartermaster; ?>
<div class="qm" data-qm-page="index">
<?= $this->render('Quartermaster:parts/head', ['heading' => t('Skills'), 'tab' => $tab, 'waits' => $waits, 'sub' => t('What your agents can do, in one place.'), 'buttons' => $places === [] ? '' : $qm->link($qm->icon('plus').t('Add skills'), 'add', [], 'btn btn-blue')]) ?>
<form method="get" class="qm-search" role="search">
    <input type="hidden" name="controller" value="QuartermasterController"><input type="hidden" name="action" value="index"><input type="hidden" name="plugin" value="Quartermaster">
    <input type="search" name="search" value="<?= $qm->raw($search) ?>" placeholder="<?= t('Name, skill or words') ?>" aria-label="<?= t('Search skills') ?>">
    <button type="submit" class="btn"><?= t('Search') ?></button>
</form>
<?php if ($packages === []): ?>
<div class="qm-card qm-none">
    <p><?= $search !== '' ? t('Nothing has these words.') : t('There are no skills here yet.') ?></p>
    <?php if ($search === '' && $places !== []): ?><p><?= $qm->link(t('Add the first one'), 'add', [], 'btn') ?></p><?php endif ?>
</div>
<?php else: ?>
<ul class="qm-list">
    <?php foreach ($packages as $p): ?>
    <li class="qm-card">
        <div class="qm-row">
            <h3><?= $qm->link($qm->raw($p['name']), 'package', ['package_id' => $p['id']]) ?></h3>
            <?= $p['released'] === 0 ? $qm->chip('saved') : $qm->chip('released', t('version %d', $p['released'])) ?>
            <?php if ($p['released'] > 0 && $p['head'] > $p['released']): ?><?= $qm->chip('saved', t('version %d is not released', $p['head'])) ?><?php endif ?>
            <?php if ($p['trouble'] !== ''): ?><?= $qm->chip('failed', t('source has a problem')) ?><?php endif ?>
        </div>
        <?php if ($p['about'] !== ''): ?><p class="qm-about"><?= $qm->raw(mb_strimwidth($p['about'], 0, 260, '…')) ?></p><?php endif ?>
        <p class="qm-dim"><?= count($p['skills']) === 1 ? t('1 skill') : t('%d skills', count($p['skills'])) ?> · <?= $p['project_id'] === 0 ? t('for the whole Kanboard') : $qm->raw($p['project']) ?> · <?= $p['owner'] === 'git' ? t('from %s', $p['source']['label']) : t('edited here') ?> · <?= $qm->time($p['updated_at']) ?></p>
    </li>
    <?php endforeach ?>
</ul>
<?php endif ?>
</div>
