<?php $qm = $this->quartermaster; $a = $ask; $id = ['package_id' => $package['id']]; ?>
<div class="qm" data-qm-page="decide">
<?php if ($a === null): ?>
<?= $this->render('Quartermaster:parts/head', ['heading' => $package['name'], 'tab' => $tab, 'waits' => $waits]) ?>
<div class="qm-card qm-none"><p><?= t('Version %d is not offered to you, or a newer one took its place.', $number) ?></p><p><?= $qm->link(t('See what waits'), 'waiting', [], 'btn') ?></p></div>
<?php else: $new = \Kanboard\Plugin\Quartermaster\Model\Risks::running($a['new_risks']); $words = array_values(array_filter($a['new_risks'], static fn (array $r): bool => !in_array($r['kind'], \Kanboard\Plugin\Quartermaster\Model\Risks::RUNNING, true))); ?>
<?= $this->render('Quartermaster:parts/head', ['heading' => t('%s, version %d', $a['name'], $a['version']), 'tab' => $tab, 'waits' => $waits, 'sub' => ($a['compared_to'] === 0 ? t('You never had it.') : t('Compared with version %d, the last one you said yes to.', $a['compared_to'])).' '.t('By %s, released by %s.', $a['author'].($a['by_agent'] ? ' ('.t('agent').')' : ''), $a['released_by'])]) ?>
<?php if ($a['decision'] !== ''): ?><p class="qm-note" data-tone="busy"><?= $qm->icon($a['decision'] === 'yes' ? 'ok' : 'off') ?><span><?= $a['decision'] === 'yes' ? t('You said yes to this version. You can still change your mind.') : t('You said no to this version. You can still change your mind.') ?></span></p><?php endif ?>
<?php if ($a['note'] !== ''): ?><p><?= $qm->raw($a['note']) ?></p><?php endif ?>
<?php foreach ($a['new_origin'] as $origin): ?><p class="qm-note" data-tone="bad"><?= $qm->icon('warn') ?><span><?= $qm->raw($origin) ?></span></p><?php endforeach ?>
<section class="qm-card">
    <h3><?= $new !== [] ? (count($new) === 1 ? t('1 new thing can run') : t('%d new things can run', count($new))) : ($a['text_only'] ? t('Text only') : t('Nothing new that can run')) ?></h3>
    <?php if ($new !== []): ?><?= $this->render('Quartermaster:parts/risks', ['risks' => $new]) ?><?php elseif ($a['text_only']): ?><p><?= t('No program, hook or server is in it. An agent still follows what the text says.') ?></p><?php endif ?>
    <?php if (count($a['runs']) > count($new)): ?><details><summary><?= t('Everything in it that can run (%d)', count($a['runs'])) ?></summary><?= $this->render('Quartermaster:parts/risks', ['risks' => $a['runs']]) ?></details><?php endif ?>
</section>
<?php if ($words !== []): ?><section class="qm-card"><h3><?= t('New in what the text tells an agent') ?></h3><?php if (count($words) > 20): ?><details><summary><?= t('Show all %d', count($words)) ?></summary><?php endif ?><?= $this->render('Quartermaster:parts/risks', ['risks' => $words]) ?><?php if (count($words) > 20): ?></details><?php endif ?></section><?php endif ?>
<section class="qm-card"><h3><?= t('What changes') ?> <small><?= count($difference['files']) === 1 ? t('1 file') : t('%d files', count($difference['files'])) ?></small></h3><?= $this->render('Quartermaster:parts/changes', ['files' => $difference['files'], 'package_id' => $package['id'], 'number' => $a['version']]) ?></section>
<?php if ($agent): ?><p class="qm-note" data-tone="busy"><?= $qm->icon('ask') ?><span><?= t('Only a person can answer this.') ?></span></p><?php else: ?>
<section class="qm-card qm-answer"><h3><?= t('Install it on your computers?') ?></h3>
    <?= $qm->form('decide', $id + ['version' => $a['version'], 'tree' => $a['tree'], 'auto_shown' => '1']) ?>
        <label class="qm-check"><input type="checkbox" name="auto" value="1"<?= $a['by_itself'] ? ' checked' : '' ?>> <?= t('Let it update by itself. Anything new that can run still asks.') ?></label>
        <p class="qm-acts"><button type="submit" name="answer" value="yes" class="btn btn-blue"><?= t('Yes, install version %d', $a['version']) ?></button> <button type="submit" name="answer" value="no" class="btn"><?= t('No') ?></button></p>
    </form>
    <p class="qm-dim"><?= $a['have'] > 0 ? t('With a no you keep version %d.', $a['have']) : t('With a no nothing is installed.') ?></p>
</section>
<?php endif ?>
<?php endif ?>
</div>
