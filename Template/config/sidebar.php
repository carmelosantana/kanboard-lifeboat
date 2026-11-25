<li <?= $this->app->checkMenuSelection('LifeboatController', '', 'Lifeboat') ?>>
    <?= $this->url->link('Lifeboat', 'LifeboatController', 'backups', ['plugin' => 'Lifeboat']) ?>
</li>
