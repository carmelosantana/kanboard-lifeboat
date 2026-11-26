<?php
/** The tab strip of Settings → Lifeboat, plus its assets (no inline script: CSP). $tab names the current tab. */
?>
<?= $this->asset->css('plugins/Lifeboat/Assets/css/lifeboat.css') ?>
<?= $this->asset->js('plugins/Lifeboat/Assets/js/lifeboat.js') ?>
<div class="page-header">
    <h2>Lifeboat</h2>
    <ul class="lifeboat-tabs">
        <?php foreach (['backups' => t('Backups'), 'restore' => t('Restore'), 'move' => t('Move database'), 'key' => t('Key')] as $action => $label): ?>
        <li<?= $tab === $action ? ' class="active"' : '' ?>>
            <?= $this->url->link($this->text->e($label), 'LifeboatController', $action, ['plugin' => 'Lifeboat']) ?>
        </li>
        <?php endforeach ?>
    </ul>
</div>
