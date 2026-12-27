<?php $qm = $this->quartermaster; ?>
<ul class="qm-lines qm-card"><?php foreach ($proposals as $r): ?>
    <li><span><b><?= $qm->link($qm->raw($r['title']), 'proposal', ['proposal_id' => $r['id']]) ?></b> <?= $qm->chip($r['state']) ?><?php if ($r['on_old_version']): ?> <?= $qm->chip('behind', t('made on version %d, now %d', $r['base'], $r['newest'])) ?><?php endif ?><br><small><?= $qm->raw($r['package']) ?>, <?= $qm->raw($r['author']) ?><?= $r['by_agent'] ? ' ('.t('agent').')' : '' ?><?= $r['device'] === '' ? '' : ', '.t('from the computer %s', $r['device']) ?>, <?= $qm->time($r['created_at']) ?></small></span></li>
<?php endforeach ?></ul>
