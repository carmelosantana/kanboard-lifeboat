<?php
/**
 * Settings → Lifeboat → Move database (spec: Flows → Move, step 1; UI). Step 1 is the target form; step 2 ($target
 * set) shows the target's identity to confirm, with the re-auth and lease fields. The password field is
 * write-only: it is never filled in, and step 2 asks for it again. The other settings ride along as hidden
 * fields, in this request only. No file path is taken here: the SSL files of a MySQL target are for the command
 * line (./cli lifeboat:migrate).
 * Params from LifeboatController::renderMove: $web_move, $can_finish_early, $mode, $form (driver, hostname, port,
 * database, username, filename), $target (?{identity, engine}), $error, $details (the rows a refusal names).
 */
$engines = ['sqlite' => 'SQLite', 'mysql' => 'MySQL / MariaDB', 'postgres' => 'Postgres'];
$field = fn (string $name): string => (string) ($form[$name] ?? '');
?>
<?= $this->render('Lifeboat:tabs', ['tab' => 'move']) ?>
<div data-slot="settings-page" data-layout="split">

    <?php if ($error !== null): ?>
    <p class="alert alert-error lifeboat-error"><?= $this->text->e($error) ?></p>
    <?php if (!empty($details)): ?>
    <ul class="lifeboat-findings">
        <?php foreach ($details as $line): ?>
        <li><?= $this->text->e($line) ?></li>
        <?php endforeach ?>
    </ul>
    <?php endif ?>
    <?php endif ?>

    <?php if (!$web_move): ?>
    <p class="alert"><?= $this->text->e(\Kanboard\Plugin\Lifeboat\Model\ErrorText::code('web_restore_disabled', ['op' => 'move'])) ?></p>

    <?php elseif (!$can_finish_early): ?>
    <p class="alert alert-error lifeboat-no-early"><?= $this->text->e(\Kanboard\Plugin\Lifeboat\Controller\LifeboatController::moveNoEarlyResponse()) ?></p>

    <?php elseif ($target !== null): ?>
    <section data-slot="settings-section" data-tone="danger" data-own-actions>
        <header><h3><?= t('Confirm the target') ?></h3></header>
        <div data-part="body">
            <div class="lifeboat-control">
                <p><?= $this->text->e(t('Lifeboat reached this database, and it is empty:')) ?></p>
                <p><strong><?= $this->text->e($engines[$target['engine']] ?? $target['engine']) ?></strong> <code class="lifeboat-identity"><?= $this->text->e($target['identity']) ?></code></p>
                <p><?= $this->text->e(t('Kanboard\'s own migrations build the tables there, then every row is copied from a consistent snapshot and verified. The current database is not changed. When the move is done, you get the settings to switch to the new database.')) ?></p>
            </div>
            <?php if ($mode === 'none'): ?>
            <p class="alert"><?= $this->text->e(\Kanboard\Plugin\Lifeboat\Model\ErrorText::cliOnly()) ?></p>
            <?php else: ?>
            <form method="post" action="<?= $this->url->href('LifeboatController', 'moveRun', ['plugin' => 'Lifeboat']) ?>" autocomplete="off">
                <?= $this->form->csrf() ?>
                <?php foreach (['driver', 'hostname', 'port', 'database', 'username', 'filename'] as $name): ?>
                <input type="hidden" name="<?= $name ?>" value="<?= $this->text->e($field($name)) ?>">
                <?php endforeach ?>
                <input type="hidden" name="identity" value="<?= $this->text->e($target['identity']) ?>">
                <?php if ($target['engine'] !== 'sqlite'): ?>
                <div data-slot="setting" data-kind="secret" data-width="lg">
                    <?= $this->form->label(t('Target database password'), 'password') ?>
                    <p class="form-help" data-part="desc" id="lifeboat-move-target-password-desc"><?= t('Re-enter the password you used to check the target database.') ?></p>
                    <div data-part="control">
                        <?= $this->form->password('password', [], [], ['autocomplete="off"', 'aria-describedby="lifeboat-move-target-password-desc"']) ?>
                    </div>
                </div>
                <?php endif ?>
                <div data-slot="setting" data-kind="toggle" data-width="sm">
                    <label for="form-lease"><?= t('Maintenance mode during the copy (recommended)') ?></label>
                    <p class="form-help" data-part="desc" id="lifeboat-move-lease-desc"><?= t('With it, Kanboard waits for running requests and keeps everyone out until the copy ends, and you get a one-time unlock code: write it down. Without it, the site stays up, and whatever is written after the copy starts does not reach the new database.') ?></p>
                    <div data-part="control">
                        <input type="checkbox" id="form-lease" name="lease" value="1" checked aria-describedby="lifeboat-move-lease-desc">
                    </div>
                </div>
                <div data-slot="setting" data-kind="secret" data-width="<?= $mode === 'password' ? 'lg' : 'sm' ?>">
                    <?= $this->form->label($mode === 'password' ? t('Your password') : t('Your current two-factor code'), 'secret') ?>
                    <p class="form-help" data-part="desc" id="lifeboat-move-secret-desc"><?= t('Confirm your identity before copying the database. A web request is subject to the server\'s time limit: for a large Kanboard, use ./cli lifeboat:migrate.') ?></p>
                    <div data-part="control">
                        <?= $this->form->password('secret', [], [], ['required', $mode === 'password' ? 'autocomplete="current-password"' : 'autocomplete="one-time-code"', 'aria-describedby="lifeboat-move-secret-desc"']) ?>
                    </div>
                </div>
                <div class="form-actions">
                    <button type="submit" class="btn btn-red"><?= $this->text->e(t('Move the database')) ?></button>
                    <?= $this->url->link(t('Cancel'), 'LifeboatController', 'move', ['plugin' => 'Lifeboat']) ?>
                </div>
            </form>
            <?php endif ?>

        </div>
    </section>

    <?php else: ?>
    <section data-slot="settings-section" data-own-actions>
        <header><h3><?= t('Choose a target database') ?></h3></header>
        <form method="post" data-part="body" action="<?= $this->url->href('LifeboatController', 'moveCheck', ['plugin' => 'Lifeboat']) ?>" autocomplete="off">
            <?= $this->form->csrf() ?>
            <p><?= $this->text->e(t('Copy this Kanboard\'s database into a new, empty database on another engine. The current database is not changed; you switch to the new one yourself, with the settings shown at the end.')) ?></p>
            <div data-slot="setting" data-width="md">
                <?= $this->form->label(t('Engine'), 'driver') ?>
                <p class="form-help" data-part="desc" id="lifeboat-move-engine-desc"><?= t('Choose the database engine for the copy.') ?></p>
                <div data-part="control">
                    <select name="driver" id="form-driver" aria-describedby="lifeboat-move-engine-desc">
                        <?php foreach ($engines as $value => $label): ?>
                        <option value="<?= $value ?>"<?= $field('driver') === $value ? ' selected' : '' ?>><?= $this->text->e($label) ?></option>
                        <?php endforeach ?>
                    </select>
                </div>
            </div>
            <fieldset>
                <legend><?= t('MySQL / MariaDB or Postgres: an empty database you created') ?></legend>
                <?php foreach ([
                'hostname' => [t('Host'), t('Enter the hostname or IP address of the database server.'), 'lg'],
                'port' => [t('Port'), t('Leave blank to use the default port for the selected engine.'), 'xs'],
                'database' => [t('Database name'), t('Enter the name of the empty database you created.'), 'md'],
                'username' => [t('User'), t('Enter a database user that can create tables and write rows on the target.'), 'md'],
                ] as $name => [$label, $description, $width]): ?>
                <div data-slot="setting" data-width="<?= $width ?>">
                    <?= $this->form->label($label, $name) ?>
                    <p class="form-help" data-part="desc" id="lifeboat-move-<?= $name ?>-desc"><?= $description ?></p>
                    <div data-part="control">
                        <input type="text" name="<?= $name ?>" id="form-<?= $name ?>" value="<?= $this->text->e($field($name)) ?>" autocomplete="off" spellcheck="false" aria-describedby="lifeboat-move-<?= $name ?>-desc">
                    </div>
                </div>
                <?php endforeach ?>
                <div data-slot="setting" data-kind="secret" data-width="lg">
                    <?= $this->form->label(t('Password'), 'password') ?>
                    <p class="form-help" data-part="desc" id="lifeboat-move-password-desc"><?= t('Enter the target database user’s password. If a MySQL server needs SSL files, use ./cli lifeboat:migrate.') ?></p>
                    <div data-part="control">
                        <?= $this->form->password('password', [], [], ['autocomplete="off"', 'aria-describedby="lifeboat-move-password-desc"']) ?>
                    </div>
                </div>
            </fieldset>
            <fieldset>
                <legend><?= t('SQLite: a new file in Kanboard\'s data directory') ?></legend>
                <div data-slot="setting" data-width="lg">
                    <?= $this->form->label(t('File name'), 'filename') ?>
                    <p class="form-help" data-part="desc" id="lifeboat-move-file-desc"><?= t('Use a new file name ending in .sqlite, such as kanboard-new.sqlite.') ?></p>
                    <div data-part="control">
                        <input type="text" name="filename" id="form-filename" value="<?= $this->text->e($field('filename')) ?>" autocomplete="off" spellcheck="false" pattern="[a-z0-9][a-z0-9._\-]{0,62}\.sqlite" aria-describedby="lifeboat-move-file-desc">
                    </div>
                </div>
            </fieldset>
            <div class="form-actions">
                <button type="submit" class="btn btn-blue"><?= $this->text->e(t('Check the target')) ?></button>
            </div>
        </form>
    </section>
    <?php endif ?>
</div>
