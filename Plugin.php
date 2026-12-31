<?php

namespace Kanboard\Plugin\Deed;

use Kanboard\Core\Plugin\Base;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Deed\Api\DeedProcedure;
use Kanboard\Plugin\Deed\Client\Bootstrap;
use Kanboard\Plugin\Deed\Client\HttpFetcher;
use Kanboard\Plugin\Deed\Client\RdapClient;
use Kanboard\Plugin\Deed\Console\RefreshCommand;
use Kanboard\Plugin\Deed\Model\CacheModel;
use Kanboard\Plugin\Deed\Model\DnsLookup;
use Kanboard\Plugin\Deed\Model\DomainAssignment;
use Kanboard\Plugin\Deed\Model\DomainModel;
use Kanboard\Plugin\Deed\Model\DomainRecords;
use Kanboard\Plugin\Deed\Model\McpDomains;
use Kanboard\Plugin\Deed\Model\RdapParser;
use Kanboard\Plugin\Deed\Model\RefreshService;
use Kanboard\Plugin\Deed\Model\RenewalService;
use Kanboard\Plugin\Deed\Model\SnapshotModel;
use Kanboard\Plugin\Deed\Trigger\ForemanJob;
use Kanboard\Plugin\Deed\Trigger\WebCron;
use Throwable;

class Plugin extends Base
{
    public function initialize()
    {
        $version = $this->getPluginVersion();
        $this->container['deedCache'] = static fn ($container) => new CacheModel($container['db']->getConnection());
        $this->container['deedDomainAssignment'] = static fn ($container) => new DomainAssignment($container);
        $this->container['deedDomainModel'] = static fn ($container) => new DomainModel($container['db']->getConnection());
        $this->container['deedDomainRecords'] = static fn ($container) => new DomainRecords(
            $container['deedDomainModel'],
            $container['projectModel'],
            $container['deedRefreshService'],
            $container['deedRenewalService']
        );
        $this->container['deedDnsLookup'] = static fn () => new DnsLookup();
        $this->container['deedHttp'] = static fn ($container) => new HttpFetcher(
            $version,
            $container['configModel']->get('application_url'),
            fixtureUrl: HttpFetcher::fixtureUrlFromEnvironment()
        );
        $this->container['deedParser'] = static fn () => new RdapParser();
        $this->container['deedBootstrap'] = static fn ($container) => new Bootstrap(
            $container['deedHttp'],
            $container['deedCache']
        );
        $this->container['deedRdap'] = static fn ($container) => new RdapClient(
            $container['deedHttp'],
            $container['deedBootstrap'],
            $container['deedParser'],
            $container['deedCache']
        );
        $this->container['deedSnapshotModel'] = static fn ($container) => new SnapshotModel(
            $container['db']->getConnection()
        );
        $this->container['deedRenewalService'] = static fn ($container) => new RenewalService(
            $container['db']->getConnection(),
            $container['configModel'],
            $container['projectModel'],
            $container['taskCreationModel'],
            $container['taskStatusModel'],
            $container['commentModel'],
            $container['dispatcher'],
            $container['projectPermissionModel']
        );
        $this->container['deedRefreshService'] = static function ($container): RefreshService {
            $batchSize = (int) $container['configModel']->get('deed_batch_size', 25);

            return new RefreshService(
                $container['db']->getConnection(),
                $container['deedDomainModel'],
                $container['deedSnapshotModel'],
                $container['deedRdap'],
                $batchSize < 1 ? 25 : min($batchSize, 200),
                static function (array $domain, int $now) use ($container): void {
                    $container['deedRenewalService']->evaluate($domain, $now);
                },
                http: $container['deedHttp']
            );
        };

        $this->container['deedWebCron'] = static fn ($container) => new WebCron($container);

        if (isset($this->container['api'])) {
            $procedure = new DeedProcedure($this->container);
            $handler = $this->container['api']->getProcedureHandler();
            foreach ([
                'deedDomainList',
                'deedDomainGet',
                'deedDomainAdd',
                'deedDomainRefresh',
                'deedDomainUpdate',
                'deedDomainRemove',
                'deedLookup',
            ] as $method) {
                $handler->withClassAndMethod($method, $procedure);
            }
        }

        $container = $this->container;
        $container['cli']->add(new RefreshCommand($container));
        $domainActions = [
            'index' => 'deed/domains',
            'add' => 'deed/domains/add',
            'bulk' => 'deed/domains/bulk',
            'refresh' => 'deed/domains/refresh',
            'show' => 'deed/domains/show/:domain_id',
            'dns' => 'deed/domains/dns/:domain_id',
            'edit' => 'deed/domains/edit/:domain_id',
            'confirm' => 'deed/domains/confirm/:domain_id',
            'remove' => 'deed/domains/remove/:domain_id',
        ];
        foreach ($domainActions as $action => $path) {
            $this->route->addRoute($path, 'DomainController', $action, 'Deed');
        }
        $this->applicationAccessMap->add('DomainController', array_keys($domainActions), Role::APP_MANAGER);

        $this->route->addRoute('deed/lookup', 'LookupController', 'index', 'Deed');
        $this->applicationAccessMap->add('LookupController', ['index'], Role::APP_MANAGER);

        $this->route->addRoute('deed/settings', 'DeedSettingsController', 'index', 'Deed');
        $this->route->addRoute('deed/settings/save', 'DeedSettingsController', 'save', 'Deed');
        $this->route->addRoute('deed/settings/refresh-bootstrap', 'DeedSettingsController', 'refreshBootstrap', 'Deed');
        $this->applicationAccessMap->add('DeedSettingsController', ['index', 'save', 'refreshBootstrap'], Role::APP_ADMIN);

        $this->route->addRoute('deed/projects/:project_id/domains', 'ProjectDomainsController', 'index', 'Deed');
        $this->applicationAccessMap->add('ProjectDomainsController', 'index', Role::APP_USER);
        // Kanboard's own project rule: members (viewer and up) and app admins; everyone else gets 403.
        $this->projectAccessMap->add('ProjectDomainsController', 'index', Role::PROJECT_VIEWER);

        $this->hook->on('kit:modules', static fn (string $controller, ?string $plugin): array =>
            $plugin === 'Deed' ? match ($controller) {
                'DeedSettingsController' => ['settings'],
                'DomainController' => ['ops'],
                default => [],
            } : []
        );
        $this->hook->on('foreman:jobs', static fn (): array => [(new ForemanJob($container))->descriptor()]);
        $this->hook->on('template:config:sidebar', ['template' => 'Deed:config/sidebar']);
        $this->hook->on('template:project:sidebar', [
            'template' => 'Deed:project/sidebar',
            'callable' => static fn (array $project): array => [
                'isMember' => $container['projectPermissionModel']->isMember($project['id'], $container['userSession']->getId()),
            ],
        ]);
        $this->hook->on('template:dashboard:sidebar', ['template' => 'Deed:nav/dashboard_sidebar']);
        $this->hook->on('template:header:dropdown', ['template' => 'Deed:nav/user_dropdown']);
        $this->on('app.bootstrap', function (): void {
            if ($this->router->getPlugin() === 'Deed' && in_array($this->router->getController(), [
                'DomainController',
                'LookupController',
                'DeedSettingsController',
                'ProjectDomainsController',
            ], true)) {
                $this->hook->on('template:layout:css', ['template' => 'plugins/Deed/Assets/css/deed.css']);
                $this->hook->on('template:layout:js', ['template' => 'plugins/Deed/Assets/js/deed.js']);
            }
        });
        $this->hook->on('template:layout:top', [
            'template' => 'Deed:layout/webcron',
            'callable' => static function () use ($container): array {
                try {
                    $container['deedWebCron']->arm();
                } catch (Throwable $exception) {
                    $container['logger']->error('Deed web-cron failed: '.$exception->getMessage());
                }

                return [];
            },
        ]);
    }

