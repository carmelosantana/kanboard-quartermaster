<?php /** Open proposals. $named says which package each is for. */ $qm = $this->quartermaster; $named ??= true; ?>
<div class="panel qm-list"><?php foreach ($proposals as $r): ?>
    <div class="qm-row qm-history" data-qm="proposal"><div><strong><?= $named ? $qm->raw($r['package']).': ' : '' ?><?= $qm->raw($r['title']) ?></strong>
        <div class="qm-meta"><?= $qm->raw($r['author']) ?><?= $r['by_agent'] ? ' ('.t('agent').')' : '' ?><?= $r['device'] === '' ? '' : ', '.t('from the computer %s', $r['device']) ?> · <?= $r['on_old_version'] ? t('From v%d, now v%d', $r['base'], $r['newest']) : t('From v%d', $r['base']) ?> · <?= $qm->time($r['created_at']) ?> · <?= $r['owner'] === 'git' ? t('Waiting for Git') : t('Needs review') ?></div></div>
        <?= $qm->look(t('View proposal'), 'proposal', ['proposal_id' => $r['id']], 'btn', t('View the proposal "%s"', $r['title'])) ?></div>
<?php endforeach ?></div>
