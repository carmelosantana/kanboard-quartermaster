<?php /** Things that run and things the text tells an agent, by kind. $new marks what is new. */ $qm = $this->quartermaster; ?>
<ul class="qm-risks">
    <?php foreach ($qm->kinds($risks) as $kind => $list): ?>
    <li>
        <b><?= $qm->kind($kind) ?></b>
        <ul>
            <?php foreach (array_slice($list, 0, 12) as $r): ?>
            <li><?php if ($r['what'] !== ''): ?><code><?= $qm->raw($r['what']) ?></code> <small><?= t('in') ?> <?= $qm->raw($r['path']) ?></small><?php else: ?><code><?= $qm->raw($r['path']) ?></code><?php endif ?><?php if ($r['new'] ?? false): ?> <em><?= t('new') ?></em><?php endif ?></li>
            <?php endforeach ?>
        </ul>
        <?php if (count($list) > 12): ?>
        <details><summary><?= t('%d more', count($list) - 12) ?></summary><ul>
            <?php foreach (array_slice($list, 12) as $r): ?><li><code><?= $qm->raw($r['what'] !== '' ? $r['what'] : $r['path']) ?></code><?php if ($r['what'] !== ''): ?> <small><?= t('in') ?> <?= $qm->raw($r['path']) ?></small><?php endif ?></li><?php endforeach ?>
        </ul></details>
        <?php endif ?>
    </li>
    <?php endforeach ?>
</ul>
