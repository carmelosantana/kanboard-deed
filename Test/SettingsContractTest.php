<?php

namespace Kanboard\Plugin\Deed\Test;

use Dom\HTMLDocument;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Security\Role;

require_once __DIR__.'/DeedSettingsControllerTest.php';

final class SettingsContractTest extends DeedPageTestCase
{
    public function testSettingsRendersTheSettingsContract(): void
    {
        $projectId = $this->container['projectModel']->create(['name' => 'Renewals']);
        $fields = [
            'deed_default_project_id' => ['Renewals', 'md', null, (string) $projectId],
            'deed_thresholds' => ['Renewals', 'xs', 'days', '60,21,3'],
            'deed_refresh_hour' => ['Refresh', 'xs', 'h', '19'],
            'deed_batch_size' => ['Refresh', 'xs', 'domains', '75'],
        ];
        $this->assertTrue($this->container['configModel']->save(array_map(static fn ($field) => $field[3], $fields)));
        $this->container['memoryCache']->flush();

        [$status, $html] = $this->dispatch('deed/settings', Role::APP_ADMIN);
        $this->assertSame(200, $status);
        $this->assertSettingsContract($html, 'split', '#config-section .sidebar-content');

        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $form = $document->querySelector('#config-section .sidebar-content form[data-settings-form]');
        $this->assertSame('post', strtolower($form->getAttribute('method')));
        $this->assertCount(2, $form->querySelectorAll('section[data-slot="settings-section"]'));
        $this->assertCount(4, $form->querySelectorAll('[data-slot="setting"]'));
        foreach ($fields as $name => [$section, $width, $unit, $value]) {
            $input = $form->querySelector('[data-part="control"] [name="'.$name.'"]');
            $this->assertNotNull($input, $name);
            $row = $input->closest('[data-slot="setting"]');
            $this->assertNotNull($row, $name);
            $this->assertSame($section, trim($row->closest('section')->querySelector('header h3')->textContent));
            $this->assertSame($width, $row->getAttribute('data-width'));
            $this->assertSame($input->id, $row->querySelector('label')->getAttribute('for'));
            $description = $row->querySelector('[data-part="desc"]');
            $this->assertNotSame('', $description->id);
            $this->assertSame($description->id, $input->getAttribute('aria-describedby'));
            $this->assertNotNull($row->querySelector('[data-part="error"][hidden]'));
            if ($unit === null) {
                $this->assertSame('select', $input->localName);
                $this->assertSame($value, $input->querySelector('option[selected]')->getAttribute('value'));
            } else {
                $wrapper = $input->closest('[data-part="with-unit"]');
                $this->assertNotNull($wrapper, $name);
                $this->assertSame($unit, trim($wrapper->textContent));
                $this->assertSame($value, $input->getAttribute('value'));
            }
        }

        $state = $form->querySelector('[data-slot="save-bar"] [data-part="state"][role="status"]');
        $this->assertNotNull($state);
        $this->assertSame('All changes saved', trim($state->textContent));
    }

    public function testBootstrapRefreshIsItsOwnAction(): void
    {
        [$status, $html] = $this->dispatch('deed/settings', Role::APP_ADMIN);
        $this->assertSame(200, $status);
        $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $page = '#config-section .sidebar-content [data-slot="settings-page"]';
        $settingsForm = $document->querySelector($page.' > form[data-settings-form]');
        $this->assertNotNull($settingsForm);
        $blueButton = $settingsForm->querySelector('button.btn-blue');
        $this->assertNotNull($blueButton);
        $plainButtons = $settingsForm->querySelectorAll('button.btn:not(.btn-blue)');
        $this->assertCount(1, $plainButtons);
        $discard = $plainButtons->item(0);
        $this->assertSame('Discard', trim($discard->textContent));
        $this->assertSame('discard', $discard->getAttribute('data-action'));

        $section = $document->querySelector($page.' > section[data-slot="settings-section"][data-own-actions]');
        $this->assertNotNull($section);
        $this->assertSame('RDAP bootstrap', trim($section->querySelector('header h3')->textContent));
        $desc = $section->querySelector('[data-part="desc"].form-help');
        $this->assertNotNull($desc);
        $this->assertNotSame('', trim($desc->textContent));

        $actionForm = $section->querySelector('form');
        $this->assertNotNull($actionForm);
        $this->assertFalse($settingsForm->contains($actionForm));
        $this->assertSame('post', strtolower($actionForm->getAttribute('method')));
        $this->assertSame(
            $this->container['helper']->url->to('DeedSettingsController', 'refreshBootstrap', ['plugin' => 'Deed']),
            $actionForm->getAttribute('action')
        );
        $this->assertNotNull($actionForm->querySelector('input[name="csrf_token"]'));
        $this->assertSame('Refresh bootstrap', trim($actionForm->querySelector('button[type="submit"]')->textContent));
    }

