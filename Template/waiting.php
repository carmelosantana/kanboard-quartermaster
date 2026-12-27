<?php $qm = $this->quartermaster; ?>
<div class="qm" data-qm-page="waiting">
<?= $this->render('Quartermaster:parts/head', ['heading' => t('Waiting for me'), 'tab' => $tab, 'waits' => $waits, 'sub' => t('Nothing is installed without your yes.')]) ?>
<?php if ($packages === [] && $releases === [] && $proposals === []): ?><div class="qm-card qm-none"><p><?= t('Nothing waits for you.') ?></p></div><?php endif ?>
<?php if ($packages !== []): ?>
<section><h3><?= t('Skills for your computers') ?></h3>
<?= $agent ? '' : $qm->form('accept') ?>
<ul class="qm-list">
    <?php foreach ($packages as $a): $new = \Kanboard\Plugin\Quartermaster\Model\Risks::running($a['new_risks']); $words = count($a['new_risks']) - count($new); ?>
    <li class="qm-card">
        <div class="qm-row">
            <?php if ($agent): ?><h4><?= $qm->raw($a['name']) ?></h4><?php else: ?><label class="qm-check"><input type="checkbox" name="yes[<?= $a['package_id'] ?>-<?= $a['version'] ?>]" value="<?= $a['tree'] ?>"> <b><?= $qm->raw($a['name']) ?></b></label><?php endif ?>
            <span class="qm-dim"><?= $a['have'] === 0 ? t('version %d, new for you', $a['version']) : t('version %d, you have %d', $a['version'], $a['have']) ?></span>
            <?php if ($a['required']): ?><?= $qm->chip('waiting', t('required')) ?><?php endif ?>
        </div>
        <?php if ($a['note'] !== '' || $a['about'] !== ''): ?><p><?= $qm->raw(mb_strimwidth($a['note'] !== '' ? $a['note'] : $a['about'], 0, 260, '…')) ?></p><?php endif ?>
        <?php foreach ($a['new_origin'] as $origin): ?><p class="qm-bad"><?= $qm->raw($origin) ?></p><?php endforeach ?>
        <p><?= $new !== [] ? '<b>'.(count($new) === 1 ? t('1 new thing can run.') : t('%d new things can run.', count($new))).'</b>' : ($a['text_only'] ? t('Text only.') : t('Nothing new that can run.')) ?>
            <?php if ($words > 0): ?><?= $words === 1 ? t('1 new command, address or folder in the text.') : t('%d new commands, addresses or folders in the text.', $words) ?><?php endif ?></p>
        <?php if ($a['new_risks'] !== []): ?><details><summary><?= t('Show them') ?></summary><?= $this->render('Quartermaster:parts/risks', ['risks' => $a['new_risks']]) ?></details><?php endif ?>
        <p class="qm-dim"><?= $a['project'] === '' ? '' : $qm->raw($a['project']).' · ' ?><?= t('by %s', $a['author']) ?><?= $a['by_agent'] ? ' ('.t('agent').')' : '' ?>, <?= t('released by %s', $a['released_by']) ?> · <?= $qm->link(t('Read all of it, or say no'), 'decide', ['package_id' => $a['package_id'], 'version' => $a['version']]) ?></p>
    </li>
    <?php endforeach ?>
</ul>
<?php if (!$agent): ?><p class="qm-acts"><button type="submit" class="btn btn-blue"><?= t('Say yes to the chosen ones') ?></button> <span class="qm-dim"><?= t('Whether a package updates by itself stays as it is.') ?></span></p></form><?php endif ?>
</section>
<?php endif ?>
<?php if ($releases !== []): ?><section><h3><?= t('To release') ?></h3><?= $this->render('Quartermaster:parts/releases', ['releases' => $releases, 'back' => 'waiting', 'target' => 0, 'agent' => $agent]) ?></section><?php endif ?>
<?php if ($proposals !== []): ?><section><h3><?= t('Suggestions') ?></h3><?= $this->render('Quartermaster:parts/proposals', ['proposals' => $proposals]) ?></section><?php endif ?>
</div>
