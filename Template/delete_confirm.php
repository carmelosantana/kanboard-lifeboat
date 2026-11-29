<div class="page-header">
    <h2><?= t('Delete backup') ?></h2>
</div>
<div class="confirm">
    <p class="alert alert-error"><?= t('Delete backup "%s"? This cannot be undone.', $archive['filename']) ?></p>
    <form method="post" action="<?= $this->url->href('LifeboatController', 'delete', ['plugin' => 'Lifeboat']) ?>">
        <?= $this->form->csrf() ?>
        <input type="hidden" name="id" value="<?= (int) $archive['id'] ?>">
        <input type="hidden" name="confirmed" value="1">
        <div class="form-actions">
            <button type="submit" class="btn btn-red"><?= t('Delete') ?></button>
            <?= $this->url->link(t('Cancel'), 'LifeboatController', 'backups', ['plugin' => 'Lifeboat'], false, 'js-modal-close') ?>
        </div>
    </form>
</div>
