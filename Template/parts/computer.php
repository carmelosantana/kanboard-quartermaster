<?php
/** One computer, as QuartermasterHelper::computers() gives it: what needs care first, then agent by agent. */
$qm = $this->quartermaster;
$first = $d['by_agent'][0] ?? null;
$row = $first['rows'][0] ?? null;
$id = ['device_id' => $d['device_id']];
$laptop = preg_match('/laptop|book/i', $d['name']) === 1;
// The board never reaches into a computer, so what helps there is a line to run there.
$fix = static fn (array $r): array => match ($r['state']) {
    'conflict', 'edited' => [t('Send the changes as a proposal, or put the released copy back. A copy of yours is kept.'), 'quartermaster propose '.$r['name'], 'quartermaster restore '.$r['name']],
    'failed' => [t('Then try again:'), 'quartermaster sync'],
    default => [''],
};
?>
<article class="panel qm-device" data-qm="device" data-id="<?= $d['device_id'] ?>" data-state="<?= $d['state'] ?>">
    <div class="qm-row"><h4><?= $qm->icon($laptop ? 'laptop' : 'desktop') ?> <?= $qm->raw($d['name']) ?></h4><?= $qm->state($d['state'], $d['word']) ?></div>
    <div class="qm-meta"><?= $d['platform'] === '' ? '' : $qm->raw($d['platform']).' · ' ?><?= $d['client'] === '' ? '' : t('client %s', $d['client']).' · ' ?><?= $qm->time($d['seen_at']) ?><?= $d['may_push'] ? ' · '.t('may send packages from Git') : '' ?></div>
    <?php foreach ($d['warnings'] as $warning): ?><div data-slot="callout" data-tone="warning"><?= $qm->raw(is_array($warning) ? ($warning['text'] ?? '') : (string) $warning) ?></div><?php endforeach ?>
    <?php if ($d['unseen']): ?><p><?= $qm->means('unseen') ?></p>
    <?php elseif ($row !== null && $row['state'] !== 'current'): ?><p><b><?= $qm->agent($first['agent']) ?> · <?= $qm->raw($row['name']) ?></b><br><?= $row['note'] === '' ? $qm->means($row['state']) : $qm->raw($row['note']) ?></p><?php endif ?>
    <details data-qm-keep="device-<?= $d['device_id'] ?>"><summary><?= $d['by_agent'] === [] ? t('No agent reported yet') : $qm->next($d['state']).' · '.$qm->count(count($d['by_agent']), '1 agent', '%d agents') ?></summary>
        <?php foreach ($d['by_agent'] as $a): ?>
        <details class="qm-agent"><summary><span><?= $qm->agent($a['agent']) ?></span> <?= $qm->state($a['state']) ?></summary>
            <?php if ($a['rows'] === []): ?><p class="qm-muted"><?= t('No package is meant for it.') ?></p><?php endif ?>
            <?php foreach ($a['rows'] as $r): $help = $fix($r); $to = $r['wanted'] > 0 ? $r['wanted'] : $r['offered']; ?>
            <div class="qm-record"><div><?= $qm->link($qm->raw($r['name']), 'package', ['package_id' => $r['package_id']]) ?><?= $r['project'] === '' ? '' : ' <small>'.$qm->raw($r['project']).'</small>' ?> · <?= $r['version'] > 0 ? 'v'.$r['version'] : '' ?><?= $r['version'] > 0 && $to > 0 && $to !== $r['version'] ? ' → ' : '' ?><?= $to > 0 && $to !== $r['version'] ? 'v'.$to : '' ?> <?= $qm->state($r['state']) ?></div>
                <?php if ($r['state'] !== 'current'): ?><p><?= $r['note'] === '' ? $qm->means($r['state']) : $qm->raw($r['note']) ?><?php if ($r['state'] === 'waiting' && $r['offered'] > 0): ?> <?= $qm->look(t('Review v%d', $r['offered']), 'decide', ['package_id' => $r['package_id'], 'version' => $r['offered']], '') ?><?php endif ?></p>
                <?php if ($help[0] !== ''): ?><p class="qm-muted"><?= $help[0] ?></p><pre class="qm-code"><?= $qm->raw(implode("\n", array_slice($help, 1))) ?></pre><?php endif ?><?php endif ?></div>
            <?php endforeach ?>
        </details>
        <?php endforeach ?>
        <?php if (!$agent): ?><details class="qm-agent"><summary><span><?= t('Rename, allow or sign out') ?></span></summary>
            <?= $qm->form('rename', $id, 'data-slot="toolbar"') ?><input type="text" name="name" value="<?= $qm->raw($d['name']) ?>" maxlength="80" required aria-label="<?= t('Name') ?>"> <button type="submit" class="btn"><?= t('Rename') ?></button></form>
            <p class="qm-muted"><?= $d['may_push'] ? t('This computer may send new versions of the packages you manage from its Git checkouts. Each one waits for a release.') : t('Do you keep skills in a Git checkout there? Then this computer can send them here with "quartermaster push". Each version waits for a release.') ?></p>
            <div data-slot="toolbar"><?= $d['may_push'] ? $qm->button(t('Stop that'), 'letPush', $id + ['on' => 0], 'btn', t('Stop %s from sending packages', $d['name'])) : $qm->button(t('Let it send packages'), 'letPush', $id + ['on' => 1], 'btn', t('Let %s send packages', $d['name'])) ?>
            <?= $qm->button(t('Sign out'), 'revoke', $id, 'btn btn-red', t('Sign out %s', $d['name'])) ?></div>
        </details><?php endif ?>
    </details>
</article>
