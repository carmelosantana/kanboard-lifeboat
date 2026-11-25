<?php
/**
 * Settings → Lifeboat → Backups: the exposure warning, the create form (lifeboat.js posts it and shows the steps)
 * and the archive list. $archives, $exposure (ExposureCheck::status()), $curl, $application_url_set, $skipped come from
 * LifeboatController::backups.
 */
?>
<?= $this->render('Lifeboat:tabs', ['tab' => 'backups']) ?>

<?php $exposureState = $exposure['state'] ?? 'none' ?>
<?php if ($exposureState === 'served'): ?>
<p class="alert alert-error lifeboat-exposed">
    <?= $this->text->e(t('Your web server serves Lifeboat\'s archive directory: anyone can download your backups. Block the data/ directory in the web server now (Kanboard\'s own nginx and .htaccess rules do).')) ?>
</p>
<?php elseif ($exposureState === 'unknown'): ?>
<p class="alert lifeboat-exposure-unknown">
    <?= $this->text->e($curl
        ? t('Lifeboat could not check whether the web server serves its archives (the application URL did not answer).')
        : t('Lifeboat cannot check whether the web server serves its archives: this PHP has no curl extension.')) ?>
</p>
<?php elseif (!$application_url_set): ?>
<p class="alert lifeboat-note">
    <?= $this->text->e(t('Set the application URL in the application settings so Lifeboat can check that the web server does not serve its archives.')) ?>
</p>
<?php endif ?>
<?php if ($exposureState !== 'none'): ?>
<form method="post" class="lifeboat-inline lifeboat-exposure-check" action="<?= $this->url->href('LifeboatController', 'exposure', ['plugin' => 'Lifeboat']) ?>">
    <?= $this->form->csrf() ?>
    <span class="form-help"><?= $this->text->e(t('Archive exposure checked %s.', $this->dt->datetime((int) $exposure['checked_at']))) ?></span>
    <button type="submit" class="btn"><?= $this->text->e(t('Check now')) ?></button>
</form>
<?php endif ?>

<form method="post" class="lifeboat-action" data-op="backup"
      action="<?= $this->url->href('LifeboatController', 'create', ['plugin' => 'Lifeboat']) ?>"
      data-status-url="<?= $this->url->href('LifeboatStatusController', 'status', ['plugin' => 'Lifeboat']) ?>">
    <?= $this->form->csrf() ?>
    <fieldset>
        <legend><?= $this->text->e(t('New backup')) ?></legend>
        <?= $this->form->checkbox('include_files', t('Include attachments'), 1, true) ?>
        <?= $this->form->label(t('Passphrase (optional, for a copy that opens on another Kanboard)'), 'passphrase') ?>
        <?= $this->form->password('passphrase', [], [], ['autocomplete="new-password"']) ?>
        <p class="form-help"><?= $this->text->e(t('Without a passphrase the archive is encrypted with this instance\'s key. A long backup that the host stops part-way is discarded; use ./cli lifeboat:backup or the scheduled backup instead.')) ?></p>
        <div class="form-actions">
            <button type="submit" class="btn btn-blue"><?= $this->text->e(t('Create backup')) ?></button>
        </div>
        <ol class="lifeboat-steps" hidden>
            <li data-step="backup"><?= $this->text->e(t('Export, encrypt and store the archive')) ?></li>
        </ol>
        <p class="lifeboat-progress-message" hidden></p>
    </fieldset>
</form>

<h3><?= $this->text->e(t('Archives')) ?></h3>
<?php if (empty($archives)): ?>
<p class="alert"><?= $this->text->e(t('No backups yet.')) ?></p>
<?php else: ?>
<p class="lifeboat-sensitive"><?= $this->text->e(t('A backup contains password hashes, 2FA secrets and API tokens. Keep a downloaded copy as safe as the database itself.')) ?></p>
<table class="table-striped lifeboat-archives">
    <tr>
        <th><?= $this->text->e(t('Created')) ?></th>
        <th><?= $this->text->e(t('Kind')) ?></th>
        <th><?= $this->text->e(t('Key')) ?></th>
        <th><?= $this->text->e(t('Attachments')) ?></th>
        <th><?= $this->text->e(t('Size')) ?></th>
        <th><?= $this->text->e(t('Archive')) ?></th>
        <th><?= $this->text->e(t('Actions')) ?></th>
    </tr>
    <?php foreach ($archives as $archive): ?>
    <?php $id = (int) $archive['id'] ?>
    <tr>
        <td><?= $this->dt->datetime((int) $archive['created_at']) ?></td>
        <td><?= $this->text->e($archive['kind']) ?></td>
        <td><?= $this->text->e($archive['key_kind'] === 'passphrase' ? t('Passphrase') : t('Instance key')) ?></td>
        <td><?= $archive['includes_files'] ? $this->text->e(t('Yes')) : $this->text->e(t('No')) ?></td>
        <td><?= $this->text->bytes((int) $archive['size']) ?></td>
        <td>
            <code><?= $this->text->e($archive['filename']) ?></code>
            <?php if (isset($skipped[$id])): ?>
            <div class="lifeboat-skipped">
                <?= $this->text->e(t('%d file(s) were left out because a restore would refuse their names (executable files such as .htaccess or .php):', $skipped[$id]['count'])) ?>
                <ul>
                    <?php foreach ($skipped[$id]['skipped'] as $file): ?>
                    <li><code><?= $this->text->e(rawurldecode((string) ($file['path'] ?? ''))) ?></code></li>
                    <?php endforeach ?>
                </ul>
            </div>
            <?php endif ?>
        </td>
        <td>
            <a class="btn" href="<?= $this->url->href('LifeboatController', 'download', ['plugin' => 'Lifeboat', 'id' => $id, 'csrf_token' => $this->app->getToken()->getReusableCSRFToken()]) ?>"
               title="<?= $this->text->e(t('Contains password hashes, 2FA secrets and API tokens')) ?>"><?= $this->text->e(t('Download')) ?></a>
            <form method="post" class="lifeboat-inline" action="<?= $this->url->href('LifeboatController', 'delete', ['plugin' => 'Lifeboat']) ?>"
                  data-lifeboat-confirm="<?= $this->text->e(t('Delete this backup? This cannot be undone.')) ?>">
                <?= $this->form->csrf() ?>
                <input type="hidden" name="id" value="<?= $id ?>">
                <button type="submit" class="btn btn-red"><?= $this->text->e(t('Delete')) ?></button>
            </form>
        </td>
    </tr>
    <?php endforeach ?>
</table>
<?php endif ?>
