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
<h3><?= $this->text->e(t('Confirm the target')) ?></h3>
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
    <?= $this->form->label(t('The target database\'s password, again'), 'password') ?>
    <input type="password" name="password" id="form-password" autocomplete="off">
    <?php endif ?>
    <label><input type="checkbox" name="lease" value="1" checked> <?= $this->text->e(t('Maintenance mode during the copy (recommended)')) ?></label>
    <p class="form-help"><?= $this->text->e(t('With it, Kanboard waits for running requests and keeps everyone out until the copy ends, and you get a one-time unlock code: write it down. Without it, the site stays up, and whatever is written after the copy starts does not reach the new database.')) ?></p>
    <?= $this->form->label($mode === 'password' ? t('Your password') : t('Your current two-factor code'), 'secret') ?>
    <?= $this->form->password('secret', [], [], ['required', $mode === 'password' ? 'autocomplete="current-password"' : 'autocomplete="one-time-code"']) ?>
    <p class="form-help"><?= $this->text->e(t('A web request is subject to the server\'s time limit: for a large Kanboard, use ./cli lifeboat:migrate.')) ?></p>
    <div class="form-actions">
        <button type="submit" class="btn btn-red"><?= $this->text->e(t('Move the database')) ?></button>
        <?= $this->url->link(t('Cancel'), 'LifeboatController', 'move', ['plugin' => 'Lifeboat']) ?>
    </div>
</form>
<?php endif ?>

<?php else: ?>
<form method="post" action="<?= $this->url->href('LifeboatController', 'moveCheck', ['plugin' => 'Lifeboat']) ?>" autocomplete="off">
    <?= $this->form->csrf() ?>
    <p><?= $this->text->e(t('Copy this Kanboard\'s database into a new, empty database on another engine. The current database is not changed; you switch to the new one yourself, with the settings shown at the end.')) ?></p>
    <?= $this->form->label(t('Engine'), 'driver') ?>
    <select name="driver" id="form-driver">
        <?php foreach ($engines as $value => $label): ?>
        <option value="<?= $value ?>"<?= $field('driver') === $value ? ' selected' : '' ?>><?= $this->text->e($label) ?></option>
        <?php endforeach ?>
    </select>
    <fieldset>
        <legend><?= $this->text->e(t('MySQL / MariaDB or Postgres: an empty database you created')) ?></legend>
        <?php foreach (['hostname' => t('Host'), 'port' => t('Port (empty for the default)'), 'database' => t('Database name'), 'username' => t('User')] as $name => $label): ?>
        <?= $this->form->label($label, $name) ?>
        <input type="text" name="<?= $name ?>" id="form-<?= $name ?>" value="<?= $this->text->e($field($name)) ?>" autocomplete="off" spellcheck="false">
        <?php endforeach ?>
        <?= $this->form->label(t('Password'), 'password') ?>
        <input type="password" name="password" id="form-password" autocomplete="off">
        <p class="form-help"><?= $this->text->e(t('A MySQL server that needs SSL files: use ./cli lifeboat:migrate, which takes them.')) ?></p>
    </fieldset>
    <fieldset>
        <legend><?= $this->text->e(t('SQLite: a new file in Kanboard\'s data directory')) ?></legend>
        <?= $this->form->label(t('File name (such as kanboard-new.sqlite)'), 'filename') ?>
        <input type="text" name="filename" id="form-filename" value="<?= $this->text->e($field('filename')) ?>" autocomplete="off" spellcheck="false" pattern="[a-z0-9][a-z0-9._\-]{0,62}\.sqlite">
    </fieldset>
    <div class="form-actions">
        <button type="submit" class="btn btn-blue"><?= $this->text->e(t('Check the target')) ?></button>
    </div>
</form>
<?php endif ?>
