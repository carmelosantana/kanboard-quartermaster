<?php /** What a change does: what is new and can run, then the files. */ $qm = $this->quartermaster; $running = \Kanboard\Plugin\Quartermaster\Model\Risks::running($risks); ?>
<?php if ($risks !== []): ?><div class="qm-riskhead"><?= $qm->icon('exclamation-triangle') ?> <?= $running !== [] ? $qm->news($running) : t('New in what the text tells an agent.') ?></div><?= $this->render('Quartermaster:parts/warnings', ['risks' => $risks]) ?>
<?php else: ?><p class="qm-muted"><?= t('Nothing new that can run, and no new access.') ?></p><?php endif ?>
<?= $this->render('Quartermaster:parts/changes', ['files' => $files] + (isset($package_id) ? ['package_id' => $package_id, 'number' => $number] : [])) ?>
