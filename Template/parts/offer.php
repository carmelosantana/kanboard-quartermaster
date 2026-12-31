<?php
/** One version that asks for an answer. $difference holds its files line by line, or null: then the script fetches them when they are opened. */
use Kanboard\Plugin\Quartermaster\Model\Risks;
$qm = $this->quartermaster;
$id = ['package_id' => $a['package_id']];
$at = $id + ['version' => $a['version']];
$no = 'no-'.$a['package_id'].'-'.$a['version'];
$new = Risks::running($a['new_risks']);
$words = count($a['new_risks']) - count($new);
$files = $qm->count(count($a['files']), '1 file', '%d files');
$changes = $a['compared_to'] > 0 ? t('Changes since you accepted v%d', $a['compared_to']) : t('Review first install');
?>
<article class="panel qm-offer" data-qm="waiting" data-id="<?= $a['package_id'] ?>" data-version="<?= $a['version'] ?>">
    <div class="qm-row"><h4><?= $qm->link($qm->raw($a['name']), 'package', $id) ?> <span class="qm-muted">v<?= $a['version'] ?></span></h4><?= $a['required'] ? $qm->pill(t('Required'), 'warning') : '' ?></div>
    <div class="qm-meta"><?= $qm->raw($a['author']) ?><?= $a['by_agent'] ? ' ('.t('agent').')' : '' ?> · <?= $qm->owner($a['owner']) ?><?= $a['project'] === '' ? '' : ' · '.$qm->raw($a['project']) ?> · <?= t('released by %s', $a['released_by']) ?> <?= $qm->time($a['released_at']) ?></div>
    <?php if ($a['note'] !== '' || $a['about'] !== ''): ?><p><?= $qm->raw(mb_strimwidth($a['note'] !== '' ? $a['note'] : $a['about'], 0, 300, '…')) ?></p><?php endif ?>
    <?php if (($a['decision'] ?? '') !== ''): ?><p class="qm-meta"><?= $a['decision'] === 'yes' ? t('You accepted this version. You can still change your answer.') : t('You declined this version. You can still change your answer.') ?></p><?php endif ?>
    <?php foreach ($a['new_origin'] as $origin): ?><div data-slot="callout" data-tone="error"><?= $qm->raw($origin) ?></div><?php endforeach ?>
    <?php if ($a['new_risks'] !== []): ?>
        <div class="qm-riskhead"><?= $qm->icon('exclamation-triangle') ?> <span><?= $a['compared_to'] > 0 ? t('Code and access changes since v%d', $a['compared_to']) : t('First install') ?><?= $new === [] ? '' : ' · '.$qm->news($new) ?><?= $words === 0 ? '' : ' '.($words === 1 ? t('1 new command, address or folder in the text.') : t('%d new commands, addresses or folders in the text.', $words)) ?></span></div>
        <?= $this->render('Quartermaster:parts/warnings', ['risks' => $a['new_risks'], 'most' => $difference === null ? 4 : 12]) ?>
    <?php elseif (!$a['plain']): ?><p><?= $a['text_only'] ? t('Text only.') : $qm->news([]) ?></p><?php endif ?>
    <?php if ($difference !== null && $a['text_only']): ?><p class="qm-meta"><?= t('No program, hook or server is in it. An agent still follows what the text says.') ?></p><?php endif ?>
    <?php if ($difference !== null && count($a['runs']) > count(Risks::programs($new))): ?><details><summary><?= t('Everything in it that can run (%d)', count($a['runs'])) ?></summary><?= $this->render('Quartermaster:parts/warnings', ['risks' => $a['runs']]) ?></details><?php endif ?>
    <?php if ($difference === null): ?>
    <details data-qm-load="<?= $qm->href('compare', $id + ['from' => $a['compared_to'], 'to' => $a['version']]) ?>"><summary><?= $changes ?> · <?= $files ?></summary><div><p><?= $qm->link(t('Open the comparison'), 'decide', $at) ?></p></div></details>
    <?php else: ?><details open><summary><?= $changes ?> · <?= $files ?></summary><?= $this->render('Quartermaster:parts/changes', ['files' => $difference['files'], 'package_id' => $a['package_id'], 'number' => $a['version']]) ?></details><?php endif ?>
    <?php if ($agent): ?><p class="qm-meta"><?= t('Only a person can answer this.') ?></p><?php else: ?>
    <?= $qm->form('decide', $at + ['tree' => $a['tree'], 'auto_shown' => '1'], 'class="qm-answer" data-slot="toolbar"') ?>
        <button type="submit" name="answer" value="yes" class="btn btn-primary" data-qm="accept"><?= t('Accept v%d', $a['version']) ?></button>
        <a href="#<?= $no ?>" class="btn qm-text" role="button" data-qm-open data-qm="decline"><?= t('Decline') ?></a>
        <label title="<?= t('We always ask about code and new access.') ?>"><input type="checkbox" name="auto" value="1"<?= $a['by_itself'] ? ' checked' : '' ?>> <?= t('Update this by itself') ?></label>
    </form>
    <?= $qm->dialog($no, t('Decline %s v%d?', $a['name'], $a['version'])) ?>
        <?= $qm->form('decide', $at + ['tree' => $a['tree'], 'answer' => 'no']) ?>
            <p><?= t('This applies to all your computers.') ?> <?= $a['have'] > 0 ? t('You keep v%d.', $a['have']) : t('Nothing is installed.') ?> <?= t('Those who manage the package can read your reason.') ?></p>
            <label><?= t('Reason (optional)') ?><textarea name="reason" rows="3" maxlength="300"></textarea></label>
            <div data-slot="toolbar"><button type="submit" class="btn btn-primary"><?= t('Decline version') ?></button><?= $qm->close(t('Cancel')) ?></div>
        </form>
    </dialog>
    <?php endif ?>
</article>
