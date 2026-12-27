<?php /** The fields of an upload. Dropping files on them works with JavaScript; choosing them works without. */ ?>
<div class="qm-drop" data-qm-drop>
    <p class="qm-hint" data-qm-only hidden><b><?= t('Drop files, a folder or a zip here') ?></b> <?= t('or choose them:') ?></p>
    <div class="qm-fields">
        <label><?= t('Files') ?><input type="file" name="files[]" multiple></label>
        <label><?= t('A whole folder') ?><input type="file" name="files[]" webkitdirectory multiple></label>
        <label><?= t('A zip file') ?><input type="file" name="archive" accept=".zip,application/zip"></label>
    </div>
    <p class="qm-dim" data-qm-chosen role="status"></p>
</div>
