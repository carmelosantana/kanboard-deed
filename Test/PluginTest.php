<?php

namespace Kanboard\Plugin\Deed\Test;

use Kanboard\Plugin\Deed\Plugin;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

class PluginTest extends TestCase
{
    public function testHarborIsRecommendedAndOptional(): void
    {
        $manifest = json_decode(file_get_contents(__DIR__.'/../plugin.json'), true, 512, JSON_THROW_ON_ERROR);
        $recommended = array_column($manifest['recommends'] ?? [], 'min_version', 'plugin');
        $this->assertSame('2.3.0', $recommended['Harbor'] ?? null);
        $this->assertNotContains('Harbor', array_column($manifest['requires'] ?? [], 'plugin'));
        $this->assertSame('1.0.0', $recommended['Foreman'] ?? null);
    }

    public function testVersionsAgree(): void
    {
        $manifestPath = __DIR__.'/../plugin.json';
        $this->assertFileExists($manifestPath);
        $manifest = json_decode(file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);

        $plugin = new Plugin(new Container());
        $this->assertSame('1.4.0', $manifest['version']);
        $this->assertSame($manifest['version'], $plugin->getPluginVersion());
    }
}
