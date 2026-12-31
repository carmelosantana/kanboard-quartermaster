<?php /** The fields of an upload. Dropping files on them works with JavaScript; choosing them works without. */ ?>
<div class="qm-pick" data-qm-drop="form">
    <p data-qm-js hidden><b><?= t('Drop files, a folder or a zip here') ?></b> <?= t('or choose them:') ?></p>
    <div class="qm-fields">
        <label><?= t('Files') ?><input type="file" name="files[]" multiple></label>
        <label><?= t('A whole folder') ?><input type="file" name="files[]" webkitdirectory multiple></label>
        <label><?= t('A zip file') ?><input type="file" name="archive" accept=".zip,application/zip"></label>
    </div>
    <p class="qm-muted" data-qm-chosen role="status"></p>
</div>
