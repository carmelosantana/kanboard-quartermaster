<?php
$qm = $this->quartermaster; $p = $package; $id = ['package_id' => $p['id']]; $git = $p['owner'] === 'git';
$new = $version['state'] === 'saved';
$runs = \Kanboard\Plugin\Quartermaster\Model\Risks::programs($version['risks']);
?>
<div class="qm" data-qm-page="package">
<?= $this->render('Quartermaster:parts/head', ['heading' => $p['name'], 'tab' => $tab, 'waits' => $waits, 'sub' => $qm->raw($p['about'])]) ?>
<p class="qm-dim qm-facts"><?= $p['released'] > 0 ? $qm->chip('released', t('version %d', $p['released'])) : $qm->chip('saved', t('nothing is released')) ?>
    <span><?= $p['project_id'] === 0 ? t('For the whole Kanboard') : $qm->raw($p['project']) ?></span> · <span><?= $git ? t('Git owns it: %s', $p['source']['label']) : t('Edited here') ?></span> · <span><?= $qm->bytes($version['size']) ?></span> · <?= $qm->link(t('Everything that happened'), 'history', $id) ?></p>
<?php if ($p['trouble'] !== ''): ?><p class="qm-note" data-tone="bad"><?= $qm->icon('warn') ?><span><?= $qm->raw($p['trouble']) ?></span></p><?php endif ?>

<?php if ($new && $p['head'] > $p['released']): ?>
<div class="qm-note" data-tone="busy"><?= $qm->icon('clock') ?><div><b><?= t('Version %d is saved and not released.', $p['head']) ?></b> <?= $version['by_agent'] ? t('The agent %s made it.', $version['author']) : t('%s made it.', $version['author']) ?> <?= $qm->raw($version['note']) ?></div>
    <span class="qm-acts"><?= $qm->link(t('What changes'), 'compare', $id + ['from' => $p['released'], 'to' => $p['head']], 'btn') ?>
    <?php if ($p['may_manage'] && !$p['is_agent']): ?><?= $qm->button(t('Release version %d', $p['head']), 'release', $id + ['version' => $p['head']], 'btn btn-blue') ?><?php endif ?></span></div>
<?php endif ?>
<?php foreach ($proposals as $one): ?>
<div class="qm-note" data-tone="busy"><?= $qm->icon('ask') ?><div><b><?= $qm->raw($one['title']) ?></b> <?= t('A suggestion by %s.', $one['author']) ?></div><?= $qm->link(t('Look at it'), 'proposal', ['proposal_id' => $one['id']], 'btn') ?></div>
<?php endforeach ?>

<section class="qm-card" id="files">
    <h3><?= t('Files') ?> <small><?= t('version %d', $version['number']) ?></small></h3>
    <ul class="qm-files">
        <?php $folder = ''; foreach ($version['files'] as $f): $in = dirname($f['path']); if ($in !== $folder): $folder = $in ?><li class="qm-folder"><?= $in === '.' ? t('At the top') : $qm->raw($in) ?></li><?php endif ?>
        <li><?= $qm->link($qm->raw(basename($f['path'])), 'file', $id + ['path' => $f['path']]) ?><?php if ($f['executable']): ?> <em><?= t('may run') ?></em><?php endif ?> <small><?= $qm->bytes($f['size']) ?></small></li>
        <?php endforeach ?>
    </ul>
    <p class="qm-acts"><?= $qm->link($qm->icon('plus').t('New file'), 'file', $id, 'btn') ?></p>
    <details class="qm-more"><summary><?= t('Add or replace files') ?></summary>
    <?= $qm->form('upload', $id + ['base' => $version['number']], 'enctype="multipart/form-data" data-qm-ask') ?>
        <?= $this->render('Quartermaster:parts/upload') ?>
        <label for="up-folder"><?= t('Put them in this folder (leave it empty for the top)') ?></label>
        <input type="text" name="folder" id="up-folder" placeholder="skills/<?= $qm->raw($version['skills'][0]['name'] ?? $p['name']) ?>">
        <?php if (!$git && $p['may_edit']): ?><label class="qm-check"><input type="checkbox" name="whole" value="1"> <?= t('This is the whole package: leave out every file that is not in it') ?></label><?php endif ?>
        <label for="up-note"><?= t('What is new') ?></label><input type="text" name="note" id="up-note" maxlength="300">
        <p class="qm-acts"><button type="submit" class="btn btn-blue"><?= !$git && $p['may_edit'] ? t('Save as a new version') : t('Suggest this') ?></button></p>
    </form></details>
