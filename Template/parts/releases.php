<?php $qm = $this->quartermaster; ?>
<ul class="qm-lines qm-card"><?php foreach ($releases as $r): $id = ['package_id' => $r['package_id']]; ?>
    <li data-qm-release="<?= $r['package_id'] ?>"><span><b><?= $qm->link($qm->raw($r['package']), 'package', $id) ?></b> <?= t('version %d', $r['number']) ?><?= $r['note'] === '' ? '' : ': '.$qm->raw($r['note']) ?><br><small><?= $qm->raw($r['author']) ?><?= $r['by_agent'] ? ' ('.t('agent').')' : '' ?>, <?= $qm->time($r['created_at']) ?>. <?= $qm->counted($r['new_risks'], $r['new_files']) ?></small></span>
    <span class="qm-acts"><?= $qm->link(t('What changes'), 'compare', $id + ['from' => $r['released'], 'to' => $r['number']], 'btn') ?><?php if (!$agent): ?> <?= $qm->button(t('Release'), 'release', $id + ['version' => $r['number'], 'back' => $back, 'target' => $target], 'btn', t('Release %s version %d', $r['package'], $r['number'])) ?><?php endif ?></span></li>
<?php endforeach ?></ul>
