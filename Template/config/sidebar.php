<?php
$route = $this->app->getRouterAction();
$current = match ($route) {
    'upload', 'preflight', 'run' => 'restore',
    'moveCheck', 'moveRun' => 'move',
    default => $route,
};
?>
<?php foreach ([
    'backups' => t('Lifeboat · Backups'),
    'restore' => t('Lifeboat · Restore'),
    'move' => t('Lifeboat · Move database'),
    'key' => t('Lifeboat · Key'),
] as $action => $label): ?>
    <li <?= $current === $action ? $this->app->checkMenuSelection('LifeboatController', $route, 'Lifeboat') : '' ?>>
        <?= $this->url->link($label, 'LifeboatController', $action, ['plugin' => 'Lifeboat']) ?>
    </li>
<?php endforeach ?>
