<?php
/** The top of every page. $heading is text, $sub is markup. */
$qm = $this->quartermaster;
$links = ['index' => ['th-large', t('Skills')], 'waiting' => ['user-o', t('My skills')], 'project' => ['folder-o', t('Project skills')]];
if ($projects === []) { unset($links['project']); }
?>
<div class="qm-heading" id="qm-top">
    <div><h2><?= $qm->e($heading) ?></h2><?php if (($sub ?? '') !== ''): ?> <span class="qm-muted"><?= $sub ?></span><?php endif ?></div>
    <nav aria-label="<?= t('Skills pages') ?>"><?php foreach ($links as $id => [$icon, $label]): if ($id !== $page): ?>
        <?= $qm->link($qm->icon($icon).' '.$label.($id === 'waiting' && $waits > 0 ? ' <b class="qm-n" aria-label="'.($waits === 1 ? t('1 waits for your answer') : t('%d wait for your answer', $waits)).'">'.$waits.'</b>' : ''), $id, $id === 'project' ? ['project_id' => array_key_first($projects)] : []) ?>
    <?php endif; endforeach ?></nav>
</div>
