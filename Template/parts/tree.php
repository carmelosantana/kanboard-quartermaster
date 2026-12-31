<?php /** The files of a package by folder, as links. The editor draws its own from the same data once it runs. */ $qm = $this->quartermaster; ?>
<?php foreach ($tree as $name => $node): if (str_ends_with((string) $name, '/')): ?>
<details open><summary><?= $qm->icon('folder-open-o') ?> <?= $qm->raw(rtrim((string) $name, '/')) ?></summary><div><?= $this->render('Quartermaster:parts/tree', ['tree' => $node, 'id' => $id, 'active' => $active]) ?></div></details>
<?php else: ?><a class="qm-file" href="<?= $qm->href('package', $id + ['path' => $node['path']]) ?>"<?= $node['path'] === $active ? ' aria-current="true"' : '' ?>><?= $qm->icon($node['executable'] ? 'terminal' : 'file-text-o') ?> <span><?= $qm->raw((string) $name) ?></span></a>
<?php endif; endforeach ?>
