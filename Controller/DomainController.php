<?php

namespace Kanboard\Plugin\Deed\Controller;

use InvalidArgumentException;
use Kanboard\Controller\BaseController;
use Kanboard\Plugin\Deed\Model\BulkLimitException;

class DomainController extends BaseController
{
    private const BULK_RESULT_FLASH = 'deed_bulk_result';

    public function index(): void
    {
        $this->renderDomains();
    }

    public function add(): void
    {
        $domain = '';
        $error = '';
        $projects = $this->projectsToAskFor();
        $projectId = null;
        if ($this->request->isPost()) {
            $this->checkCSRFForm();
            $input = $this->request->getRawValue('domain');
            $domain = is_string($input) ? $input : '';
            $projectId = $this->requestedProject($projects);

            try {
                $id = $projectId === null
                    ? null
                    : $this->deedDomainModel->create($domain, $this->userSession->getId(), $projectId);
                if ($id !== null) {
                    $this->flash->success(t('Domain added.'));
                    $this->redirectTo('index');
                    return;
                }
                $error = $projectId === null ? t('Select an accessible project.') : t('This domain is already on the watchlist.');
            } catch (InvalidArgumentException $exception) {
                $error = $exception->getMessage() === 'idn_unsupported'
                    ? t('Enter internationalized domain names in Punycode.')
                    : t('Enter a valid domain name.');
            }
        }

        $this->renderPage('create', t('Add domain'), compact('domain', 'error', 'projects', 'projectId'));
    }

    public function bulk(): void
    {
        $result = null;
        $input = '';
        $error = '';
        $projects = $this->projectsToAskFor();
        $projectId = null;
        if ($this->request->isPost()) {
            $this->checkCSRFForm();
            $raw = $this->request->getRawValue('domains');
            $input = is_string($raw) ? $raw : '';
            $projectId = $this->requestedProject($projects);
            if ($projectId === null) {
                $error = t('Select an accessible project.');
            } else {
                try {
                    $result = $this->deedDomainModel->bulkAdd($input, $this->userSession->getId(), $projectId);
                    if ($result['added'] !== [] || $result['existing'] !== []) {
                        $this->flash->setMessage(self::BULK_RESULT_FLASH, $result);
                        $this->redirectTo('bulk');
                        return;
                    }
                    $error = t('Enter at least one valid domain name.');
                } catch (BulkLimitException $exception) {
                    $error = $exception->reason();
                }
            }
        } else {
            $result = $this->flash->getMessage(self::BULK_RESULT_FLASH) ?: null;
        }

        $this->renderPage('bulk', t('Bulk add'), compact('result', 'input', 'error', 'projects', 'projectId'));
    }

    public function refresh(): void
    {
        if (!$this->request->isPost()) {
            $this->response->withHeader('Allow', 'POST')->text(t('Use POST to refresh a domain.'), 405);
            return;
        }
        $this->checkCSRFForm();

        $id = $this->readId($this->request->getRawValue('domain_id'));
        if ($id === null || $id < 1) {
            $this->response->text(t('Domain not found.'), 404);
            return;
        }

        // A refresh evaluates the renewal, which creates, comments on and closes tasks in the linked project
        // (or the default one): do not let a user without write access there trigger that.
        $domain = $this->deedDomainModel->get($id);
        if ($domain !== null && !$this->deedDomainAssignment->canRefresh($domain, $this->userSession->getId(), $this->userSession->isAdmin())) {
            $this->response->text(t('You cannot refresh a domain whose project you cannot write to.'), 403);
            return;
        }

        $updated = $this->deedRefreshService->refresh($id);
        if ($updated === null && $this->deedDomainModel->get($id) === null) {
            $this->response->text(t('Domain not found.'), 404);
            return;
        }

        match ($updated['status'] ?? null) {
            'ok' => $this->flash->success(t('Domain refreshed.')),
            'not_found' => $this->flash->success(t('Not registered')),
            'unsupported' => $this->flash->failure(t('RDAP is unavailable for this domain.')),
            'error' => $this->flash->failure(t('Domain refresh failed.')),
            default => $this->flash->failure(t('The refresh could not be applied.')),
        };
        $this->redirectTo('index');
    }

    public function show(): void
    {
        $domain = $this->requestedDomain();
        if ($domain !== null) {
            $this->renderDetail($domain);
        }
    }

    public function dns(): void
    {
        $domain = $this->requestedDomain();
        if ($domain !== null) {
            $this->response->html($this->template->render('Deed:domain/dns', [
                'groups' => $this->deedDnsLookup->lookup($domain['name']),
            ]));
        }
    }

