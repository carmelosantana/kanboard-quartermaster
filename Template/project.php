<?php $qm = $this->quartermaster; $back = ['back' => 'project', 'target' => $project['id']]; ?>
<div class="qm" data-qm-page="project">
<?= $this->render('Quartermaster:parts/head', ['heading' => t('Skills'), 'sub' => t('What this project gives the agents of its people, in its own folders. Each person is asked first.'), 'buttons' => $may_add ? $qm->link($qm->icon('plus').t('Add skills'), 'add', [], 'btn') : '']) ?>
<?php if ($packages === []): ?><div class="qm-card qm-none"><p><?= t('This project gives no skills yet.') ?></p></div><?php else: ?>
<ul class="qm-lines qm-card"><?php foreach ($packages as $p): ?>
    <li><span><b><?= $qm->link($qm->raw($p['name']), 'package', ['package_id' => $p['id']]) ?></b> <?= $p['released'] > 0 ? $qm->chip('released', t('version %d', $p['pinned'] ?: $p['released'])) : $qm->chip('saved') ?><?php if ($p['pinned'] > 0): ?> <small><?= t('stays on this version') ?></small><?php endif ?><?php if ($p['required']): ?> <small><?= t('required, and still asks') ?></small><?php endif ?>
        <br><small><?= $p['released'] === 0 ? t('Nobody gets it yet: no version is released.') : $qm->raw(mb_strimwidth($p['about'], 0, 200, '…')) ?></small></span>
        <?php if ($may_manage): ?><?= $qm->button(t('Take back'), 'takeBack', ['assignment_id' => $p['assignment_id']] + $back, 'btn', t('Take back %s', $p['name'])) ?><?php endif ?></li>
<?php endforeach ?></ul>
<?php endif ?>
<?php if ($releases !== []): ?><section><h3><?= t('To release') ?></h3><?= $this->render('Quartermaster:parts/releases', ['releases' => $releases, 'back' => 'project', 'target' => $project['id'], 'agent' => $agent]) ?></section><?php endif ?>
<?php if ($proposals !== []): ?><section><h3><?= t('Suggestions') ?></h3><?= $this->render('Quartermaster:parts/proposals', ['proposals' => $proposals]) ?></section><?php endif ?>
<?php if ($may_manage): ?>
<section class="qm-card"><h3><?= t('Give the project a package') ?></h3>
    <?php if ($more === []): ?><p class="qm-dim"><?= t('There is no other package it could have.') ?></p><?php else: ?>
    <?= $qm->form('give', ['scope' => 'project'] + $back) ?>
        <label for="give-package"><?= t('Package') ?></label><select name="package_id" id="give-package"><?php foreach ($more as $p): ?><option value="<?= $p['id'] ?>"><?= $qm->raw($p['name']) ?><?= $p['released'] === 0 ? ' ('.t('not released').')' : '' ?></option><?php endforeach ?></select>
        <label class="qm-check"><input type="checkbox" name="required" value="1"> <?= t('Say that it is required (people still decide)') ?></label>
        <p class="qm-acts"><button type="submit" class="btn btn-blue"><?= t('Give') ?></button></p>
    </form><?php endif ?>
</section>
<?php if (!$agent): ?><section class="qm-card"><h3><?= t('What agents save') ?></h3>
    <p><?= $agent_review ? t('What an agent saves in this project waits for a person to release it.') : t('Text an agent changes in this project is released by itself. Anything that can run still waits for a person.') ?></p>
    <?= $qm->button($agent_review ? t('Release their text by itself') : t('Let it wait for a person'), 'agentReview', ['project_id' => $project['id'], 'on' => $agent_review ? '0' : '1']) ?>
</section><?php endif ?>
<?php endif ?>
</div>
