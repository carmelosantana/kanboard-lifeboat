<?php
// Shared page heading and route-local assets for Lifeboat's settings pages and progress views.
$title = match ($tab) {
    'backups' => t('Backups'),
    'restore' => t('Restore'),
    'move' => t('Move database'),
    'key' => t('Key'),
};
?>
<?= $this->asset->css('plugins/Lifeboat/Assets/css/lifeboat.css') ?>
<?= $this->asset->js('plugins/Lifeboat/Assets/js/lifeboat.js') ?>
<div class="page-header">
    <h2><?= t('Lifeboat') ?> · <?= $title ?></h2>
</div>
