<?php
/**
 * Settings → Lifeboat → Key: the instance key, shown once after re-auth (spec: Encryption layer). $mode is the
 * re-auth mode (password, totp, none), $error a worded message or null, $key the 64-hex key or null.
 */
?>
<?= $this->render('Lifeboat:tabs', ['tab' => 'key']) ?>

<?php if ($error !== null): ?>
<p class="alert alert-error lifeboat-error"><?= $this->text->e($error) ?></p>
<?php endif ?>

<?php if ($key !== null): ?>
<p class="alert alert-error"><strong><?= $this->text->e(t('This is the instance key: save this or your backups cannot be restored anywhere else.')) ?></strong>
<?= $this->text->e(t('Keep it somewhere safe and apart from the backups. It is not shown again unless you confirm your identity again.')) ?></p>
<p><code class="lifeboat-key"><?= $this->text->e($key) ?></code></p>
<p class="form-help"><?= $this->text->e(t('On another Kanboard, enter it when restoring, or set it as LIFEBOAT_KEY.')) ?></p>
<?php elseif ($mode === 'none'): ?>
<p class="alert"><?= $this->text->e(\Kanboard\Plugin\Lifeboat\Model\ErrorText::cliOnly()) ?></p>
<?php else: ?>
<p><?= $this->text->e(t('Every backup without a passphrase is encrypted with this instance\'s key. Without it, those backups cannot be restored anywhere else: save this or your backups cannot be restored anywhere else.')) ?></p>
<form method="post" action="<?= $this->url->href('LifeboatController', 'key', ['plugin' => 'Lifeboat']) ?>" autocomplete="off">
    <?= $this->form->csrf() ?>
    <?= $this->form->label($mode === 'password' ? t('Your password') : t('Your current two-factor code'), 'secret') ?>
    <?= $this->form->password('secret', [], [], ['required', $mode === 'password' ? 'autocomplete="current-password"' : 'autocomplete="one-time-code"']) ?>
    <div class="form-actions">
        <button type="submit" class="btn btn-blue"><?= $this->text->e(t('Show the key')) ?></button>
    </div>
</form>
<?php endif ?>
