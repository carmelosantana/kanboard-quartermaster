<?php $qm = $this->quartermaster; $p = $package; $id = ['package_id' => $p['id']]; ?>
<div class="qm" data-qm-page="compare">
<?= $this->render('Quartermaster:parts/head', ['heading' => $difference['from'] === 0 ? t('Version %d', $difference['to']) : t('Version %d and version %d', $difference['from'], $difference['to']), 'tab' => $tab, 'waits' => $waits, 'sub' => $qm->link($qm->raw($p['name']), 'package', $id).' · '.$qm->raw($version['author']).($version['by_agent'] ? ' ('.t('agent').')' : '').', '.$qm->time($version['created_at']).($version['note'] === '' ? '' : ' · '.$qm->raw($version['note']))]) ?>
<form method="get" class="qm-search">
    <input type="hidden" name="controller" value="QuartermasterController"><input type="hidden" name="action" value="compare"><input type="hidden" name="plugin" value="Quartermaster"><input type="hidden" name="package_id" value="<?= $p['id'] ?>">
    <?php foreach (['from' => t('From'), 'to' => t('To')] as $name => $label): ?><label><?= $label ?> <select name="<?= $name ?>"><?php if ($name === 'from'): ?><option value="0"><?= t('nothing') ?></option><?php endif ?><?php foreach ($versions as $v): ?><option value="<?= $v['number'] ?>"<?= $v['number'] === $difference[$name] ? ' selected' : '' ?>><?= t('version %d', $v['number']) ?></option><?php endforeach ?></select></label><?php endforeach ?>
    <button type="submit" class="btn"><?= t('Compare') ?></button>
</form>
<?php if ($difference['new_risks'] !== []): ?><section class="qm-card"><h3><?= t('New in it') ?></h3><p><?= $qm->news($difference['new_risks']) ?></p><?= $this->render('Quartermaster:parts/risks', ['risks' => $difference['new_risks']]) ?></section><?php endif ?>
<section class="qm-card"><h3><?= t('Files') ?> <small><?= count($difference['files']) ?></small></h3><?= $this->render('Quartermaster:parts/changes', ['files' => $difference['files'], 'package_id' => $p['id'], 'number' => $difference['to']]) ?></section>
<?php if ($p['may_manage'] && !$p['is_agent'] && $version['state'] === 'saved' && $version['number'] > $p['released']): ?><p class="qm-acts"><?= $qm->button(t('Release version %d', $version['number']), 'release', $id + ['version' => $version['number']], 'btn btn-blue') ?> <span class="qm-dim"><?= t('Everyone who has this package is asked.') ?></span></p><?php endif ?>
</div>
