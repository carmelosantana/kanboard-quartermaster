<?php $qm = $this->quartermaster; $r = $proposal; $id = ['proposal_id' => $r['id']]; $runs = \Kanboard\Plugin\Quartermaster\Model\Risks::running($r['new_risks']); ?>
<div class="qm" data-qm-page="proposal">
<?= $this->render('Quartermaster:parts/head', ['heading' => $r['title'], 'tab' => $tab, 'waits' => $waits, 'sub' => $qm->link($qm->raw($r['package']), 'package', ['package_id' => $r['package_id']]).' · '.t('a suggestion by %s', $r['author'].($r['by_agent'] ? ' ('.t('agent').')' : '')).($r['device'] === '' ? '' : ', '.t('from the computer %s', $r['device'])).', '.$qm->time($r['created_at']).' '.$qm->chip($r['state'])]) ?>
<?php if ($r['note'] !== ''): ?><p><?= $qm->raw($r['note']) ?></p><?php endif ?>
<?php if ($r['on_old_version']): ?><p class="qm-note" data-tone="busy"><?= $qm->icon('clock') ?><span><?= t('It was made on version %d. The newest is %d.', $r['base'], $r['newest']) ?> <?= $r['conflicts'] === [] ? t('Nobody changed the same files.') : t('These files changed on both sides: %s', implode(', ', $r['conflicts'])) ?></span></p><?php endif ?>
<?php if ($runs !== []): ?><section class="qm-card"><h3><?= count($runs) === 1 ? t('1 new thing can run') : t('%d new things can run', count($runs)) ?></h3><?= $this->render('Quartermaster:parts/risks', ['risks' => $runs]) ?></section><?php endif ?>
<section class="qm-card"><h3><?= t('What changes') ?></h3><?= $this->render('Quartermaster:parts/changes', ['files' => $r['files']]) ?></section>
<?php if ($r['owner'] === 'git' && $r['patches'] !== []): ?>
<section class="qm-card"><h3><?= t('Bring it into Git') ?></h3>
    <p><?= t('Git owns this package. Run this on a computer with the checkout. It writes a branch, and you push it yourself.') ?></p>
    <pre class="qm-code">quartermaster propose <?= $r['id'] ?> --into ~/path/to/checkout</pre>
    <p><?= t('Or save a patch below and use git apply.') ?> <?= t('The suggestion closes by itself when the change arrives from the repository.') ?></p>
    <?php foreach ($r['patches'] as $patch): ?>
    <details><summary><?= $qm->raw($patch['repo'] === '' ? t('The repository') : $patch['repo']) ?><?php if ($patch['commit'] !== ''): ?> <code><?= substr($patch['commit'], 0, 10) ?></code><?php endif ?><?php if ($patch['copied']): ?> <small><?= t('these files are copies from there') ?></small><?php endif ?></summary><pre class="qm-code"><?= $qm->raw($patch['patch']) ?></pre></details>
    <?php endforeach ?>
</section>
<?php endif ?>
<?php if ($r['may_decide'] || $r['may_withdraw']): ?><div class="qm-acts">
    <?php if ($r['may_decide'] && $r['owner'] === 'board' && $r['conflicts'] === []): ?><?= $qm->button(t('Take it over as a new version'), 'takeSuggestion', $id, 'btn btn-blue') ?><?php endif ?>
    <?= $qm->form('declineSuggestion', $id, 'class="qm-inline"') ?><label><span class="qm-vh"><?= t('Why?') ?></span><input type="text" name="reason" maxlength="300" placeholder="<?= t('Why? (optional)') ?>"></label> <button type="submit" class="btn"><?= $r['may_withdraw'] ? t('Withdraw it') : t('Decline') ?></button></form>
</div><?php endif ?>
</div>
