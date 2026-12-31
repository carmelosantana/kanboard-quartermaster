<?php /** Who may see and change a new package. */ $qm = $this->quartermaster; ?>
<label><?= t('Who may see and change it') ?><select name="project_id"><?php foreach ($places as $place => $label): ?><option value="<?= $place ?>"<?= (string) $place === ($chosen ?? '') ? ' selected' : '' ?>><?= $qm->e($label) ?></option><?php endforeach ?></select></label>