    public function edit(): void
    {
        if ($this->request->isPost()) {
            $this->checkCSRFForm();
        }
        $domain = $this->requestedDomain();
        if ($domain === null) {
            return;
        }

        $assignment = $this->deedDomainAssignment;
        $userId = $this->userSession->getId();
        $isAdmin = $this->userSession->isAdmin();
        $projects = $assignment->choices($userId, $isAdmin);
        $assignees = [0 => t('Unassigned')] + $assignment->assignees();
        $currentProjectId = (int) $domain['project_id'];
        $keepProject = !isset($projects[$currentProjectId]);
        $selection = [
            'project_id' => $keepProject ? 'keep' : $currentProjectId,
            'assignee_id' => $domain['assignee_id'],
        ];
        $error = null;

        if ($this->request->isPost()) {
            $selectedProject = $this->request->getRawValue('project_id');
            $projectId = $keepProject && $selectedProject === 'keep' ? $currentProjectId : $this->readId($selectedProject);
            $assigneeId = $this->readId($this->request->getRawValue('assignee_id'));
            $invalidAssignment = $projectId === null
                ? 'project'
                : $assignment->check($userId, $isAdmin, $currentProjectId, $projectId, $assigneeId ?? 0);

            if ($invalidAssignment === null && $assigneeId !== null) {
                $this->deedDomainModel->update((int) $domain['id'], $projectId, $assigneeId);
                $this->redirectTo('show', ['domain_id' => $domain['id']]);
                return;
            }

            $error = match ($invalidAssignment) {
                'project' => t('Select an accessible project.'),
                'member' => t('Select an assignee who is a member of that project.'),
                default => t('Select an active assignee.'),
            };
            if ($invalidAssignment !== 'project') {
                $selection['project_id'] = $keepProject && $projectId === $currentProjectId ? 'keep' : $projectId;
            }
            if ($assigneeId !== null && isset($assignees[$assigneeId])) {
                $selection['assignee_id'] = $assigneeId;
            }
        }

        $this->renderPage('show', t('Edit %s', $domain['name']), [
            'domain' => $domain,
            'view' => 'edit',
            'projects' => $keepProject ? ['keep' => t('Keep current project')] + $projects : $projects,
            'selection' => $selection,
            'assignees' => $assignees,
            'error' => $error,
        ], $error === null ? 200 : 400);
    }

    public function confirm(): void
    {
        $domain = $this->requestedDomain();
        if ($domain !== null) {
            $this->response->html($this->template->render('Deed:domain/remove', ['domain' => $domain]));
        }
    }

    public function remove(): void
    {
        if (!$this->request->isPost()) {
            $this->response->withHeader('Allow', 'POST')->text(t('Use POST to remove a domain.'), 405);
            return;
        }
        $this->checkCSRFForm();

        $domain = $this->requestedDomain();
        if ($domain !== null) {
            $this->deedDomainModel->remove((int) $domain['id']);
            $this->redirectTo('index');
        }
    }

    /** The add forms put a domain in no project. Only a manager who may not do that has to choose one. */
    private function projectsToAskFor(): ?array
    {
        $projects = $this->deedDomainAssignment->choices($this->userSession->getId(), $this->userSession->isAdmin());

        return isset($projects[0]) ? null : $projects;
    }

    /** The project for the domains being added, or null when the user may not use the posted one. */
    private function requestedProject(?array $asked): ?int
    {
        $projectId = $asked === null ? 0 : $this->readId($this->request->getRawValue('project_id'));

        return $projectId !== null && ($asked === null || isset($asked[$projectId])) ? $projectId : null;
    }

    private function readId(mixed $value): ?int
    {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        return $id === false ? null : $id;
    }

    private function requestedDomain(): ?array
    {
        $id = $this->readId($this->request->getStringParam('domain_id'));
        $domain = $id > 0 ? $this->deedDomainModel->get($id) : null;
        if ($domain === null) {
            $this->response->text(t('Domain not found.'), 404);
        }

        return $domain;
    }

    private function renderDetail(array $domain): void
    {
        $hasRenewalProject = $this->projectModel->exists($domain['project_id'])
            || $this->projectModel->exists((int) $this->configModel->getOption('deed_default_project_id', 0));
        $this->renderPage('show', $domain['name'], [
            'domain' => $domain,
            'view' => 'detail',
            'history' => $this->deedSnapshotModel->history((int) $domain['id']),
            'sources' => $this->sourceUrls($domain),
            'stale' => $this->deedRefreshService->isStale($domain),
            'renewal' => $this->deedRenewalService->openRenewalFor(
                (int) $domain['id'],
                fn (int $projectId): bool => $this->helper->user->hasProjectAccess('TaskViewController', 'show', $projectId)
            ),
            'hasRenewalProject' => $hasRenewalProject,
        ]);
    }

    private function sourceUrls(array $domain): array
    {
        $registry = $domain['rdap_url'];
        if ($registry === null) {
            return [];
        }

        // The watchlist stores the registry URL. The cached response also carries its referral.
        $record = $this->deedRdap->cachedDomainSource($domain['name']);
        $sources = [t('Registry RDAP') => $registry];
        if (($record['rdap_url'] ?? null) === $registry && ($record['related_url'] ?? null) !== null) {
            $sources[t('Registrar RDAP')] = $record['related_url'];
        }

        return array_filter($sources, static fn ($url) => is_string($url)
            && filter_var($url, FILTER_VALIDATE_URL) !== false && parse_url($url, PHP_URL_SCHEME) === 'https');
    }

    private function redirectTo(string $action, array $params = []): void
    {
        $this->response->withStatusCode(303)->redirect(
            $this->helper->url->to('DomainController', $action, $params + ['plugin' => 'Deed'])
        );
    }

    private function renderDomains(): void
    {
        $this->renderPage('index', t('Domains'), ['domains' => $this->deedDomainRecords->watchlistRows()]);
    }

    private function renderPage(string $template, string $title, array $params, int $status = 200): void
    {
        $this->response->html($this->helper->layout->dashboard('Deed:domain/'.$template, $params + [
            'title' => $title,
            'user' => $this->userSession->getAll(),
        ]), $status);
    }
}
