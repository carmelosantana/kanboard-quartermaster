<?php $qm = $this->quartermaster; $r = $proposal; $id = ['proposal_id' => $r['id']]; ?>
<div class="qm" data-qm-page="proposal">
<?= $this->render('Quartermaster:parts/head', ['heading' => $r['package'], 'page' => '', 'waits' => $waits, 'projects' => $projects, 'sub' => $qm->link(t('Back to the package'), 'package', ['package_id' => $r['package_id']])]) ?>
<section class="panel" data-qm-part data-title="<?= $qm->raw(t('Proposal: %s', $r['title'])) ?>">
    <div class="qm-row"><h3><?= $qm->raw($r['title']) ?></h3><?= $qm->state($r['state']) ?></div>
    <p class="qm-meta"><?= t('A proposal by %s', $r['author'].($r['by_agent'] ? ' ('.t('agent').')' : '')) ?><?= $r['device'] === '' ? '' : ', '.t('from the computer %s', $r['device']) ?> · <?= t('From v%d', $r['base']) ?> · <?= $qm->time($r['created_at']) ?></p>
    <?php if ($r['note'] !== ''): ?><p><?= $qm->raw($r['note']) ?></p><?php endif ?>
    <?php if ($r['on_old_version']): ?><div data-slot="callout" data-tone="<?= $r['conflicts'] === [] ? 'info' : 'warning' ?>"><?= t('It was made on v%d. The newest is v%d.', $r['base'], $r['newest']) ?> <?= $r['conflicts'] === [] ? t('Nobody changed the same files.') : t('These files changed on both sides: %s', implode(', ', $r['conflicts'])) ?></div><?php endif ?>
    <?= $this->render('Quartermaster:parts/news', ['files' => $r['files'], 'risks' => $r['new_risks']]) ?>
    <?php if ($r['owner'] === 'git' && $r['patches'] !== []): ?>
    <h4><?= t('Bring it into Git') ?></h4>
    <p><?= t('Review and merge it in Git. Save a patch below and use git apply in a checkout.') ?> <?= t('The proposal closes by itself when the change arrives from the repository.') ?></p>
    <?php if ($r['device'] !== ''): ?><p><?= t('Or run this on the computer %s, where the change was made. It writes a branch into a checkout there, and you push it yourself.', $r['device']) ?></p>
    <pre class="qm-code">quartermaster propose <?= $qm->raw($r['package']) ?> --into ~/path/to/checkout</pre><?php endif ?>
    <?php foreach ($r['patches'] as $patch): ?>
    <details><summary><?= $qm->raw($patch['repo'] === '' ? t('The repository') : $patch['repo']) ?><?php if ($patch['commit'] !== ''): ?> <code><?= $qm->raw(substr($patch['commit'], 0, 10)) ?></code><?php endif ?><?php if ($patch['copied']): ?> <small><?= t('these files are copies from there') ?></small><?php endif ?></summary><?php if ($patch['too_large']): ?><p class="qm-muted"><?= t('This patch is too large to show. It is about these files:') ?> <?= $qm->raw(implode(', ', array_slice($patch['files'], 0, 50))) ?></p><?php elseif (strlen($patch['patch']) > 400_000): ?><p class="qm-muted"><?= t('Too long for this page. The API answers it whole.') ?></p><?php else: ?><pre class="qm-code"><?= $qm->raw($patch['patch']) ?></pre><?php endif ?></details>
    <?php endforeach ?>
    <?php endif ?>
    <?php if ($r['may_decide'] || $r['may_withdraw']): ?><div class="qm-foot">
        <?php if ($r['may_decide'] && $r['owner'] === 'board' && $r['conflicts'] === []): ?><?= $qm->button(t('Accept as a new draft'), 'takeSuggestion', $id, 'btn btn-primary') ?><?php endif ?>
        <?= $qm->form('declineSuggestion', $id, 'data-slot="toolbar"') ?><input type="text" name="reason" maxlength="300" aria-label="<?= t('Why?') ?>" placeholder="<?= t('Why? (optional)') ?>"> <button type="submit" class="btn"><?= $r['may_withdraw'] ? t('Withdraw it') : t('Decline') ?></button></form>
    </div><?php endif ?>
</section>
</div>
