<?php $waits = $this->quartermaster->waits((int) $user['id']); ?>
<li <?= $this->app->checkMenuSelection('QuartermasterController', 'waiting', 'Quartermaster') ?>><?= $this->url->link(t('My skills').($waits > 0 ? ' ('.$waits.')' : ''), 'QuartermasterController', 'waiting', ['plugin' => 'Quartermaster']) ?></li>
