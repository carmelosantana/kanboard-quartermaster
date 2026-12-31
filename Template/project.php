<?php
$qm = $this->quartermaster; $back = ['back' => 'project', 'target' => $project['id']];
$released = array_values(array_filter($could, static fn (array $p): bool => $p['released'] > 0));
/** One assignment. Those who manage the package see what each person said. */
$row = function (array $p, string $who, bool $edit) use ($qm): void { $n = $p['pinned'] ?: $p['released']; ?>
    <article class="qm-assignment" data-id="<?= $p['id'] ?>">
        <div><h4><?= $qm->link($qm->raw($p['name']), 'package', ['package_id' => $p['id']]) ?></h4><div class="qm-meta"><?= $qm->owner($p['owner']) ?> · <?= $p['required'] ? t('Required') : t('Optional') ?></div></div>
        <div><?= $who ?><div class="qm-meta"><?= $p['released'] === 0 ? t('Nobody gets it yet: no version is released.') : ($p['pinned'] > 0 ? t('Pinned to v%d', $n) : t('Follows releases · v%d', $n)) ?></div></div>
        <div><?php foreach ($p['people'] ?? [] as $one): ?><div class="qm-person" data-qm-person="<?= $one['decision'] ?>"><span><?= $qm->e($one['name']) ?></span> <?= $qm->state($one['decision'], $one['decision'] === 'accepted' ? t('Accepted v%d', $one['version']) : ($one['decision'] === 'declined' ? t('Declined') : t('Waiting'))) ?></div><?php endforeach ?></div>
        <div><?php if ($edit): ?><a href="#edit-<?= $p['assignment_id'] ?>" class="btn qm-text" role="button" data-qm-open aria-label="<?= t('Edit the assignment of %s', $p['name']) ?>"><?= t('Edit') ?></a><?php endif ?></div>
    </article>
<?php };
/** The fields of an assignment, new or changed. */
$fields = function (array $versions, int $pinned, bool $required) use ($qm): void { ?>
    <label><?= t('Version') ?><select name="version"><?php foreach ($versions as $value => $label): ?><option value="<?= $value ?>"<?= $value === $pinned ? ' selected' : '' ?>><?= $label ?></option><?php endforeach ?></select></label>
    <label class="qm-check"><input type="checkbox" name="required" value="1"<?= $required ? ' checked' : '' ?>> <?= t('Required for this project') ?></label>
    <p class="qm-muted"><?= t('Each person still gets to review and decline.') ?></p>
<?php };
?>
<div class="qm" data-qm-page="project">
<?= $this->render('Quartermaster:parts/head', ['heading' => t('Project skills'), 'page' => $page, 'waits' => $waits, 'projects' => $projects]) ?>
<div data-slot="toolbar" class="qm-project">
    <form method="get" data-qm-now data-slot="toolbar"><input type="hidden" name="controller" value="QuartermasterController"><input type="hidden" name="action" value="project"><input type="hidden" name="plugin" value="Quartermaster">
        <select name="project_id" aria-label="<?= t('Project') ?>"><?php foreach ($projects + [(int) $project['id'] => $project['name']] as $value => $name): ?><option value="<?= $value ?>"<?= $value === (int) $project['id'] ? ' selected' : '' ?>><?= $qm->e($name) ?></option><?php endforeach ?></select> <button type="submit" class="btn" data-qm-plain><?= t('Open') ?></button></form>
    <div data-slot="toolbar"><?php if ($may_add): ?><?= $qm->link(t('Add skills'), 'add', [], 'btn') ?><?php endif ?><?php if ($may_manage): ?><a href="#assign" class="btn btn-primary" role="button" data-qm-open><?= $qm->icon('plus') ?> <?= t('Assign package') ?></a><?php endif ?></div>
