<?php

namespace Kanboard\Plugin\DeedStub;

use Kanboard\Core\Plugin\Base;
use Kanboard\Plugin\Deed\Client\HttpFetcher;
use Kanboard\Plugin\Deed\Client\Resolver;

/** For mcp.sh only. Answers Deed's registry requests from memory, so no request leaves the container. */
class Plugin extends Base
{
    public function initialize()
    {
    }

    /** Plugins load in no set order, so wait until Deed has registered its own fetcher. */
    public function onStartup()
    {
        $this->container['deedHttp'] = static fn () => new HttpFetcher('stub', 'http://127.0.0.1/', new class extends Resolver {
            public function resolve(string $host): array
            {
                return ['8.8.8.8'];
            }
        }, self::answer(...));
    }

    private static function answer(array $options): int
    {
        $url = $options[CURLOPT_URL];
        error_log('DeedStub answered '.$url);
        $server = ['https://rdap.stub.example/'];
        $domain = static fn (int $days): array => [
            'objectClassName' => 'domain',
            'events' => [['eventAction' => 'expiration', 'eventDate' => gmdate('Y-m-d\T12:00:00\Z', time() + $days * 86400)]],
            'entities' => [['roles' => ['registrar'], 'vcardArray' => ['vcard', [['fn', [], 'text', 'Stub Registrar']]]]],
            'nameservers' => [['ldhName' => 'ns1.stub.example']],
        ];
        $body = match ($url) {
            'https://data.iana.org/rdap/dns.json' => ['services' => [[['example'], $server]]],
            'https://data.iana.org/rdap/ipv4.json' => ['services' => [[['192.0.2.0/24'], $server]]],
            'https://data.iana.org/rdap/asn.json' => ['services' => [[['64496-64511'], $server]]],
            'https://rdap.stub.example/domain/soon.example' => $domain(10),
            'https://rdap.stub.example/domain/later.example' => $domain(300),
            'https://rdap.stub.example/ip/192.0.2.1' => ['objectClassName' => 'ip network', 'name' => 'STUB-NET', 'startAddress' => '192.0.2.0', 'endAddress' => '192.0.2.255'],
            'https://rdap.stub.example/autnum/64500' => ['objectClassName' => 'autnum', 'name' => 'STUB-AS', 'startAutnum' => 64500, 'endAutnum' => 64500],
            default => null,
        };
        $options[CURLOPT_WRITEFUNCTION](null, json_encode($body));

        return $body === null ? 404 : 200;
    }

    public function getPluginName()
    {
        return 'DeedStub';
    }

    public function getPluginVersion()
    {
        return '1.0.0';
    }
}
