<?php $qm = $this->quartermaster; ?>
<div class="qm" data-qm-page="computers">
<?= $this->render('Quartermaster:parts/head', ['heading' => t('My computers'), 'tab' => $tab, 'waits' => $waits, 'sub' => t('Each one asks this Kanboard now and then. This page shows what it last said.')]) ?>
<?php if ($invite !== null): ?>
<section class="qm-card qm-answer"><h3><?= t('Connect the computer') ?></h3>
    <p><?= t('Run this on it, with Node 20 or newer. The code works once, for ten minutes.') ?></p>
    <pre class="qm-code">curl -fsSL "<?= $qm->raw($base) ?>?quartermaster=client" -o quartermaster.mjs
node quartermaster.mjs enrol <?= $qm->raw($base) ?> <?= $qm->raw($invite['code']) ?></pre>
    <p class="qm-dim"><?= t('Beige Code connects by itself: turn on its Skills add-on instead.') ?></p>
</section>
<?php endif ?>
<?php if ($devices === []): ?><div class="qm-card qm-none"><p><?= t('No computer is connected yet.') ?></p></div><?php endif ?>
<?php foreach ($devices as $d): $some = array_values(array_filter($d['packages'], static fn (array $p): bool => $p['state'] !== 'current' || $p['attention'] !== [])); $good = array_values(array_filter($d['packages'], static fn (array $p): bool => $p['state'] === 'current' && $p['attention'] === [])); ?>
<section class="qm-card" data-qm-device="<?= $d['device_id'] ?>">
    <div class="qm-row"><h3><?= $qm->raw($d['name']) ?></h3>
        <?php if ($d['unseen']): ?><?= $qm->chip('unseen') ?><?php elseif ($d['seen_at'] === 0): ?><?= $qm->chip('behind', t('never asked yet')) ?><?php elseif ($d['in_step']): ?><?= $qm->chip('current') ?><?php else: ?><?php foreach ((array) $d['counts'] as $state => $n): if ($state !== 'current'): ?><?= $qm->chip($state, $n.' '.$qm->word($state)) ?><?php endif; endforeach ?><?php if (array_diff_key((array) $d['counts'], ['current' => 1]) === []): ?><?= $qm->chip('behind') ?><?php endif ?><?php endif ?></div>
    <p class="qm-dim"><?= $qm->raw($d['platform']) ?><?= $d['platform'] === '' ? '' : ' · ' ?><?= t('last heard') ?> <?= $qm->time($d['seen_at']) ?><?= $d['client'] === '' ? '' : ' · '.t('client %s', $d['client']) ?></p>
    <?php foreach ($d['warnings'] as $warning): ?><p class="qm-note" data-tone="busy"><?= $qm->icon('warn') ?><span><?= $qm->raw(is_array($warning) ? ($warning['text'] ?? '') : (string) $warning) ?></span></p><?php endforeach ?>
    <?php if ($some !== []): ?><ul class="qm-lines"><?php foreach ($some as $p): ?>
        <li><span><b><?= $qm->link($qm->raw($p['name']), 'package', ['package_id' => $p['package_id']]) ?></b> <?= $qm->chip($p['state']) ?><?= $p['project'] === '' ? '' : ' <small>'.$qm->raw($p['project']).'</small>' ?><br><small><?= $p['note'] === '' ? $qm->means($p['state']) : $qm->raw($p['note']) ?><?php if ($p['offered'] > 0 && $p['state'] === 'waiting'): ?> <?= $qm->link(t('Look at version %d', $p['offered']), 'decide', ['package_id' => $p['package_id'], 'version' => $p['offered']]) ?><?php endif ?></small>
        <?php foreach ($p['attention'] as $place): ?><br><small><?= $qm->agent((string) ($place['agent'] ?? '')) ?>: <?= $qm->word((string) ($place['state'] ?? '')) ?><?= ($place['note'] ?? '') === '' ? '' : ', '.$qm->raw($place['note']) ?></small><?php endforeach ?></span></li>
    <?php endforeach ?></ul><?php endif ?>
    <?php if ($good !== []): ?><details><summary><?= count($good) === 1 ? t('1 package is current') : t('%d packages are current', count($good)) ?></summary><p><?= implode(', ', array_map(static fn (array $p): string => $qm->raw($p['name']).' '.$p['version'], $good)) ?></p></details><?php endif ?>
    <?php if (!$agent): ?><details class="qm-more"><summary><?= t('Rename or sign out') ?></summary>
        <?= $qm->form('rename', ['device_id' => $d['device_id']], 'class="qm-inline"') ?><label><span class="qm-vh"><?= t('Name') ?></span><input type="text" name="name" value="<?= $qm->raw($d['name']) ?>" maxlength="80" required></label> <button type="submit" class="btn"><?= t('Rename') ?></button></form>
        <?= $qm->button(t('Sign out'), 'revoke', ['device_id' => $d['device_id']], 'btn btn-red', t('Sign out %s', $d['name'])) ?>
    </details><?php endif ?>
</section>
<?php endforeach ?>
<?php if (!$agent): ?>
<section class="qm-card"><h3><?= t('Connect a computer') ?></h3>
    <?= $qm->form('invite', [], 'class="qm-inline"') ?><label><?= t('Its name') ?> <input type="text" name="name" maxlength="80" placeholder="<?= t('Laptop') ?>"></label> <button type="submit" class="btn btn-blue"><?= t('Make a code') ?></button></form>
</section>
<?php endif ?>
<?php if ($admin): ?><details class="qm-more"><summary><?= t('When a computer counts as unseen') ?></summary><?= $qm->form('quiet', [], 'class="qm-inline"') ?><label><?= t('Hours without a word') ?> <input type="number" name="hours" min="1" max="8760" value="<?= $quiet_hours ?>" required></label> <button type="submit" class="btn"><?= t('Save') ?></button></form></details><?php endif ?>
</div>