</section>

<section class="qm-card" id="skills">
    <h3><?= t('Skills') ?> <small><?= count($version['skills']) ?></small></h3>
    <dl class="qm-skills"><?php foreach ($version['skills'] as $s): ?><dt><?= $qm->raw($s['name']) ?></dt><dd><?= $s['about'] === '' ? '<span class="qm-bad">'.t('It has no description, so some agents do not load it.').'</span>' : $qm->raw($s['about']) ?></dd><?php endforeach ?></dl>
</section>

<section class="qm-card" id="risks">
    <h3><?= t('What it can do') ?></h3>
    <p><?= $runs === [] ? t('Nothing in it runs. It is text for an agent.') : (count($runs) === 1 ? t('1 thing in it can run.') : t('%d things in it can run.', count($runs))) ?></p>
    <?php if ($version['risks'] !== []): ?><details<?= count($version['risks']) <= 12 ? ' open' : '' ?>><summary><?= t('Show them') ?></summary><?= $this->render('Quartermaster:parts/risks', ['risks' => $version['risks']]) ?></details><?php endif ?>
</section>

<section class="qm-card" id="mine">
    <h3><?= t('For you') ?></h3>
    <?php if ($mine === []): ?>
        <p><?= $p['released'] === 0 ? t('Nobody gets it yet: no version is released.') : t('You do not get this package.') ?></p>
        <?php if ($p['released'] > 0 && !$p['is_agent']): ?><?= $qm->button(t('Give it to me'), 'give', $id + ['scope' => 'user', 'target' => $this->user->getId()]) ?><?php endif ?>
    <?php else: $e = $mine[0]; ?>
        <p><?= $e['install'] === null ? t('Nothing of it is installed on your computers.') : t('Your computers get version %d.', $e['install']['version']) ?>
        <?php if ($e['offered'] !== null && $e['decision'] === ''): ?><?= $qm->link(t('Version %d waits for your yes', $e['offered']['version']), 'decide', $id + ['version' => $e['offered']['version']]) ?><?php elseif ($e['offered'] !== null): ?><?= $e['decision'] === 'no' ? t('You said no to version %d.', $e['offered']['version']) : '' ?> <?= $qm->link(t('Look at it again'), 'decide', $id + ['version' => $e['offered']['version']]) ?><?php endif ?></p>
        <?php if (!$p['is_agent']): ?><p><?= $auto ? t('It updates by itself. Anything new that can run still asks.') : t('You are asked for every version.') ?> <?= $qm->button($auto ? t('Ask me every time') : t('Let it update by itself'), 'byItself', $id + ['on' => $auto ? '0' : '1']) ?></p><?php endif ?>
    <?php endif ?>
</section>

