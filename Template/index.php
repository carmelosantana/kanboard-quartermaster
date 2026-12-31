<?php
$qm = $this->quartermaster;
$skills = array_sum(array_map(static fn (array $p): int => count($p['skills']), $packages));
$filtered = $search !== '' || in_array($owner, ['board', 'git'], true);
?>
<div class="qm" data-qm-page="index">
<?= $this->render('Quartermaster:parts/head', ['heading' => t('Skills'), 'page' => $page, 'waits' => $waits, 'projects' => $projects, 'sub' => $qm->count(count($packages), '1 package', '%d packages').' · '.$qm->count($skills, '1 skill', '%d skills')]) ?>
<?php if ($places !== []): ?>
<div class="qm-drop" data-qm-drop="new" data-qm-most="<?= $most ?>">
    <span class="qm-large"><?= $qm->icon('cloud-upload') ?></span>
    <div class="qm-grow"><h3><span data-qm-js hidden><?= t('Drop files or a skill folder') ?></span><span data-qm-plain><?= t('Add skills') ?></span></h3><span class="qm-muted"><?= t('Up to %s. Review the files before adding a package.', $qm->bytes($most)) ?></span></div>
    <div data-slot="toolbar">
        <input hidden type="file" multiple aria-label="<?= t('Choose files') ?>" data-qm-input="files"><input hidden type="file" webkitdirectory multiple aria-label="<?= t('Choose folder') ?>" data-qm-input="folder">
        <a href="<?= $qm->href('add') ?>" class="btn btn-primary" data-qm-pick="files"><?= t('Choose files') ?></a>
        <a href="<?= $qm->href('add') ?>" class="btn" data-qm-pick="folder" data-qm-js hidden><?= t('Choose folder') ?></a>
        <a href="#github" class="btn" role="button" data-qm-open><?= $qm->icon('github') ?> <?= t('From GitHub') ?></a>
    </div>
    <p class="qm-meta qm-wide"><?= $qm->link(t('Other ways: a zip file, typing one, or a private repository'), 'add') ?></p>
</div>
<section class="panel qm-preview" data-qm-preview tabindex="-1" hidden>
    <h3 data-qm-counts></h3>
    <p><?= t('The board will own these files. Only you can see this preview. Nothing will be released.') ?></p>
    <div data-qm-found></div>
    <?= $qm->form('add', [], 'enctype="multipart/form-data" data-qm-ask') ?>
        <input type="file" name="archive" hidden aria-label="<?= t('Files') ?>">
        <label><?= t('Package name') ?><input type="text" name="name" required maxlength="48" pattern="[a-z0-9]+(-[a-z0-9]+)*" title="<?= t('Lowercase letters, digits and hyphens') ?>"></label>
        <?= $this->render('Quartermaster:parts/place', ['places' => $places]) ?>
        <div data-slot="toolbar"><button type="submit" class="btn btn-primary"><?= t('Add as draft') ?></button><button type="button" class="btn" data-qm-cancel><?= t('Cancel') ?></button></div>
    </form>
</section>
<?= $qm->dialog('github', t('Import from GitHub')) ?>
    <?= $qm->form('look') ?>
        <p><?= t('A public repository. You see what is in it before anything is saved. Git keeps the source, and changes made here become proposals.') ?></p>
        <label><?= t('Address') ?><input type="text" name="address" required placeholder="https://github.com/owner/skills"></label>
        <label><?= t('Branch or tag, if not the usual one') ?><input type="text" name="ref"></label>
        <div data-slot="toolbar"><button type="submit" class="btn btn-primary"><?= t('Preview files') ?></button><?= $qm->close(t('Cancel')) ?></div>
    </form>
</dialog>
<?php endif ?>
<?php if ($packages === [] && !$filtered): ?>
<div data-slot="empty"><?= $qm->icon('cube') ?><h3><?= t('No packages yet') ?></h3><p><?= $places === [] ? t('You may read skills here, but not add them. Ask a project manager.') : t('Add a Markdown file or choose a folder with a SKILL.md in it.') ?></p></div>
<?php else: ?>
<section>
    <form method="get" class="qm-tools" data-slot="toolbar" role="search" data-qm-filter<?= $filtered ? '="part"' : '' ?>>
        <input type="hidden" name="controller" value="QuartermasterController"><input type="hidden" name="action" value="index"><input type="hidden" name="plugin" value="Quartermaster">
        <h3><?= t('Packages') ?></h3>
        <div data-slot="toolbar-actions">
            <input type="search" name="search" value="<?= $qm->raw($search) ?>" placeholder="<?= t('Find a package') ?>" aria-label="<?= t('Find a package') ?>">
            <select name="owner" aria-label="<?= t('Filter by owner') ?>"><?php foreach (['' => t('All owners'), 'board' => t('Board'), 'git' => t('Git')] as $value => $label): ?><option value="<?= $value ?>"<?= $value === $owner ? ' selected' : '' ?>><?= $label ?></option><?php endforeach ?></select>
            <button type="submit" class="btn" data-qm-plain><?= t('Find') ?></button>
        </div>
    </form>
    <div class="panel qm-list">
        <?php if ($packages !== []): ?><div class="qm-package qm-label" aria-hidden="true"><span><?= t('Package') ?></span><span><?= t('Owner') ?></span><span><?= t('Contents') ?></span><span><?= t('Latest version') ?></span><span><?= t('Last saved by') ?></span></div><?php endif ?>
        <?php foreach ($packages as $p): ?>
        <a class="qm-package" href="<?= $qm->href('package', ['package_id' => $p['id']]) ?>" data-qm-package="<?= $qm->raw($p['name']) ?>" data-owner="<?= $p['owner'] ?>" data-words="<?= $qm->raw(implode(' ', $p['skills'])) ?>">
            <div class="qm-title"><strong><?= $qm->raw($p['name']) ?></strong><div class="qm-muted"><?= $p['about'] === '' ? t('No description') : $qm->raw(mb_strimwidth($p['about'], 0, 140, '…')) ?></div></div>
            <div class="qm-from"><?= $qm->owner($p['owner']) ?><div class="qm-muted"><?= $p['project_id'] === 0 ? t('Everyone') : $qm->raw($p['project']) ?></div></div>
            <span class="qm-count"><?= $qm->count(count($p['skills']), '1 skill', '%d skills') ?></span>
            <div class="qm-release"><?= $qm->latest($p) ?><?php if ($p['trouble'] !== ''): ?><small><?= t('Source has a problem') ?></small><?php elseif ($p['head'] > $p['released'] && $p['released'] > 0): ?><small><?= t('v%d is released', $p['released']) ?></small><?php endif ?></div>
            <div class="qm-last"><?= $qm->raw($p['saved_by']) ?><?= $p['by_agent'] ? ' ('.t('agent').')' : '' ?><div class="qm-muted"><?= $p['proposals'] > 0 ? $qm->count($p['proposals'], '1 proposal', '%d proposals') : $qm->time($p['saved_at']) ?></div></div>
            <?= $qm->icon('angle-right') ?></a>
        <?php endforeach ?>
        <div data-slot="empty" data-qm-none<?= $packages === [] ? '' : ' hidden' ?>><p><?= t('No packages match. Try another name or owner.') ?></p><p data-qm-js hidden><?= t('Press Enter to look inside the files too.') ?></p></div>
    </div>
</section>
<?php endif ?>
</div>