    /** Local handlers behind mcp-tools.json, called by the McpServer plugin when it is installed. */
    public function getMcpHandlers(): array
    {
        $domains = new McpDomains($this->container);

        return [
            'listDomains' => $domains->listDomains(...),
            'getDomain' => $domains->getDomain(...),
            'addDomains' => $domains->addDomains(...),
            'refreshDomain' => $domains->refreshDomain(...),
            'assignDomain' => $domains->assignDomain(...),
            'lookup' => $domains->lookup(...),
        ];
    }

    /** Hides the tools a caller cannot use. Each handler checks again. */
    public function isMcpToolEnabled(string $tool): bool
    {
        return (new McpDomains($this->container))->isToolEnabled($tool);
    }

    public function getPluginName(): string
    {
        return 'Deed';
    }

    public function getPluginDescription(): string
    {
        return 'Track domain registrations and renewals in Kanboard with RDAP lookups.';
    }

    public function getPluginAuthor(): string
    {
        return 'Carmelo Santana';
    }

    public function getPluginVersion(): string
    {
        return '1.4.0';
    }

    public function getPluginHomepage(): string
    {
        return 'https://github.com/carmelosantana/kanboard-deed';
    }

    public function getPluginLicense(): string
    {
        return 'MIT';
    }

    public function getCompatibleVersion(): string
    {
        return '>=1.2.47';
    }
}