<section class="qm-card" id="who">
    <h3><?= t('Who gets it') ?></h3>
    <?php if ($assignments === []): ?><p class="qm-dim"><?= t('Nobody yet.') ?></p><?php else: ?>
    <?php if ($p['released'] === 0): ?><p class="qm-note" data-tone="busy"><?= $qm->icon('clock') ?><span><?= t('Nobody gets it yet: no version is released.') ?></span></p><?php endif ?>
    <ul class="qm-lines"><?php foreach ($assignments as $a): $mayTake = match ($a['scope']) { 'all' => $site, 'project' => isset($targets['projects'][$a['target']]), default => $p['may_manage'] || $a['target'] === (int) $this->user->getId() }; ?>
        <li><span><b><?= $a['scope'] === 'all' ? t('Everyone') : $qm->raw($a['scope'] === 'project' ? preg_replace('/^the project /', '', $a['to']) : $a['to']) ?></b> <small><?= $a['pinned'] > 0 ? t('stays on version %d', $a['pinned']) : t('follows new releases') ?><?= $a['required'] ? ', '.t('required, and still asks') : '' ?></small></span><?php if ($mayTake): ?><?= $qm->button(t('Take back'), 'takeBack', $id + ['assignment_id' => $a['id']], 'btn', t('Take back from %s', $a['to'])) ?><?php endif ?></li>
    <?php endforeach ?></ul><?php endif ?>
    <?php if ($targets['projects'] !== [] || $targets['people'] !== [] || $site): ?>
    <details class="qm-more"><summary><?= t('Give it to someone') ?></summary>
    <?= $qm->form('give', $id) ?>
        <div class="qm-fields">
        <label><?= t('To') ?><select name="scope">
            <?php if ($site && $p['project_id'] === 0): ?><option value="all"><?= t('Everyone') ?></option><?php endif ?>
            <?php if ($targets['projects'] !== []): ?><optgroup label="<?= t('Projects') ?>"><?php foreach ($targets['projects'] as $t => $name): ?><option value="project:<?= $t ?>"><?= $qm->e($name) ?></option><?php endforeach ?></optgroup><?php endif ?>
            <?php if ($targets['people'] !== []): ?><optgroup label="<?= t('People') ?>"><?php foreach ($targets['people'] as $t => $name): ?><option value="user:<?= $t ?>"><?= $qm->e($name) ?></option><?php endforeach ?></optgroup><?php endif ?>
        </select></label>
        <label><?= t('Version') ?><select name="version"><option value="0"><?= t('Always the newest release') ?></option><?php foreach ($versions as $v): if ($v['state'] === 'released'): ?><option value="<?= $v['number'] ?>"><?= t('Stay on version %d', $v['number']) ?></option><?php endif; endforeach ?></select></label>
        </div>
        <label class="qm-check"><input type="checkbox" name="required" value="1"> <?= t('Say that it is required (people still decide)') ?></label>
        <p class="qm-acts"><button type="submit" class="btn"><?= t('Give') ?></button></p>
    </form></details>
    <?php endif ?>
    <?php if ($people !== null && $people !== []): ?>
    <details class="qm-more"><summary><?= t('People and their computers') ?></summary><ul class="qm-lines">
        <?php foreach ($people as $one): ?><li><span><b><?= $qm->e($one['name'] ?: $one['username']) ?></b> <?= $qm->chip($one['decision'] === 'accepted' ? 'accepted' : $one['decision'], $one['decision'] === 'accepted' ? t('said yes') : '') ?></span>
        <span class="qm-dim"><?php if ($one['devices'] === []): ?><?= t('no computer yet') ?><?php endif ?><?php foreach ($one['devices'] as $d): ?><?= $qm->raw($d['name']) ?> <?= $qm->chip($d['state']) ?> <?php endforeach ?></span></li><?php endforeach ?>
    </ul></details>
    <?php endif ?>
</section>

<section class="qm-card" id="versions">
    <h3><?= t('Versions') ?></h3>
    <ul class="qm-lines"><?php foreach ($versions as $v): ?>
        <li><span><b><?= t('Version %d', $v['number']) ?></b> <?= $qm->chip($v['state']) ?> <?= $qm->raw($v['note']) ?><br><small><?= $qm->raw($v['author']) ?><?= $v['by_agent'] ? ' ('.t('agent').')' : '' ?>, <?= $qm->time($v['created_at']) ?><?php if ($v['commit'] !== ''): ?>, <code><?= substr($v['commit'], 0, 10) ?></code><?php endif ?><?php if ($v['reason'] !== ''): ?>. <?= $qm->raw($v['reason']) ?><?php endif ?></small></span>
        <span class="qm-acts"><?= $qm->link(t('Compare'), 'compare', $id + ['from' => $v['base'], 'to' => $v['number']], 'btn') ?>
            <?php if ($p['may_manage'] && !$p['is_agent'] && $v['state'] === 'saved' && $v['number'] > $p['released']): ?><?= $qm->button(t('Release'), 'release', $id + ['version' => $v['number']], 'btn', t('Release version %d', $v['number'])) ?><?php endif ?>
            <?php if ($p['may_manage'] && $v['state'] === 'released'): ?><details class="qm-pop"><summary class="btn"><?= t('Take back') ?></summary><?= $qm->form('recall', $id + ['version' => $v['number']]) ?><label><?= t('Why?') ?><input type="text" name="reason" maxlength="190"></label><button type="submit" class="btn btn-red"><?= t('Take back version %d', $v['number']) ?></button></form></details><?php endif ?>
            <?php if (!$git && $p['may_edit'] && $v['number'] < $p['head']): ?><?= $qm->button(t('Bring back'), 'restore', $id + ['version' => $v['number']], 'btn', t('Bring back version %d as a new one', $v['number'])) ?><?php endif ?></span></li>
    <?php endforeach ?></ul>
