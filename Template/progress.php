<?php
/**
 * The progress page of a restore or a move ($op), sent before any row is copied. With the maintenance lease it
 * carries the one-time unlock code ($code), which exists only in this response; a move without the lease has none.
 * lifeboat.js polls the status endpoint and marks the steps ($steps: RESTORE_STEPS or MOVE_STEPS ids). A move's
 * config lines ($config_lines) are in the page from the start, hidden until the progress says done: they are never
 * stored anywhere. Once done, lifeboat.js fills in how long it took, the single-precision columns and the columns
 * not copied. When the
 * status poll stops answering, .lifeboat-on-gone says what that means for this operation.
 */
$op ??= 'restore';
$code ??= null;
$config_lines ??= null;
$move = $op === 'move';
$labels = [
    'preflight' => $move ? t('Check the values against the target') : t('Check the archive'),
    'lease' => t('Maintenance mode on'),
    'drain' => t('Wait for running requests to finish'),
    'safety' => t('Safety backup of the current database'),
    'stage' => t('Unpack attachments'),
    'copy' => t('Copy and verify the data'),
    'files' => t('Put attachments in place'),
    'sessions' => t('End every session'),
    'target' => t('Check the target database'),
    'snapshot' => t('Read a consistent snapshot of the current database'),
    'build' => t('Build the tables on the target'),
];
$messages = $move ? [
    'lease-held' => \Kanboard\Plugin\Lifeboat\Model\ErrorText::leaseHeld(),
    'stopped' => t('The move stopped without finishing (the server ended it). The current database was not changed. Kanboard may still be in maintenance: use your unlock code on the maintenance page, or ./cli lifeboat:unlock.'),
    'target-untouched' => \Kanboard\Plugin\Lifeboat\Model\ErrorText::targetState('untouched'),
    'target-created_empty' => \Kanboard\Plugin\Lifeboat\Model\ErrorText::targetState('created_empty'),
    'target-left_as_is' => \Kanboard\Plugin\Lifeboat\Model\ErrorText::targetState('left_as_is'),
] : [
    'database-restored' => t('The database was put back from the safety backup.'),
    'database-not_restored' => t('The database could not be put back from the safety backup. Restore the safety backup from the command line.'),
    'lease-held' => \Kanboard\Plugin\Lifeboat\Model\ErrorText::leaseHeld(),
    'stopped' => t('The restore stopped without finishing (the server ended it). Kanboard may still be in maintenance: use your unlock code on the maintenance page, or ./cli lifeboat:unlock.'),
    'lease-released' => t('Maintenance mode is off; the current data is as it was.'),
];
?>
<?= $this->render('Lifeboat:tabs', ['tab' => $op]) ?>

<?php if ($code !== null): ?>
<div class="lifeboat-unlock">
    <p><strong><?= $this->text->e(t('Your one-time unlock code:')) ?></strong></p>
    <p><code class="lifeboat-code"><?= $this->text->e($code) ?></code></p>
    <p><strong><?= $this->text->e(t('Do not reload this page.')) ?></strong>
    <?= $this->text->e($move
        ? t('Write the code down now; it is shown only here. If the move stops part-way and Kanboard stays in maintenance, this code on the maintenance page (or ./cli lifeboat:unlock) is the way out.')
        : t('Write the code down now; it is shown only here. If the restore stops part-way, Kanboard stays in maintenance, and this code on the maintenance page (or ./cli lifeboat:unlock) is the way out.')) ?></p>
</div>
<?php else: ?>
<p><strong><?= $this->text->e(t('Do not reload this page.')) ?></strong></p>
<?php endif ?>

<ol class="lifeboat-steps" data-op="<?= $this->text->e($op) ?>" data-status-url="<?= $this->url->href('LifeboatStatusController', 'status', ['plugin' => 'Lifeboat']) ?>"
    <?php foreach ($messages as $key => $text): ?>
    data-msg-<?= $key ?>="<?= $this->text->e($text) ?>"
    <?php endforeach ?>>
    <?php foreach ($steps as $step): ?>
    <li data-step="<?= $this->text->e($step) ?>"><?= $this->text->e($labels[$step] ?? $step) ?></li>
    <?php endforeach ?>
</ol>
<p class="lifeboat-progress-message" hidden></p>
<?php if ($move): ?>
<?php if ($config_lines !== null): ?>
<div class="lifeboat-config-lines lifeboat-on-done" hidden>
    <p><strong><?= $this->text->e(t('The move is done and verified. The current database was not changed.')) ?></strong>
    <span class="lifeboat-elapsed" data-msg="<?= $this->text->e(t('It took %s seconds.', '{seconds}')) ?>"></span></p>
    <div class="lifeboat-single-columns" hidden>
        <p><?= $this->text->e(t('Columns compared at single precision (4-byte floats):')) ?></p>
        <ul></ul>
    </div>
    <div class="lifeboat-dropped-columns" hidden>
        <p><?= $this->text->e(t('Columns not copied (the target has no such column):')) ?></p>
        <ul></ul>
    </div>
    <p><?= $this->text->e(t('To switch, put these lines in config.php (the password where it says <password>):')) ?></p>
    <pre><?= $this->text->e(implode("\n", $config_lines['config'])) ?></pre>
    <p><?= $this->text->e(t('Or set these environment variables:')) ?></p>
    <pre><?= $this->text->e(implode("\n", $config_lines['env'])) ?></pre>
    <p><?= $this->text->e(t('Then restart Kanboard. To roll back, keep the current settings.')) ?></p>
</div>
<?php endif ?>
<p class="lifeboat-on-gone" hidden><?= $this->text->e(t('This page lost contact with Kanboard and stopped following the move. The move may still be running: wait a minute, then open Settings → Lifeboat; its outcome is recorded in the lifeboat_log table.')) ?></p>
<?php else: ?>
<p class="lifeboat-on-gone" hidden><?= $this->text->e(t('Your session has ended: a restore ends every session. Log in with the archive\'s credentials; the restore\'s outcome is recorded in the lifeboat_log table.')) ?></p>
<?php endif ?>
