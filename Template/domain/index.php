<div class="page-header">
    <h2><?= t('Domains') ?></h2>
    <ul>
        <li><?= $this->url->icon('plus', t('Add domain'), 'DomainController', 'add', ['plugin' => 'Deed']) ?></li>
        <li><?= $this->url->icon('list', t('Bulk add'), 'DomainController', 'bulk', ['plugin' => 'Deed']) ?></li>
    </ul>
</div>

<?php if ($domains === []): ?>
    <p><?= t('No domains are on the watchlist.') ?></p>
<?php else: ?>
    <?php $statuses = [
        'pending' => [t('Pending'), '⏱'],
        'ok' => [t('OK'), '●'],
        'not_found' => [t('Not registered'), '✕'],
        'unsupported' => [t('Unsupported'), '▲'],
        'error' => [t('Error'), '✕'],
    ]; ?>
    <div class="table-list" data-slot="data-table">
        <div class="table-wrap" tabindex="0" role="region" aria-label="<?= $this->text->e(t('Scrollable data table')) ?>">
            <table class="table table-striped deed-domains">
                <thead>
                    <tr>
                        <th scope="col"><?= t('Domain') ?></th>
                        <th scope="col"><?= t('Registrar') ?></th>
                        <th scope="col"><?= t('Expires') ?></th>
                        <th scope="col"><?= t('Status') ?></th>
                        <th scope="col"><?= t('Project') ?></th>
                        <th scope="col"><?= t('Last checked') ?></th>
                        <th scope="col"><?= t('Actions') ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($domains as $domain): ?>
                        <tr>
                            <th scope="row"><?= $this->url->link($this->text->e($domain['name']), 'DomainController', 'show', ['plugin' => 'Deed', 'domain_id' => $domain['id']]) ?></th>
                            <td><?= $this->text->e($domain['registrar'] ?? '—') ?></td>
                            <td>
                                <?php if ($domain['expires_at'] === null): ?>
                                    —
                                <?php else: ?>
                                    <?= gmdate('Y-m-d', $domain['expires_at']) ?>
                                    <?php $days = $domain['days_left']; ?>
                                    <?php [$tone, $badge] = match (true) {
                                        $days <= 7 => ['error', ' deed-badge--red'],
                                        $days <= 30 => ['warning', ' deed-badge--amber'],
                                        default => [null, ''],
                                    }; ?>
                                    <span data-slot="pill"<?= $tone === null ? '' : ' data-tone="'.$tone.'"' ?> class="deed-badge<?= $badge ?>"><?= $this->text->e(match (true) {
                                        $days < 0 => t('Expired'),
                                        $days === 0 => t('Expires today'),
                                        $days === 1 => t('1 day left'),
                                        default => t('%d days left', $days),
                                    }) ?></span>
                                <?php endif ?>
                            </td>
                            <td>
                                <?php
                                $status = $domain['status'];
                                $error = $domain['last_error'];
                                [$label, $icon] = $statuses[$status] ?? [$status, '✕'];
                                $title = $status === 'error' && $error !== null ? ' title="'.$this->text->e($error).'"' : '';
                                ?>
                                <?php if ($status === 'not_found'): ?>
                                    <span data-slot="pill" data-tone="error" class="deed-badge deed-badge--red">
                                <?php endif ?>
                                <span data-slot="status" data-state="<?= $this->text->e($status) ?>"<?= $title ?>>
                                    <span aria-hidden="true"><?= $icon ?></span>
                                    <?= $this->text->e($label) ?>
                                </span>
                                <?php if ($status === 'not_found'): ?>
                                    </span>
                                <?php endif ?>
                                <?php if ($status === 'ok' && $error !== null): ?>
                                    <div><?= t('Registrar data unavailable') ?></div>
                                <?php endif ?>
                            </td>
                            <td><?= $this->text->e($domain['project_name'] ?? '—') ?></td>
                            <td>
                                <?= $domain['last_checked_at'] === null
                                    ? t('Never')
                                    : $this->dt->datetime($domain['last_checked_at']) ?>
                                <?php if ($domain['stale']): ?>
                                    <span data-slot="pill" data-tone="warning" class="deed-badge deed-badge--amber deed-stale"
                                          title="<?= $this->text->e(t('No successful refresh in over 3 days.')) ?>"><?= t('Stale') ?></span>
                                <?php endif ?>
                            </td>
                            <td>
                                <form method="post" action="<?= $this->url->href('DomainController', 'refresh', ['plugin' => 'Deed']) ?>" data-deed-refresh>
                                    <?= $this->form->csrf() ?>
                                    <input type="hidden" name="domain_id" value="<?= (int) $domain['id'] ?>">
                                    <button type="submit" class="btn"
                                            aria-label="<?= $this->text->e(t('Refresh %s now', $domain['name'])) ?>"><?= t('Refresh now') ?></button>
                                    <?php
                                    $removeLink = $this->modal->confirm('trash-o', t('Remove'), 'DomainController', 'confirm', [
                                        'plugin' => 'Deed', 'domain_id' => $domain['id'],
                                    ]);
                                    $removeLabel = $this->text->e(t('Remove %s', $domain['name']));
                                    ?>
                                    <?= str_replace('<a href=', '<a aria-label="'.$removeLabel.'" href=', $removeLink) ?>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif ?>
