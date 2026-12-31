<?php
/** What runs, and what the text tells an agent, by kind. $most is how many of a kind are shown at once. */
$qm = $this->quartermaster; $most ??= 8;
$line = static fn (array $r): string => '<span><code>'.$qm->raw($r['what'] !== '' ? $r['what'] : $r['path']).'</code>'.($r['what'] !== '' ? ' <small>'.t('in').' '.$qm->raw($r['path']).'</small>' : '').(($r['new'] ?? false) ? ' <em>'.t('new').'</em>' : '').'</span>';
?>
<div class="qm-warnings">
    <?php foreach ($qm->kinds($risks) as $kind => $list): [$icon, $label, $means] = $qm->kind($kind); ?>
    <div><b><?= $qm->icon($icon) ?> <span><?= $label ?><?php if ($means !== ''): ?> <small><?= $means ?></small><?php endif ?></span></b>
        <div><?= implode("\n", array_map($line, array_slice($list, 0, $most))) ?>
        <?php if (count($list) > $most): ?><details><summary><?= t('%d more', count($list) - $most) ?></summary><?= implode("\n", array_map($line, array_slice($list, $most))) ?></details><?php endif ?></div></div>
    <?php endforeach ?>
</div>
