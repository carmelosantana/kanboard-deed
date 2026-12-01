<div class="page-header">
    <h2><?= t('Remove') ?></h2>
</div>
<p><?= $this->text->e(t('Remove %s from the watchlist?', $domain['name'])) ?></p>
<form method="post" action="<?= $this->url->href('DomainController', 'remove', ['plugin' => 'Deed', 'domain_id' => $domain['id']]) ?>">
    <?= $this->form->csrf() ?>
    <div class="form-actions">
        <button type="submit" class="btn btn-red"><?= t('Remove') ?></button>
        <a href="#" class="js-modal-close"><?= t('Cancel') ?></a>
    </div>
</form>
