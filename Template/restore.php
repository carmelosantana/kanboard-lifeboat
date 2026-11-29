<?php
/**
 * Settings → Lifeboat → Restore: upload or pick an archive, then the pre-flight checklist and the run form.
 * Archives are offered by id ("a<id>"), files in import/ by their opaque token ("i<token>"), never by name.
 * Params from LifeboatController::renderRestore: $web_restore, $archives, $imports, $upload_limit, $mode, $report
 * (?PreflightReport), $error, $source, $need_key, $key_field, $phrase, $can_finish_early.
 */
$checkLabels = \Kanboard\Plugin\Lifeboat\Model\PreflightReport::checkLabels();
?>
<?= $this->render('Lifeboat:tabs', ['tab' => 'restore']) ?>
<div data-slot="settings-page" data-layout="split">

    <?php if ($error !== null): ?>
    <p class="alert alert-error lifeboat-error"><?= $this->text->e($error) ?></p>
    <?php endif ?>

    <?php if (!$web_restore): ?>
    <p class="alert"><?= $this->text->e(t('Restore from the web is turned off on this instance (LIFEBOAT_WEB_RESTORE). Restore from the command line: ./cli lifeboat:restore')) ?></p>

    <?php elseif ($report !== null): ?>
    <?php $r = $report->toArray() ?>
    <section data-slot="settings-section">
        <header><h3><?= t('Pre-flight') ?></h3></header>
        <div data-part="body">
            <p>
                <?= $this->text->e(t('Archive made %s with Kanboard %s on %s.', $this->dt->datetime((int) $r['archive']['created_at']), $r['archive']['kanboard_version'], $r['archive']['source_engine'])) ?>
                <?= $this->text->e($r['archive']['includes_files'] ? t('It holds %d attachment file(s).', (int) $r['archive']['files']) : t('It holds no attachments.')) ?>
            </p>
            <ul class="lifeboat-checklist">
                <?php foreach ($r['checks'] as $check): ?>
                <?php $warning = ($check['detail']['level'] ?? null) === 'warning' ?>
                <li class="<?= $check['ok'] ? 'lifeboat-ok' : ($warning ? 'lifeboat-warn' : 'lifeboat-fail') ?>">
                    <?= $this->text->e($checkLabels[$check['id']] ?? $check['id']) ?>
                    — <?= $this->text->e($check['ok'] ? t('yes') : ($warning ? t('warning') : t('no'))) ?>
                    <?php $findings = \Kanboard\Plugin\Lifeboat\Model\PreflightReport::findingLines($check) ?>
                    <?php if ($findings !== []): ?>
                    <ul class="lifeboat-findings">
                        <?php foreach ($findings as $line): ?>
                        <li><?= $this->text->e($line) ?></li>
                        <?php endforeach ?>
                    </ul>
                    <?php endif ?>
                </li>
                <?php endforeach ?>
            </ul>
            <?php if ($r['dropped_columns'] !== []): ?>
            <div class="lifeboat-dropped-columns">
                <p><?= $this->text->e(t('Archive columns this Kanboard lacks (their values are not restored):')) ?></p>
                <ul>
                    <?php foreach ($r['dropped_columns'] as $table => $columns): ?>
                    <li><?= $this->text->e($table.': '.implode(', ', $columns)) ?></li>
                    <?php endforeach ?>
                </ul>
            </div>
            <?php endif ?>
            <?php if ($r['single_precision_columns'] !== []): ?>
            <div class="lifeboat-single-columns">
                <p><?= $this->text->e(t('Columns compared at single precision (4-byte floats):')) ?></p>
                <ul>
                    <?php foreach ($r['single_precision_columns'] as $table => $columns): ?>
                    <li><?= $this->text->e($table.': '.implode(', ', $columns)) ?></li>
                    <?php endforeach ?>
                </ul>
            </div>
            <?php endif ?>
            <?php if ($report->noUsableAdmin): ?>
            <p class="alert alert-error"><?= $this->text->e(t('The archive has no active admin with a local password. After the restore you may not be able to log in with a password.')) ?></p>
            <?php endif ?>

        </div>
    </section>

    <section data-slot="settings-section" data-tone="danger" data-own-actions>
        <header><h3><?= t('Restore this archive') ?></h3></header>
        <div data-part="body">
            <div class="lifeboat-control">
                <p><strong><?= $this->text->e(t('Restoring this archive gives whoever made it full control of this Kanboard.')) ?></strong>
                    <?= $this->text->e(t('Its users, passwords, 2FA secrets and API tokens replace the current ones, and every session ends, yours included. Log in afterwards with the archive\'s credentials.')) ?></p>
                <p><?= $this->text->e(t('Admins in the archive:')) ?> <?= $this->text->e($r['admins'] === [] ? t('none') : implode(', ', $r['admins'])) ?></p>
                <p><?= $this->text->e(t('Users with an API token or 2FA:')) ?> <?= $this->text->e($r['token_users'] === [] ? t('none') : implode(', ', $r['token_users'])) ?></p>
                <p><?= $this->text->e(t('Credential settings in the archive:')) ?> <?= $this->text->e($r['credential_settings'] === [] ? t('none') : implode(', ', $r['credential_settings'])) ?></p>
            </div>

            <?php if ($report->blocking(array_keys($r['unowned_tables']))): ?>
            <p class="alert alert-error"><?= $this->text->e(t('This archive cannot be restored here. Nothing was changed.')) ?></p>
            <?php elseif (!$can_finish_early): ?>
            <p class="alert alert-error lifeboat-no-early"><?= $this->text->e(\Kanboard\Plugin\Lifeboat\Controller\LifeboatController::noEarlyResponse()) ?></p>
            <?php elseif ($mode === 'none'): ?>
            <p class="alert"><?= $this->text->e(\Kanboard\Plugin\Lifeboat\Model\ErrorText::cliOnly()) ?></p>
            <?php else: ?>
            <form method="post" action="<?= $this->url->href('LifeboatController', 'run', ['plugin' => 'Lifeboat']) ?>" autocomplete="off">
                <?= $this->form->csrf() ?>
                <input type="hidden" name="source" value="<?= $this->text->e($source) ?>">
                <?php if ($r['unowned_tables'] !== []): ?>
                <fieldset>
                    <legend><?= t('Tables no installed plugin owns: tick each one to skip it') ?></legend>
                    <?php $skipIndex = 0 ?>
                    <?php foreach ($r['unowned_tables'] as $table => $plugin): ?>
                    <?php $skipId = 'lifeboat-skip-'.++$skipIndex ?>
                    <div data-slot="setting" data-kind="toggle" data-width="sm">
                        <label for="<?= $skipId ?>"><?= $this->text->e($table) ?><?= $plugin !== null ? ' ('.$this->text->e($plugin).')' : '' ?></label>
                        <p class="form-help" data-part="desc" id="<?= $skipId ?>-desc"><?= t('Leave this table out of the restore.') ?></p>
                        <div data-part="control">
                            <input type="checkbox" id="<?= $skipId ?>" name="skip[]" value="<?= $this->text->e($table) ?>" aria-describedby="<?= $skipId ?>-desc">
                        </div>
                    </div>
                    <?php endforeach ?>
                </fieldset>
                <?php endif ?>
                <?php if ($key_field !== null): ?>
                <div data-slot="setting" data-kind="secret" data-width="lg">
                    <?= $this->form->label($key_field === 'passphrase' ? t('Archive passphrase') : t('Instance key'), $key_field) ?>
                    <p class="form-help" data-part="desc" id="lifeboat-restore-key-desc"><?= $key_field === 'passphrase' ? t('Re-enter the passphrase you used to check this archive.') : t('Re-enter the 64-character hexadecimal key you used to check this archive.') ?></p>
                    <div data-part="control">
                        <?= $this->form->password($key_field, [], [], ['required', 'autocomplete="off"', 'aria-describedby="lifeboat-restore-key-desc"']) ?>
                    </div>
                </div>
                <?php endif ?>
                <div data-slot="setting" data-kind="secret" data-width="<?= $mode === 'password' ? 'lg' : 'sm' ?>">
                    <?= $this->form->label($mode === 'password' ? t('Your password') : t('Your current two-factor code'), 'secret') ?>
                    <p class="form-help" data-part="desc" id="lifeboat-restore-secret-desc"><?= t('Confirm your identity before restoring the archive.') ?></p>
                    <div data-part="control">
                        <?= $this->form->password('secret', [], [], ['required', $mode === 'password' ? 'autocomplete="current-password"' : 'autocomplete="one-time-code"', 'aria-describedby="lifeboat-restore-secret-desc"']) ?>
                    </div>
                </div>
                <div data-slot="setting" data-width="sm">
                    <?= $this->form->label(t('Type %s to confirm', $phrase), 'confirm') ?>
                    <p class="form-help" data-part="desc" id="lifeboat-restore-confirm-desc"><?= t('A safety backup of the current database is taken first. Then Kanboard goes into maintenance and you get a one-time unlock code: write it down.') ?></p>
                    <div data-part="control">
                        <?= $this->form->text('confirm', [], [], ['required', 'autocomplete="off"', 'spellcheck="false"', 'data-slot="typed-confirm"', 'aria-describedby="lifeboat-restore-confirm-desc"']) ?>
                    </div>
                </div>
                <div class="form-actions">
                    <button type="submit" class="btn btn-red"><?= $this->text->e(t('Restore this archive')) ?></button>
                    <?= $this->url->link(t('Cancel'), 'LifeboatController', 'restore', ['plugin' => 'Lifeboat']) ?>
                </div>
            </form>
            <?php endif ?>

        </div>
    </section>

    <?php else: ?>
    <section data-slot="settings-section" data-own-actions>
        <header><h3><?= t('Upload an archive') ?></h3></header>
        <form method="post" data-part="body" enctype="multipart/form-data" action="<?= $this->url->href('LifeboatController', 'upload', ['plugin' => 'Lifeboat']) ?>">
            <?= $this->form->csrf() ?>
            <div data-slot="setting" data-width="lg">
                <?= $this->form->label(t('Encrypted Lifeboat archive (.lbx)'), 'archive') ?>
                <p class="form-help lifeboat-upload-limit" data-part="desc" id="lifeboat-archive-upload-desc">
                    <?= $upload_limit > 0 ? t('Largest upload this server accepts: %s.', $this->text->bytes($upload_limit)) : t('This server sets no upload limit.') ?>
                    <?= t('A larger archive can be copied into data/lifeboat/import/ on the server; it then appears below.') ?>
                </p>
                <div data-part="control">
                    <input type="file" name="archive" id="form-archive" accept=".lbx" required aria-describedby="lifeboat-archive-upload-desc">
                </div>
            </div>
            <div class="form-actions">
                <button type="submit" class="btn"><?= t('Upload') ?></button>
            </div>
        </form>

    </section>

    <section data-slot="settings-section" data-own-actions>
        <header><h3><?= t('Pick an archive') ?></h3></header>
        <form method="post" data-part="body" action="<?= $this->url->href('LifeboatController', 'preflight', ['plugin' => 'Lifeboat']) ?>" autocomplete="off">
            <?= $this->form->csrf() ?>
            <div data-slot="setting" data-width="full">
                <span data-part="label" id="lifeboat-source-label"><?= t('Archive') ?></span>
                <p class="form-help" data-part="desc" id="lifeboat-source-desc"><?= t('Select a backup created here or an archive copied into the import directory.') ?></p>
                <div data-part="control" role="group" aria-labelledby="lifeboat-source-label" aria-describedby="lifeboat-source-desc">
                    <?php if (empty($archives) && empty($imports)): ?>
                    <p><?= t('No archives yet.') ?></p>
                    <?php endif ?>
                    <?php foreach ($archives as $archive): ?>
                    <?php $value = 'a'.(int) $archive['id'] ?>
                    <label class="lifeboat-source" for="lifeboat-source-<?= $value ?>">
                        <input type="radio" id="lifeboat-source-<?= $value ?>" name="source" value="<?= $value ?>"<?= $source === $value ? ' checked' : '' ?>>
                        <?= $this->dt->datetime((int) $archive['created_at']) ?> — <?= $this->text->e($archive['kind']) ?>, <?= $this->text->bytes((int) $archive['size']) ?>
                    </label>
                    <?php endforeach ?>
                    <?php foreach ($imports as $token => $file): ?>
                    <?php $value = $this->text->e('i'.$token) ?>
                    <label class="lifeboat-source" for="lifeboat-source-<?= $value ?>">
                        <input type="radio" id="lifeboat-source-<?= $value ?>" name="source" value="<?= $value ?>"<?= $source === 'i'.$token ? ' checked' : '' ?>>
                        <?= t('Imported:') ?> <code><?= $this->text->e($file['name']) ?></code>, <?= $this->text->bytes($file['size']) ?>
                    </label>
                    <?php endforeach ?>
                </div>
            </div>
            <?php if ($need_key): ?>
            <p class="lifeboat-note"><?= t('Enter the passphrase the archive was made with, or the instance key of the Kanboard that made it.') ?></p>
            <?php endif ?>
            <details<?= $need_key ? ' open' : '' ?>>
                <summary><?= t('Passphrase or key') ?></summary>
                <div data-slot="setting" data-kind="secret" data-width="lg">
                    <?= $this->form->label(t('Passphrase'), 'passphrase') ?>
                    <p class="form-help" data-part="desc" id="lifeboat-source-passphrase-desc"><?= t('Use the passphrase the archive was created with, if one was set.') ?></p>
                    <div data-part="control">
                        <?= $this->form->password('passphrase', [], [], ['autocomplete="off"', 'aria-describedby="lifeboat-source-passphrase-desc"']) ?>
                    </div>
                </div>
                <div data-slot="setting" data-kind="secret" data-width="lg">
                    <?= $this->form->label(t('Instance key'), 'key') ?>
                    <p class="form-help" data-part="desc" id="lifeboat-source-key-desc"><?= t('For a backup from another Kanboard made without a passphrase, enter that instance’s 64-character hexadecimal key.') ?></p>
                    <div data-part="control">
                        <?= $this->form->password('key', [], [], ['autocomplete="off"', 'aria-describedby="lifeboat-source-key-desc"']) ?>
                    </div>
                </div>
            </details>
            <div class="form-actions">
                <button type="submit" class="btn btn-blue"><?= t('Check archive') ?></button>
            </div>
        </form>
    </section>
    <?php endif ?>
</div>
