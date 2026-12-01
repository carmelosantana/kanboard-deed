<?php

namespace Kanboard\Plugin\Deed\Test;

use PHPUnit\Framework\TestCase;

class ReadmeApiTest extends TestCase
{
    public function testApiSectionListsEveryProcedureAndRefusesTheApplicationToken(): void
    {
        $readme = file_get_contents(__DIR__.'/../README.md');
        $this->assertSame(1, preg_match('/^## API\h*\R(.*?)(?=^## |\z)/ms', $readme, $section));

        foreach ([
            'deedDomainList', 'deedDomainGet', 'deedDomainAdd', 'deedDomainRefresh',
            'deedDomainUpdate', 'deedDomainRemove', 'deedLookup',
        ] as $procedure) {
            $this->assertMatchesRegularExpression('/^\|\h*`'.$procedure.'`\h*\|/m', $section[1]);
        }
        $this->assertStringContainsString('Calls using the application token are refused.', $section[1]);
    }

    public function testReadmeHasOneCurlExampleUsingAPersonalTokenFromTheEnvironment(): void
    {
        $readme = file_get_contents(__DIR__.'/../README.md');
        preg_match_all('/^```[^\r\n]*\R(curl\h.*?)(?=^```\h*$)/ms', $readme, $examples);
        $this->assertCount(1, $examples[1]);

        $example = $examples[1][0];
        $this->assertStringContainsString('curl -u "$KB_USER:$KB_TOKEN"', $example);
        $this->assertStringContainsString('/jsonrpc.php', $example);
        $this->assertSame(1, preg_match("/--data(?:-raw)?\\h+'([^']+)'/", $example, $body));
        $request = json_decode($body[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('deedDomainAdd', $request['method']);
        $this->assertSame('example.com', $request['params']['domains']);
    }
}
