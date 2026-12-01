<?php
$sections = [
    t('Renewals') => [
        'deed_default_project_id' => [
            t('Default renewal project'), t('Used to create renewal tasks for domains without a linked project.'),
            'select', 'md', null, [],
        ],
        'deed_thresholds' => [
            t('Renewal thresholds'), t('Use comma-separated days in descending order, such as 30,14,7.'),
            'text', 'xs', t('days'), ['required="required"'],
        ],
    ],
    t('Refresh') => [
        'deed_refresh_hour' => [
            t('Daily refresh hour'), t('Uses the Kanboard application time zone.'),
            'number', 'xs', t('h'), ['required="required"', 'min="0"', 'max="23"'],
        ],
        'deed_batch_size' => [
            t('Domains per sweep'), t('How many domains one sweep checks (1–200).'),
            'number', 'xs', t('domains'), ['required="required"', 'min="1"', 'max="200"'],
        ],
    ],
];
?>

<div class="page-header">
    <h2><?= t('Deed settings') ?></h2>
</div>

<div data-slot="settings-page" data-layout="split">
    <form method="post" data-settings-form
          action="<?= $this->url->href('DeedSettingsController', 'save', ['plugin' => 'Deed']) ?>">
        <?= $this->form->csrf() ?>

        <?php foreach ($sections as $heading => $fields): ?>
            <section data-slot="settings-section">
                <header><h3><?= $heading ?></h3></header>
                <div data-part="body">
                    <?php foreach ($fields as $name => [$label, $description, $type, $width, $unit, $attributes]): ?>
                        <?php
                        $descId = $name.'-desc';
                        $errorId = $name.'-error';
                        $fieldErrors = $errors[$name] ?? [];
                        $describedBy = $descId;
                        if ($fieldErrors !== []) {
                            $describedBy .= ' '.$errorId;
                            $attributes[] = 'aria-invalid="true"';
                        }
                        $attributes[] = 'aria-describedby="'.$describedBy.'"';
                        ?>
                        <div data-slot="setting" data-width="<?= $width ?>">
                            <?= $this->form->label($label, $name) ?>
                            <p class="form-help" data-part="desc" id="<?= $descId ?>"><?= $description ?></p>
                            <div data-part="control">
                                <?php if ($type === 'select'): ?>
                                    <?= $this->form->select($name, $projects, $values, [], $attributes) ?>
                                <?php else: ?>
                                    <span data-part="with-unit">
                                        <?= $this->form->input($type, $name, $values, [], $attributes) ?>
                                        <?= $unit ?>
                                    </span>
                                <?php endif ?>
                                <p class="form-errors" data-part="error" id="<?= $errorId ?>"<?= $fieldErrors === [] ? ' hidden' : '' ?>><?= $this->text->e(implode(' ', $fieldErrors)) ?></p>
                            </div>
                        </div>
                    <?php endforeach ?>
                </div>
            </section>
        <?php endforeach ?>

        <div class="form-actions" data-slot="save-bar">
            <span data-part="state" role="status"><?= match (count($errors)) {
                0 => t('All changes saved'),
                1 => t('1 field needs fixing'),
                default => t('%d fields need fixing', count($errors)),
            } ?></span>
            <button type="reset" class="btn" data-action="discard"><?= t('Discard') ?></button>
            <button type="submit" class="btn btn-blue"><?= t('Save') ?></button>
        </div>
    </form>

    <section data-slot="settings-section" data-own-actions>
        <header><h3><?= t('RDAP bootstrap') ?></h3></header>
        <div data-part="body">
            <p class="form-help" data-part="desc" id="deed-bootstrap-desc"><?= t('Reload the IANA data that maps domains, IP addresses and ASNs to RDAP servers.') ?></p>
            <form method="post" action="<?= $this->url->href('DeedSettingsController', 'refreshBootstrap', ['plugin' => 'Deed']) ?>">
                <?= $this->form->csrf() ?>
                <button type="submit" class="btn" aria-describedby="deed-bootstrap-desc"><?= t('Refresh bootstrap') ?></button>
            </form>
        </div>
    </section>
</div>
