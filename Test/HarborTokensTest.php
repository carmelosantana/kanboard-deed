<?php

namespace Kanboard\Plugin\Deed\Test;

use Kanboard\Core\Http\Request;
use Kanboard\Plugin\Deed\Plugin;
use KanboardTests\units\Base;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Contracts\EventDispatcher\Event;

require_once 'tests/units/Base.php';

final class HarborTokensTest extends Base
{
    private const KIT_TOKENS = [
        '--alert-color-error',
        '--border',
        '--destructive',
        '--destructive-text',
        '--muted-foreground',
        '--space-1',
        '--space-2',
        '--space-4',
        '--success',
        '--warning',
    ];

    public function testOwnCssHexOnlyAsTokenFallbacks(): void
    {
        $css = preg_replace('~/\*.*?\*/~s', '', file_get_contents(__DIR__.'/../Assets/css/deed.css'));
        $kitTokens = implode('|', self::KIT_TOKENS);
        $outsideFallbacks = preg_replace(
            '~\bvar\(\s*(?:'.$kitTokens.')\s*,\s*(?<fallback>(?:[^()]++|\((?&fallback)\))*)\)~i',
            'var()',
            $css
        );
        $this->assertDoesNotMatchRegularExpression('~#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?|oklch)\(~i', $outsideFallbacks);
        $this->assertMatchesRegularExpression('~\bvar\(\s*--warning\s*,~', $css);
        $this->assertStringNotContainsString('--kbx-warning', $css);
        $this->assertDoesNotMatchRegularExpression('~\bvar\(\s*--[\w-]+\s*\)~i', $css);

        $tokensPath = PLUGINS_DIR.'/Harbor/Assets/css/tokens.css';
        if (is_readable($tokensPath)) {
            $tokens = preg_replace('~/\*.*?\*/~s', '', file_get_contents($tokensPath));
            foreach (self::KIT_TOKENS as $token) {
                $this->assertMatchesRegularExpression('~(?:^|[;{\s])'.preg_quote($token, '~').'\s*:~', $tokens);
            }
        }
    }

    public function testTemplatesHaveNoStaticStyle(): void
    {
        $templates = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../Template'));
        foreach ($templates as $template) {
            if ($template->isFile() && $template->getExtension() === 'php') {
                $path = $template->getPathname();
                $this->assertDoesNotMatchRegularExpression('~\sstyle\s*=~i', file_get_contents($path), $path);
            }
        }
    }

    /** @dataProvider assetRoutes */
    public function testAssetsLoadOnlyOnOwnRoutes(string $controller, string $action, string $plugin, bool $expected): void
    {
        (new Plugin($this->container))->initialize();
        $this->container['request'] = new Request(
            $this->container,
            ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/index.php', 'PHP_SELF' => '/index.php'],
            ['controller' => $controller, 'action' => $action, 'plugin' => $plugin]
        );
        $this->container['router']->dispatch();
        $this->container['dispatcher']->dispatch(new Event(), 'app.bootstrap');

        foreach (['css' => 'Assets/css/deed.css', 'js' => 'Assets/js/deed.js'] as $type => $path) {
            $html = $this->container['helper']->hook->asset($type, 'template:layout:'.$type);
            $this->assertSame($expected ? 1 : 0, substr_count($html, 'plugins/Deed/'.$path), "$path on $controller::$action ($plugin)");
        }
    }

    public static function assetRoutes(): iterable
    {
        yield 'dashboard' => ['DashboardController', 'show', '', false];
        yield 'domain' => ['DomainController', 'index', 'Deed', true];
        yield 'lookup' => ['LookupController', 'index', 'Deed', true];
        yield 'settings' => ['DeedSettingsController', 'index', 'Deed', true];
        yield 'project' => ['ProjectDomainsController', 'index', 'Deed', true];
        yield 'other plugin' => ['DomainController', 'index', 'OtherPlugin', false];
        yield 'other controller' => ['DashboardController', 'show', 'Deed', false];
    }
}