</section>

<?php if ($p['may_manage']): ?>
<section class="qm-card" id="settings">
    <h3><?= t('Settings') ?></h3>
    <?php $which = $p['agents']['only'] !== [] ? 'only' : ($p['agents']['not'] !== [] ? 'not' : ''); $named = $which === '' ? [] : $p['agents'][$which]; ?>
    <details><summary><?= t('For which agents') ?>: <?= $which === '' ? t('all') : ($which === 'only' ? t('only') : t('all but')).' '.implode(', ', array_map($qm->agent(...), $named)) ?></summary>
    <?= $qm->form('agents', $id) ?>
        <fieldset class="qm-checks"><legend class="qm-vh"><?= t('For which agents') ?></legend>
        <?php foreach (['' => t('Every agent'), 'only' => t('Only the chosen ones'), 'not' => t('All but the chosen ones')] as $value => $label): ?><label class="qm-check"><input type="radio" name="which" value="<?= $value ?>"<?= $value === $which ? ' checked' : '' ?>> <?= $label ?></label><?php endforeach ?></fieldset>
        <fieldset class="qm-checks"><legend class="qm-vh"><?= t('Agents') ?></legend><?php foreach ($qm->agents() as $agent => $label): ?><label class="qm-check"><input type="checkbox" name="agents[]" value="<?= $agent ?>"<?= in_array($agent, $named, true) ? ' checked' : '' ?>> <?= $label ?></label><?php endforeach ?></fieldset>
        <p class="qm-acts"><button type="submit" class="btn"><?= t('Save') ?></button></p>
    </form></details>
    <?php if (!$p['is_agent']): ?>
    <details><summary><?= t('Who owns it') ?>: <?= $git ? $qm->raw($p['source']['label']) : t('this Kanboard') ?></summary>
    <?php if ($git && ($p['source']['kind'] ?? '') === 'github'): ?><p><?= t('Last look for new commits:') ?> <?= $qm->time($p['checked_at']) ?> <?= $qm->button(t('Look now'), 'check', $id) ?></p><?php endif ?>
    <?php if ($git): ?><p><?= t('If this Kanboard takes it over, it is edited here, and the repository no longer counts.') ?></p><?= $qm->button(t('Edit it here from now on'), 'owner', $id + ['owner' => 'board']) ?>
    <?php else: ?><?= $qm->form('owner', $id + ['owner' => 'git']) ?><p><?= t('If Git takes it over, it is only read here, and changes made here are suggestions.') ?></p><div class="qm-fields">
        <label><?= t('Repository') ?><input type="text" name="repo" required placeholder="github.com/owner/skills"></label><label><?= t('Folder in it') ?><input type="text" name="path" placeholder="plugins/<?= $qm->raw($p['name']) ?>"></label><label><?= t('Branch') ?><input type="text" name="ref" placeholder="main"></label></div>
        <p class="qm-acts"><button type="submit" class="btn"><?= t('Give it to Git') ?></button></p></form><?php endif ?>
    </details>
    <details><summary><?= t('Delete it') ?></summary>
    <?= $qm->form('delete', $id) ?><p><?= t('Every version goes, and computers remove it on their next sync. This cannot be undone.') ?></p>
        <label for="delete-name"><?= t('Type the name to be sure') ?></label><input type="text" name="name" id="delete-name" required autocomplete="off" placeholder="<?= $qm->raw($p['name']) ?>">
        <p class="qm-acts"><button type="submit" class="btn btn-red"><?= t('Delete it for everyone') ?></button></p></form></details>
    <?php endif ?>
</section>
<?php endif ?>
</div>
