<?php
$qm = $this->quartermaster;
$quick = array_values(array_filter($packages, static fn (array $a): bool => $a['plain']));
$single = array_values(array_filter($packages, static fn (array $a): bool => !$a['plain']));
$computers = $qm->computers($devices);
$offer = fn (array $a): string => $this->render('Quartermaster:parts/offer', ['a' => $a, 'agent' => $agent, 'difference' => null]);
?>
<div class="qm" data-qm-page="waiting">
<?= $this->render('Quartermaster:parts/head', ['heading' => t('My skills'), 'page' => $page, 'waits' => $waits, 'projects' => $projects, 'sub' => $qm->raw($user['name'] ?: $user['username']).' · '.$qm->count(count($computers), '1 computer', '%d computers')]) ?>
<?php if ($invite !== null): ?>
<section class="qm-scout" data-slot="callout" data-tone="info" role="status"><h4><?= t('Connect the computer') ?></h4>
    <p><?= t('Run this on it, with Node 20 or newer. The code works once, for ten minutes.') ?></p>
    <pre class="qm-code">curl -fsSL "<?= $qm->raw($base) ?>?quartermaster=client" -o quartermaster.mjs
node quartermaster.mjs enrol <?= $qm->raw($base) ?> <?= $qm->raw($invite['code']) ?></pre>
    <p class="qm-meta"><?= t('Beige Code connects by itself: turn on its Skills add-on instead.') ?></p>
</section>
<?php endif ?>
<div class="qm-dashboard">
<section>
    <div class="qm-sub"><h3 id="pending"><?= t('Needs your answer') ?> <span><?= count($packages) ?></span></h3><a href="#computers" class="qm-jump"><?= t('Computers') ?> ↓</a></div>
    <?php if ($packages === []): ?><div data-slot="empty"><?= $qm->icon('check-circle-o') ?><h3><?= t('All caught up') ?></h3><p><?= $answered === [] ? t('When a manager shares a skill, review it here.') : t('No packages are waiting for an answer.') ?></p></div>
    <?php else: ?><p class="qm-intro"><?= t('One answer for all computers. Code or access changes always need your OK.') ?></p><?php endif ?>
    <?php if ($quick !== []): ?>
    <section class="panel qm-quick"><div class="qm-row"><h4><?= t('Text only') ?></h4><span class="qm-muted"><?= t('No scripts or new access') ?></span></div>
        <p class="qm-batch"><?= implode(', ', array_map(static fn (array $a): string => $qm->raw($a['name']).' v'.$a['version'], $quick)) ?></p>
        <?php if (!$agent): ?><?= $qm->form('accept') ?><?php foreach ($quick as $a): ?><input type="hidden" name="yes[<?= $a['package_id'] ?>-<?= $a['version'] ?>]" value="<?= $a['tree'] ?>"><?php endforeach ?><button type="submit" class="btn" data-qm="accept-all"><?= $qm->count(count($quick), 'Accept 1 text update', 'Accept %d text updates') ?></button></form><?php endif ?>
        <?= implode('', array_map($offer, $quick)) ?>
    </section>
    <?php endif ?>
    <?php if ($quick !== [] && $single !== []): ?><h3 class="qm-next"><?= t('Review individually') ?> <span><?= count($single) ?></span></h3><?php endif ?>
    <?= implode('', array_map($offer, $single)) ?>
    <?php if ($answered !== []): ?>
    <details class="panel qm-decisions" data-qm-keep="answers"><summary><?= t('Previous answers (%d)', count($answered)) ?></summary>
        <?php foreach ($answered as $d): $id = ['package_id' => $d['package_id']]; ?>
        <div class="qm-record" data-id="<?= $d['package_id'] ?>"><div><?= $qm->link($qm->raw($d['name']), 'package', $id) ?> · v<?= $d['version'] ?><?= $d['at'] > 0 ? ' · '.$qm->time($d['at']) : '' ?></div>
            <?php if ($d['decision'] === 'no'): ?><div><?= t('Declined') ?><?= $d['reason'] === '' ? '' : ' · '.$qm->raw($d['reason']) ?></div><?php endif ?>
            <?php if ($agent): ?><?php elseif ($d['decision'] === 'yes'): ?><?= $qm->form('byItself', $id + ['back' => 'waiting'], 'data-qm-now') ?><label><input type="checkbox" name="on" value="1"<?= $d['by_itself'] ? ' checked' : '' ?>> <?= t('Update this by itself') ?></label> <button type="submit" class="btn" data-qm-plain><?= t('Save') ?></button></form>
            <?php else: ?><?= $qm->look(t('Review again'), 'decide', $id + ['version' => $d['version']], 'btn qm-text', t('Review %s again', $d['name'])) ?><?php endif ?></div>
        <?php endforeach ?>
        <p class="qm-muted"><?= t('Only text updates can be automatic. We ask about code and new access every time.') ?></p>
    </details>
    <?php endif ?>
    <?php if ($releases !== []): ?><h3 class="qm-next"><?= t('Drafts to release') ?> <span><?= count($releases) ?></span></h3><?= $this->render('Quartermaster:parts/releases', ['releases' => $releases, 'back' => 'waiting', 'target' => 0]) ?><?php endif ?>
    <?php if ($proposals !== []): ?><h3 class="qm-next"><?= t('Open proposals') ?> <span><?= count($proposals) ?></span></h3><?= $this->render('Quartermaster:parts/proposals', ['proposals' => $proposals]) ?><?php endif ?>
</section>
<section id="computers">
    <div class="qm-sub"><h3><?= t('Computers') ?> <span><?= count($computers) ?></span></h3><?php if (!$agent): ?><a href="#connect" class="btn" role="button" data-qm-open><?= $qm->icon('plus') ?> <?= t('Connect') ?></a><?php endif ?></div>
    <?php if ($computers === []): ?><div data-slot="empty"><?= $qm->icon('laptop') ?><h3><?= t('No computers') ?></h3><p><?= t('Open Beige Code on a computer, or connect it with a code.') ?></p></div>
    <?php else: ?><p class="qm-intro"><?= t('This is what each computer last said. Open one, then an agent, for package details.') ?></p><?php endif ?>
    <?php foreach ($computers as $d) { echo $this->render('Quartermaster:parts/computer', ['d' => $d, 'agent' => $agent]); } ?>
    <?php if ($admin): ?><details class="qm-more"><summary><?= t('When a computer counts as unseen') ?></summary><?= $qm->form('quiet', [], 'data-slot="toolbar"') ?><label><?= t('Hours without a word') ?><input type="number" name="hours" min="1" max="8760" value="<?= $quiet_hours ?>" required></label> <button type="submit" class="btn"><?= t('Save') ?></button></form></details><?php endif ?>
</section>
</div>
<?php if (!$agent): ?>
<?= $qm->dialog('connect', t('Connect a computer')) ?>
    <?= $qm->form('invite') ?>
        <p><?= t('You get a code and the two lines to run there. Beige Code does not need this: turn on its Skills add-on.') ?></p>
        <label><?= t('Its name (optional)') ?><input type="text" name="name" maxlength="80" placeholder="<?= t('Laptop') ?>"></label>
        <div data-slot="toolbar"><button type="submit" class="btn btn-primary"><?= t('Make a code') ?></button><?= $qm->close(t('Cancel')) ?></div>
    </form>
</dialog>
<?php endif ?>
</div>
