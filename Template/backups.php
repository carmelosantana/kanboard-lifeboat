<?php
/**
 * Settings → Lifeboat → Backups: the exposure warning, the create form (lifeboat.js posts it and shows the current
 * step beside the button)
 * and the archive list. $archives, $exposure (ExposureCheck::status()), $curl, $application_url_set, $skipped come from
 * LifeboatController::backups.
 */
?>
<?= $this->render('Lifeboat:tabs', ['tab' => 'backups']) ?>

<div data-slot="settings-page" data-layout="split">
    <section data-slot="settings-section" data-own-actions>
        <header><h3><?= t('Exposure check') ?></h3></header>
        <div data-part="body">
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
            <?php elseif ($exposureState === 'none'): ?>
            <?php // Application URL set, nothing to probe yet: say so instead of leaving the section empty. ?>
            <p class="lifeboat-note"><?= $this->text->e(t('Once there is a backup, Lifeboat checks that the web server does not serve the archive directory.')) ?></p>
            <?php elseif ($exposureState === 'not_served'): ?>
            <p class="lifeboat-note"><?= $this->text->e(t('The web server does not serve the archive directory.')) ?></p>
            <?php endif ?>
            <?php if ($exposureState !== 'none'): ?>
            <form method="post" class="lifeboat-exposure-check" action="<?= $this->url->href('LifeboatController', 'exposure', ['plugin' => 'Lifeboat']) ?>">
                <?= $this->form->csrf() ?>
                <div data-slot="setting" data-kind="action" data-width="sm">
                    <label for="lifeboat-check-now"><?= t('Check archive exposure') ?></label>
                    <p class="form-help" data-part="desc" id="lifeboat-exposure-desc"><?= $this->text->e(t('Archive exposure checked %s.', $this->dt->datetime((int) $exposure['checked_at']))) ?></p>
                    <div data-part="control">
                        <button id="lifeboat-check-now" type="submit" class="btn" aria-describedby="lifeboat-exposure-desc"><?= t('Check now') ?></button>
                    </div>
                </div>
            </form>
            <?php endif ?>
        </div>
    </section>

    <section data-slot="settings-section" data-own-actions>
        <header><h3><?= t('Create a backup') ?></h3></header>
        <form method="post" data-part="body" class="lifeboat-action" data-op="backup"
              action="<?= $this->url->href('LifeboatController', 'create', ['plugin' => 'Lifeboat']) ?>">
            <?= $this->form->csrf() ?>
            <div data-slot="setting" data-kind="toggle" data-width="sm">
                <label for="form-include_files"><?= t('Include attachments') ?></label>
                <p class="form-help" data-part="desc" id="lifeboat-attachments-desc"><?= t('Copy task and project attachments into the encrypted archive.') ?></p>
                <div data-part="control">
                    <input type="checkbox" id="form-include_files" name="include_files" value="1" checked aria-describedby="lifeboat-attachments-desc">
                </div>
            </div>
            <div data-slot="setting" data-kind="secret" data-width="lg">
                <?= $this->form->label(t('Passphrase (optional)'), 'passphrase') ?>
                <p class="form-help" data-part="desc" id="lifeboat-backup-passphrase-desc"><?= t('Set a passphrase for a copy that opens on another Kanboard. Without a passphrase the archive is encrypted with this instance\'s key. A backup carries on after this page has its answer; if the host stops it part-way it is discarded and this page says so. ./cli lifeboat:backup and the scheduled backup have no web time limit.') ?></p>
                <div data-part="control">
                    <div data-slot="secret">
                        <div data-part="entry">
                            <?= $this->form->password('passphrase', [], [], ['autocomplete="new-password"', 'aria-describedby="lifeboat-backup-passphrase-desc"']) ?>
                        </div>
                    </div>
                </div>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn btn-blue"><?= $this->text->e(t('Create backup')) ?></button>
                <span class="lifeboat-status" role="status" aria-live="polite" hidden>
                    <i class="fa fa-spinner fa-pulse" aria-hidden="true"></i>
                    <span class="lifeboat-status-text"></span>
                </span>
            </div>
            <?php // The list stays hidden: lifeboat.js reads its status URL and wording, and shows the current step beside the button. ?>
            <ol class="lifeboat-steps" hidden
                data-status-url="<?= $this->url->href('LifeboatStatusController', 'status', ['plugin' => 'Lifeboat']) ?>"
                data-msg-waiting="<?= $this->text->e(t('The server stopped waiting for an answer. Lifeboat is checking whether the backup is still running.')) ?>"
                data-msg-stopped="<?= $this->text->e(t('The backup stopped before it finished, most likely ended by the host (a time limit or memory). Nothing was kept. Run ./cli lifeboat:backup on the server instead.')) ?>"
                data-msg-gone="<?= $this->text->e(t('This page lost contact with Kanboard and is still trying. The backup may still be running: refresh the page in a few minutes to see whether it finished.')) ?>">
                <li data-step="prepare"><?= $this->text->e(t('Preparing the backup')) ?></li>
                <li data-step="database"><?= $this->text->e(t('Exporting the database')) ?></li>
                <li data-step="files"><?= $this->text->e(t('Adding the attachments')) ?></li>
                <li data-step="encrypt"><?= $this->text->e(t('Encrypting the archive')) ?></li>
                <li data-step="store"><?= $this->text->e(t('Storing the archive')) ?></li>
            </ol>
            <p class="lifeboat-progress-message" hidden></p>
        </form>
    </section>

    <?php // The danger tone marks the sensitive files and their delete action, so an empty list stays plain. ?>
    <section data-slot="settings-section" data-own-actions<?= empty($archives) ? '' : ' data-tone="danger"' ?>>
        <header><h3><?= t('Archives') ?></h3></header>
        <div data-part="body">
            <?php if (empty($archives)): ?>
            <p class="lifeboat-note"><?= $this->text->e(t('No backups yet.')) ?></p>
            <?php else: ?>
            <p class="lifeboat-sensitive"><?= $this->text->e(t('A backup contains password hashes, 2FA secrets and API tokens. Keep a downloaded copy as safe as the database itself.')) ?></p>
            <div data-slot="record-list" class="lifeboat-archives">
                <?php foreach ($archives as $archive): ?>
                <?php $id = (int) $archive['id'] ?>
                <div data-part="record">
                    <div data-part="title"><code><?= $this->text->e($archive['filename']) ?></code></div>
                    <div data-part="meta">
                        <?= $this->dt->datetime((int) $archive['created_at']) ?> ·
                        <?= $this->text->e($archive['kind']) ?> ·
                        <?= $archive['key_kind'] === 'passphrase' ? t('Passphrase') : t('Instance key') ?> ·
                        <?= $archive['includes_files'] ? t('With attachments') : t('Without attachments') ?> ·
                        <?= $this->text->bytes((int) $archive['size']) ?>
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
                    </div>
                    <div data-part="actions">
                        <a class="btn" href="<?= $this->url->href('LifeboatController', 'download', ['plugin' => 'Lifeboat', 'id' => $id, 'csrf_token' => $this->app->getToken()->getReusableCSRFToken()]) ?>"
                           title="<?= $this->text->e(t('Contains password hashes, 2FA secrets and API tokens')) ?>"><?= $this->text->e(t('Download')) ?></a>
                        <?= $this->modal->confirm('trash-o', t('Delete'), 'LifeboatController', 'confirmDelete', ['plugin' => 'Lifeboat', 'id' => $id]) ?>
                    </div>
                </div>
                <?php endforeach ?>
            </div>
            <?php endif ?>
        </div>
    </section>
</div>
