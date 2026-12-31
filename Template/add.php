<?php $qm = $this->quartermaster; $v = $values + ['name' => '', 'about' => '', 'text' => '', 'project_id' => '', 'note' => '']; $where = $this->render('Quartermaster:parts/place', ['places' => $places, 'chosen' => $v['project_id']]); ?>
<div class="qm" data-qm-page="add">
<?= $this->render('Quartermaster:parts/head', ['heading' => t('Add skills'), 'page' => '', 'waits' => $waits, 'projects' => $projects, 'sub' => t('Nothing reaches a computer before you release it and people accept it.')]) ?>
<?php if ($places === []): ?>
<div data-slot="empty"><?= $qm->icon('lock') ?><h3><?= t('You may read skills here, but not add them') ?></h3><p><?= t('Ask a project manager.') ?></p></div>
<?php else: ?>
<?php if ($found !== null): ?>
<section class="panel" id="found">
    <h3><?= $qm->raw($found['repo']) ?></h3>
    <p class="qm-meta"><?= t('Commit') ?> <code><?= $qm->raw(substr($found['commit'], 0, 12)) ?></code> (<?= $qm->raw($found['ref']) ?>)<?php if ($found['licence'] !== ''): ?>, <?= t('licence %s', $found['licence']) ?><?php else: ?>, <?= t('no licence is named') ?><?php endif ?>. <?= t('Git keeps the source, and changes made here become proposals.') ?></p>
    <?= $qm->form('import', ['address' => $address, 'commit' => $found['commit'], 'ref' => $found['ref']]) ?>
        <?php foreach ($found['packages'] as $p): $usable = in_array($p['state'], ['new', 'changed'], true); ?>
        <div class="qm-record">
            <label class="qm-check"><input type="checkbox" name="paths[]" value="<?= $qm->raw($p['path']) ?>"<?= $usable ? '' : ' disabled' ?>> <b><?= $qm->raw($p['name']) ?></b> <?= $qm->state($p['state']) ?></label>
            <?php if ($p['problem'] !== ''): ?><p class="qm-bad"><?= $qm->raw($p['problem']) ?></p><?php endif ?>
            <?php if ($usable): ?>
            <p class="qm-muted"><?= $qm->count(count($p['skills']), '1 skill', '%d skills') ?> · <?= $qm->count(count($p['files']), '1 changed file', '%d changed files') ?>. <?= $qm->news($p['new_risks']) ?></p>
            <?php if ($p['new_risks'] !== []): ?><details><summary><?= t('What it can do') ?></summary><?= $this->render('Quartermaster:parts/warnings', ['risks' => $p['new_risks']]) ?></details><?php endif ?>
            <details><summary><?= t('What changes') ?></summary><?= $this->render('Quartermaster:parts/changes', ['files' => $p['files']]) ?></details>
            <?php foreach (array_slice($p['warnings'], 0, 5) as $warning): ?><p class="qm-muted"><?= $qm->raw($warning) ?></p><?php endforeach ?>
            <?php endif ?>
        </div>
        <?php endforeach ?>
        <?= $where ?>
        <div data-slot="toolbar"><button type="submit" class="btn btn-primary"><?= t('Add the chosen ones as drafts') ?></button></div>
    </form>
</section>
<?php endif ?>
<div class="qm-about">
<section class="panel">
    <h3><?= t('Upload') ?></h3>
    <p class="qm-muted"><?= t('One skill (a folder with a SKILL.md) or a whole plugin folder.') ?></p>
    <?= $qm->form('add', [], 'enctype="multipart/form-data" data-qm-ask') ?>
        <label><?= t('Package name') ?><input type="text" name="name" id="up-name" value="<?= $qm->raw($v['name']) ?>" required maxlength="48" pattern="[a-z0-9]+(-[a-z0-9]+)*" placeholder="release-notes" aria-describedby="up-name-help"></label>
        <p class="qm-muted" id="up-name-help"><?= t('Lowercase letters, digits and hyphens. Agents show it before the name of each skill.') ?></p>
        <?= $where ?>
        <?= $this->render('Quartermaster:parts/upload') ?>
        <div data-slot="toolbar"><button type="submit" class="btn btn-primary"><?= t('Add as draft') ?></button></div>
    </form>
</section>
<section class="panel">
    <h3><?= t('Write one skill') ?></h3>
    <?= $qm->form('add', ['how' => 'text'], 'data-qm-ask') ?>
        <label><?= t('Package name') ?><input type="text" name="name" value="<?= $qm->raw($v['name']) ?>" required maxlength="48" pattern="[a-z0-9]+(-[a-z0-9]+)*"></label>
        <label><?= t('When should an agent use it?') ?><input type="text" name="about" value="<?= $qm->raw($v['about']) ?>" required maxlength="1000"></label>
        <label><?= t('What the agent should do') ?><textarea name="text" rows="8" spellcheck="true"><?= "\n".$qm->raw($v['text']) ?></textarea></label>
        <?= $where ?>
        <div data-slot="toolbar"><button type="submit" class="btn btn-primary"><?= t('Add as draft') ?></button></div>
    </form>
</section>
<section class="panel" id="from-github">
    <h3><?= t('From GitHub') ?></h3>
    <p class="qm-muted"><?= t('A public repository. You see what is in it before anything is saved.') ?></p>
    <?= $qm->form('look') ?>
        <label><?= t('Address') ?><input type="text" name="address" value="<?= $qm->raw($address) ?>" required placeholder="https://github.com/owner/skills"></label>
        <label><?= t('Branch or tag, if not the usual one') ?><input type="text" name="ref" value="<?= $qm->raw($ref) ?>"></label>
        <div data-slot="toolbar"><button type="submit" class="btn"><?= t('Preview files') ?></button></div>
    </form>
</section>
<section class="panel">
    <h3><?= t('From a private repository') ?></h3>
    <p><?= t('A computer that has the checkout can send it. Kanboard never needs your Git password.') ?></p>
    <pre class="qm-code">quartermaster push ~/path/to/checkout</pre>
</section>
</div>
<?php endif ?>
</div>
