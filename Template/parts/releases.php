<?php /** Drafts this person may release. */ $qm = $this->quartermaster; ?>
<?php foreach ($releases as $r): $id = ['package_id' => $r['package_id']]; ?>
<section class="qm-scout" data-slot="callout" data-tone="info" data-qm-release="<?= $r['package_id'] ?>">
    <div class="qm-row"><div>
        <div class="qm-meta"><?= $qm->icon('comment-o') ?> <?= t('%s saved v%d', $r['author'].($r['by_agent'] ? ' ('.t('agent').')' : ''), $r['number']) ?> · <?= $qm->time($r['created_at']) ?></div>
        <h4><?= $qm->link($qm->raw($r['package']), 'package', $id) ?></h4>
        <p><?= $r['note'] === '' ? '' : $qm->raw($r['note']).' · ' ?><?= $qm->counted($r['new_risks'], $r['new_files']) ?></p></div>
    <?= $qm->look(t('Review draft').' '.$qm->icon('angle-right'), 'compare', $id + ['from' => $r['released'], 'to' => $r['number'], 'back' => $back, 'target' => $target], 'btn', t('Review draft of %s', $r['package'])) ?></div>
</section>
<?php endforeach ?>
