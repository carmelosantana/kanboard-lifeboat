<?php
/**
 * The restore's progress page, sent the moment the maintenance lease is taken and before any row is copied. It
 * carries the one-time unlock code ($code), which exists only in this response. lifeboat.js polls the status
 * endpoint and marks the steps ($steps: RESTORE_STEPS ids).
 */
$labels = [
    'preflight' => t('Check the archive'),
    'lease' => t('Maintenance mode on'),
    'drain' => t('Wait for running requests to finish'),
    'safety' => t('Safety backup of the current database'),
    'stage' => t('Unpack attachments'),
    'copy' => t('Copy and verify the data'),
    'files' => t('Put attachments in place'),
    'sessions' => t('End every session'),
];
?>
<?= $this->render('Lifeboat:tabs', ['tab' => 'restore']) ?>

<div class="lifeboat-unlock">
    <p><strong><?= $this->text->e(t('Your one-time unlock code:')) ?></strong></p>
    <p><code class="lifeboat-code"><?= $this->text->e($code) ?></code></p>
    <p><strong><?= $this->text->e(t('Do not reload this page.')) ?></strong>
    <?= $this->text->e(t('Write the code down now; it is shown only here. If the restore stops part-way, Kanboard stays in maintenance, and this code on the maintenance page (or ./cli lifeboat:unlock) is the way out.')) ?></p>
</div>

<ol class="lifeboat-steps" data-op="restore" data-status-url="<?= $this->url->href('LifeboatStatusController', 'status', ['plugin' => 'Lifeboat']) ?>"
    data-msg-database-restored="<?= $this->text->e(t('The database was put back from the safety backup.')) ?>"
    data-msg-database-not_restored="<?= $this->text->e(t('The database could not be put back from the safety backup. Restore the safety backup from the command line.')) ?>"
    data-msg-lease-held="<?= $this->text->e(t('Kanboard is still in maintenance: clear it with your unlock code on the maintenance page, or ./cli lifeboat:unlock.')) ?>"
    data-msg-stopped="<?= $this->text->e(t('The restore stopped without finishing (the server ended it). Kanboard may still be in maintenance: use your unlock code on the maintenance page, or ./cli lifeboat:unlock.')) ?>"
    data-msg-lease-released="<?= $this->text->e(t('Maintenance mode is off; the current data is as it was.')) ?>">
    <?php foreach ($steps as $step): ?>
    <li data-step="<?= $this->text->e($step) ?>"><?= $this->text->e($labels[$step] ?? $step) ?></li>
    <?php endforeach ?>
</ol>
<p class="lifeboat-progress-message" hidden></p>
<p class="lifeboat-session-ended" hidden><?= $this->text->e(t('Your session has ended: a restore ends every session. Log in with the archive\'s credentials; the restore\'s outcome is recorded in the lifeboat_log table.')) ?></p>
