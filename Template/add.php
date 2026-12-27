<?php $qm = $this->quartermaster; $v = $values + ['name' => '', 'about' => '', 'text' => '', 'project_id' => '', 'note' => '']; ?>
<div class="qm" data-qm-page="add">
<?= $this->render('Quartermaster:parts/head', ['heading' => t('Add skills'), 'tab' => $tab, 'waits' => $waits, 'sub' => t('Nothing reaches a computer before you release it and people say yes.')]) ?>
<?php
$where = function (string $id) use ($qm, $places, $v): void { ?>
    <label for="<?= $id ?>"><?= t('Who may see and change it') ?></label>
    <select name="project_id" id="<?= $id ?>"><?php foreach ($places as $place => $label): ?><option value="<?= $place ?>"<?= (string) $place === $v['project_id'] ? ' selected' : '' ?>><?= $qm->e($label) ?></option><?php endforeach ?></select>
<?php } ?>
<?php if ($places === []): ?>
<div class="qm-card qm-none"><p><?= t('You may read skills here, but not add them. Ask a project manager.') ?></p></div>
<?php else: ?>
<?php if ($found !== null): ?>
<section class="qm-card" id="found">
    <h3><?= $qm->raw($found['repo']) ?></h3>
    <p class="qm-dim"><?= t('Commit') ?> <code><?= substr($found['commit'], 0, 12) ?></code> (<?= $qm->raw($found['ref']) ?>)<?php if ($found['licence'] !== ''): ?>, <?= t('licence %s', $found['licence']) ?><?php else: ?>, <?= t('no licence is named') ?><?php endif ?></p>
    <?= $qm->form('import', ['address' => $address, 'commit' => $found['commit'], 'ref' => $found['ref']]) ?>
        <ul class="qm-list">
        <?php foreach ($found['packages'] as $i => $p): $usable = in_array($p['state'], ['new', 'changed'], true); $runs = \Kanboard\Plugin\Quartermaster\Model\Risks::running($p['new_risks']); ?>
            <li>
                <label class="qm-check"><input type="checkbox" name="paths[]" value="<?= $qm->raw($p['path']) ?>"<?= $usable ? '' : ' disabled' ?>> <b><?= $qm->raw($p['name']) ?></b> <?= $qm->chip($p['state']) ?></label>
                <?php if ($p['problem'] !== ''): ?><p class="qm-bad"><?= $qm->raw($p['problem']) ?></p><?php endif ?>
                <?php if ($usable): ?>
                <p class="qm-dim"><?= count($p['skills']) === 1 ? t('1 skill') : t('%d skills', count($p['skills'])) ?>, <?= count($p['files']) === 1 ? t('1 changed file') : t('%d changed files', count($p['files'])) ?>, <?= $runs === [] ? t('nothing new that can run') : t('%d new things that can run', count($runs)) ?></p>
                <?php if ($p['new_risks'] !== []): ?><details><summary><?= t('What it can do') ?></summary><?= $this->render('Quartermaster:parts/risks', ['risks' => $p['new_risks']]) ?></details><?php endif ?>
                <details><summary><?= t('What changes') ?></summary><?= $this->render('Quartermaster:parts/changes', ['files' => $p['files']]) ?></details>
                <?php foreach (array_slice($p['warnings'], 0, 5) as $warning): ?><p class="qm-dim"><?= $qm->raw($warning) ?></p><?php endforeach ?>
                <?php endif ?>
            </li>
        <?php endforeach ?>
        </ul>
        <?php $where('where-found') ?>
        <p class="qm-acts"><button type="submit" class="btn btn-blue"><?= t('Bring the chosen ones here') ?></button> <span class="qm-dim"><?= t('They are not released by this.') ?></span></p>
    </form>
</section>
<?php endif ?>
<section class="qm-card">
    <h3><?= t('Upload') ?></h3>
    <p class="qm-dim"><?= t('One skill (a folder with a SKILL.md) or a whole plugin folder.') ?></p>
    <?= $qm->form('add', [], 'enctype="multipart/form-data" data-qm-ask') ?>
        <label for="up-name"><?= t('Name') ?></label>
        <input type="text" name="name" id="up-name" value="<?= $qm->raw($v['name']) ?>" required maxlength="48" pattern="[a-z0-9]+(-[a-z0-9]+)*" placeholder="release-notes" aria-describedby="up-name-help">
        <p class="qm-dim" id="up-name-help"><?= t('Lowercase letters, digits and hyphens. Agents show it before the name of each skill.') ?></p>
        <?php $where('where-up') ?>
        <?= $this->render('Quartermaster:parts/upload') ?>
        <p class="qm-acts"><button type="submit" class="btn btn-blue"><?= t('Save') ?></button></p>
    </form>
</section>
<section class="qm-card">
    <h3><?= t('From GitHub') ?></h3>
    <p class="qm-dim"><?= t('A public repository. You see what is in it first.') ?></p>
    <?= $qm->form('look') ?>
        <div class="qm-fields">
            <label><?= t('Address') ?><input type="text" name="address" value="<?= $qm->raw($address) ?>" required placeholder="https://github.com/owner/skills"></label>
            <label><?= t('Branch or tag, if not the usual one') ?><input type="text" name="ref" value="<?= $qm->raw($ref) ?>"></label>
        </div>
        <p class="qm-acts"><button type="submit" class="btn"><?= t('Look at it') ?></button></p>
    </form>
</section>
<section class="qm-card">
    <h3><?= t('Write one skill') ?></h3>
    <?= $qm->form('add', ['how' => 'text'], 'data-qm-ask') ?>
        <label for="new-name"><?= t('Name') ?></label>
        <input type="text" name="name" id="new-name" value="<?= $qm->raw($v['name']) ?>" required maxlength="48" pattern="[a-z0-9]+(-[a-z0-9]+)*">
        <label for="new-about"><?= t('When should an agent use it?') ?></label>
        <input type="text" name="about" id="new-about" value="<?= $qm->raw($v['about']) ?>" required maxlength="1000">
        <label for="new-text"><?= t('What the agent should do') ?></label>
        <textarea name="text" id="new-text" class="qm-text" rows="10" spellcheck="true"><?= "\n".$qm->raw($v['text']) ?></textarea>
        <?php $where('where-new') ?>
        <p class="qm-acts"><button type="submit" class="btn"><?= t('Save') ?></button></p>
    </form>
</section>
<section class="qm-card">
    <h3><?= t('From a private repository') ?></h3>
    <p><?= t('A computer that has the checkout can send it. Kanboard never needs your Git password.') ?></p>
    <pre class="qm-code">quartermaster push ~/path/to/checkout</pre>
</section>
<?php endif ?>
</div>