    public function testKitModulesMatchDeedControllers(): void
    {
        $domainActions = ['index', 'add', 'bulk', 'refresh', 'show', 'dns', 'edit', 'confirm', 'remove'];
        foreach ([
            ['DeedSettingsController', 'index', 'Deed', ['settings']],
            ['DeedSettingsController', 'save', 'Deed', ['settings']],
            ['DeedSettingsController', 'refreshBootstrap', 'Deed', ['settings']],
            ['LookupController', 'index', 'Deed', []],
            ['DashboardController', 'show', '', []],
            ['DeedSettingsController', 'index', 'OtherPlugin', []],
            ['DomainController', 'index', 'OtherPlugin', []],
            ...array_map(static fn ($action) => ['DomainController', $action, 'Deed', ['ops']], $domainActions),
        ] as [$controller, $action, $plugin, $expected]) {
            $this->container['request'] = new Request(
                $this->container,
                ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/index.php', 'PHP_SELF' => '/index.php'],
                ['controller' => $controller, 'action' => $action, 'plugin' => $plugin]
            );
            $router = $this->container['router'];
            $router->dispatch();
            $requested = [];
            $this->container['hook']->merge('kit:modules', $requested, [$router->getController(), $router->getPlugin() ?: null]);
            $this->assertSame($expected, $requested, "$controller::$action ($plugin)");
        }
    }

    private function assertSettingsContract(string $html, string $layout, string $contentSelector): void
    {
        $document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
        $content = $document->querySelector($contentSelector);
        $this->assertNotNull($content);
        $pages = $content->querySelectorAll('[data-slot="settings-page"]');
        $this->assertCount(1, $pages);
        $page = $pages->item(0);
        $this->assertContains($layout, ['split', 'indexed']);
        $this->assertSame($layout, $page->getAttribute('data-layout'));

        $forms = $content->querySelectorAll('form[data-settings-form]');
        $this->assertCount(1, $forms);
        $form = $forms->item(0);
        $this->assertTrue($page->contains($form));
        $bars = $content->querySelectorAll('[data-slot="save-bar"]');
        $this->assertCount(1, $bars);
        $bar = $bars->item(0);
        $this->assertTrue($form->contains($bar));
        $this->assertTrue($bar->classList->contains('form-actions'));
        $submit = $bar->querySelector('button[type="submit"]');
        $this->assertNotNull($submit);
        $this->assertSame('Save', trim($submit->textContent));

        $settings = $page->querySelectorAll('[data-slot="setting"]');
        $this->assertGreaterThan(0, $settings->length);
        foreach ($settings as $setting) {
            $description = $setting->querySelector('[data-part="desc"].form-help');
            $this->assertNotNull($description);
            $this->assertNotSame('', trim($description->textContent));
            $width = $setting->getAttribute('data-width');
            $widthOptional = in_array($setting->getAttribute('data-kind'), ['toggle', 'action', 'readonly'], true);
            if (!$widthOptional || $setting->hasAttribute('data-width')) {
                $this->assertContains($width, ['xs', 'sm', 'md', 'lg', 'full']);
            }
        }

        foreach ($content->querySelectorAll('label[for]') as $label) {
            $id = $label->getAttribute('for');
            $this->assertNotNull($document->getElementById($id), 'Missing control for label targeting ' . $id);
        }
        $this->assertCount(0, $content->querySelectorAll('[style]'));
    }
}