</div>
<?= $this->render('Quartermaster:parts/releases', ['releases' => $releases, 'back' => 'project', 'target' => (int) $project['id']]) ?>
<h3><?= t('Assigned here') ?> <span><?= count($packages) + count($personal) ?></span></h3>
<p class="qm-intro"><?= t('Each person accepts a specific version for all their computers. Only managers can release drafts.') ?></p>
<?php if ($packages === [] && $personal === []): ?><div data-slot="empty"><?= $qm->icon('folder-open-o') ?><h3><?= t('No project packages') ?></h3><p><?= $may_manage ? t('Assign a package that is released, or add one first.') : t('This project gives no skills yet.') ?></p></div>
<?php else: ?><section class="panel qm-list"><?php foreach ($packages as $p) { $row($p, t('Project members'), $may_manage); } foreach ($personal as $p) { $row($p, $qm->raw($p['to']), $may_manage); } ?></section><?php endif ?>
<?php if ($shared !== []): ?><h3><?= t('Shared across projects') ?> <span><?= count($shared) ?></span></h3><section class="panel qm-list"><?php foreach ($shared as $p) { $row($p, t('Everyone'), false); } ?></section><?php endif ?>
<?php if ($proposals !== []): ?><h3><?= t('Open proposals') ?> <span><?= count($proposals) ?></span></h3><?= $this->render('Quartermaster:parts/proposals', ['proposals' => $proposals]) ?><?php endif ?>
<?php if ($may_manage && !$agent): ?>
<h3><?= t('What agents save') ?></h3>
<section class="panel"><?= $qm->form('agentReview', ['project_id' => $project['id']], 'data-qm-now') ?><label><input type="checkbox" name="on" value="1"<?= $agent_review ? ' checked' : '' ?>> <?= t('Wait for a person to release it') ?></label> <button type="submit" class="btn" data-qm-plain><?= t('Save') ?></button></form>
    <p class="qm-muted"><?= $agent_review ? t('Without this, text an agent changes in this project is released by itself.') : t('Text an agent changes in this project is released by itself.') ?> <?= t('Anything that can run always waits for a person.') ?></p></section>
<?php endif ?>
<?php if ($may_manage): ?>
<?php foreach ([...$packages, ...$personal] as $p): ?>
<?= $qm->dialog('edit-'.$p['assignment_id'], t('Edit assignment')) ?>
    <?= $qm->form('give', ['package_id' => $p['id'], 'scope' => in_array($p, $personal, true) ? 'user:'.$p['target'] : 'project:'.$p['target'], 'back' => 'project', 'target' => $project['id']]) ?>
        <p><strong><?= $qm->raw($p['name']) ?></strong> · <?= in_array($p, $personal, true) ? $qm->raw($p['to']) : t('Everyone on this project') ?></p>
        <?php $fields([0 => $p['released'] > 0 ? t('Follow releases · v%d', $p['released']) : t('Follow releases')] + ($p['released'] > 0 ? [$p['released'] => t('Stay on v%d', $p['released'])] : []) + ($p['pinned'] > 0 ? [$p['pinned'] => t('Stay on v%d', $p['pinned'])] : []), $p['pinned'], $p['required']) ?>
        <div data-slot="toolbar"><button type="submit" class="btn btn-primary"><?= t('Save assignment') ?></button><?= $qm->close(t('Cancel')) ?></div>
    </form>
    <div class="qm-foot"><?= $qm->button(t('Take back'), 'takeBack', ['assignment_id' => $p['assignment_id']] + $back, 'btn', t('Take back %s', $p['name'])) ?> <span class="qm-muted"><?= t('Computers remove it on their next sync.') ?></span></div>
</dialog>
<?php endforeach ?>
<?= $qm->dialog('assign', t('Assign package')) ?>
    <?php if ($could === []): ?><p><?= t('Add a package first.') ?></p><div data-slot="toolbar"><?= $qm->link(t('Add skills'), 'add', [], 'btn btn-primary') ?><?= $qm->close(t('Cancel')) ?></div>
    <?php else: ?><?= $qm->form('give', $back) ?>
        <p><?= $qm->e($project['name']) ?></p>
        <label><?= t('Package') ?><select name="package_id"><?php foreach ($could as $p): ?><option value="<?= $p['id'] ?>"><?= $qm->raw($p['name']) ?><?= $p['released'] === 0 ? ' ('.t('not released yet').')' : ' · v'.$p['released'] ?></option><?php endforeach ?></select></label>
        <label><?= t('Give to') ?><select name="scope"><option value="project:<?= $project['id'] ?>"><?= t('Everyone on this project') ?></option><?php foreach ($people as $one => $name): ?><option value="user:<?= $one ?>"><?= $qm->e($name) ?></option><?php endforeach ?></select></label>
        <?php $fields([0 => t('Follow releases')], 0, false) ?>
        <div data-slot="toolbar"><button type="submit" class="btn btn-primary"><?= t('Assign package') ?></button><?= $qm->close(t('Cancel')) ?></div>
    </form><?php endif ?>
</dialog>
<?php endif ?>
</div>
