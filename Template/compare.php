<?php
$qm = $this->quartermaster; $p = $package; $id = ['package_id' => $p['id']]; [$from, $to] = [$difference['from'], $difference['to']];
$release = $p['may_manage'] && !$p['is_agent'] && $version['state'] === 'saved' && $to > $p['released'];
$title = $release ? t('Release %s v%d?', $p['name'], $to) : ($from === 0 ? t('%s v%d', $p['name'], $to) : t('Compare versions'));
?>
<div class="qm" data-qm-page="compare">
<?= $this->render('Quartermaster:parts/head', ['heading' => $p['name'], 'page' => '', 'waits' => $waits, 'projects' => $projects, 'sub' => $qm->link(t('Back to the package'), 'package', $id)]) ?>
<section class="panel" data-qm-part data-title="<?= $qm->raw($title) ?>">
    <p><?= $qm->raw($version['author']) ?><?= $version['by_agent'] ? ' ('.t('agent').')' : '' ?> · <?= $qm->time($version['created_at']) ?><?= $version['note'] === '' ? '' : ' · '.$qm->raw($version['note']) ?></p>
    <form method="get" data-slot="toolbar" class="qm-between" data-qm-reload>
        <input type="hidden" name="controller" value="QuartermasterController"><input type="hidden" name="action" value="compare"><input type="hidden" name="plugin" value="Quartermaster"><input type="hidden" name="package_id" value="<?= $p['id'] ?>"><?php foreach ($back as $name => $value): ?><input type="hidden" name="<?= $name ?>" value="<?= $value ?>"><?php endforeach ?>
        <?php foreach (['from' => t('From'), 'to' => t('To')] as $name => $label): ?><label><?= $label ?> <select name="<?= $name ?>"><?php if ($name === 'from'): ?><option value="0"><?= t('Empty') ?></option><?php endif ?><?php foreach ($versions as $v): ?><option value="<?= $v['number'] ?>"<?= $v['number'] === $difference[$name] ? ' selected' : '' ?>>v<?= $v['number'] ?></option><?php endforeach ?></select></label><?php endforeach ?>
        <button type="submit" class="btn" data-qm-plain><?= t('Compare') ?></button>
    </form>
    <?= $this->render('Quartermaster:parts/news', ['files' => $difference['files'], 'risks' => $difference['new_risks'], 'package_id' => $p['id'], 'number' => $to]) ?>
    <?php if ($release): ?><?= $qm->form('release', $id + ['version' => $to] + $back, 'class="qm-foot"') ?><p><?= t('People who follow releases are asked for v%d. Pinned versions stay put. Only text updates can be automatic.', $to) ?></p><div data-slot="toolbar"><button type="submit" class="btn btn-primary"><?= t('Release v%d', $to) ?></button><a href="<?= $qm->href('package', $id) ?>" class="btn" data-qm-close><?= t('Not now') ?></a></div></form><?php endif ?>
</section>
</div>
