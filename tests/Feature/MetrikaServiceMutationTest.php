<?php

declare(strict_types=1);

use Carbon\Carbon;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\RequestInterface;
use Tikhomirov\MoonshineYandexMetrika\Services\MetrikaService;
use Tikhomirov\MoonshineYandexMetrika\Support\DatePeriod;
use Tikhomirov\MoonshineYandexMetrika\Support\YandexSettings;

covers(MetrikaService::class);

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * @param  list<Response|Throwable>  $responses
 * @param  list<array{request: RequestInterface, options: array<string, mixed>}>  $history
 */
function msmMockHttp(object $service, array $responses, array &$history, string $baseUri = 'https://api.example.test/v4/'): void
{
    $mock = new MockHandler($responses);
    $handler = static function ($request, array $options) use ($mock, &$history) {
        $history[] = ['request' => $request, 'options' => $options];

        return $mock($request, $options);
    };
    (new ReflectionProperty($service, 'http'))->setValue($service, new Client([
        'handler' => $handler,
        'base_uri' => $baseUri,
    ]));
}

function msmCounterId(): string
{
    migrateSettingsTable();
    app(YandexSettings::class)->save(['counter_id' => '55555555']);

    return '55555555';
}

/**
 * @return array<string, mixed>
 */
function msmQuery(array $entry): array
{
    parse_str($entry['request']->getUri()->getQuery(), $query);

    return $query;
}

test('constructor reads urls days and cache config', function () {
    Carbon::setTestNow('2026-11-15');
    config()->set('moonshine-yandex-metrika.days', 2);
    config()->set('moonshine-yandex-metrika.api_url', 'https://api.example.test/stat/v1/data');
    config()->set('moonshine-yandex-metrika.management_api_url', 'https://api.example.test/management/v1/');
    config()->set('moonshine-yandex-metrika.cache_ttl', 123);
    config()->set('moonshine-yandex-metrika.cache_store', null);

    $service = new MetrikaService;
    $http = (new ReflectionProperty($service, 'http'))->getValue($service);

    expect((string) $http->getConfig('base_uri'))->toBe('https://api.example.test/stat/v1/data')
        ->and($http->getConfig('timeout'))->toBe(15)
        ->and($http->getConfig('headers')['Authorization'])->toBe('OAuth test-token')
        ->and($http->getConfig('headers')['Accept'])->toBe('application/json')
        ->and((new ReflectionProperty($service, 'managementUrl'))->getValue($service))->toBe('https://api.example.test/management/v1')
        ->and((new ReflectionProperty($service, 'date1'))->getValue($service))->toBe('2026-11-13')
        ->and((new ReflectionProperty($service, 'date2'))->getValue($service))->toBe('2026-11-15')
        ->and((new ReflectionProperty($service, 'cacheTtl'))->getValue($service))->toBe(123);
});

test('constructor falls back to defaults for missing days and cache ttl', function () {
    Carbon::setTestNow('2026-11-15');
    config()->set('moonshine-yandex-metrika.days', null);
    config()->set('moonshine-yandex-metrika.cache_ttl', null);

    $service = new MetrikaService;

    expect((new ReflectionProperty($service, 'days'))->getValue($service))->toBe(0)
        ->and((new ReflectionProperty($service, 'date1'))->getValue($service))->toBe('2026-11-15')
        ->and((new ReflectionProperty($service, 'cacheTtl'))->getValue($service))->toBe(3600);
});

test('constructor uses a single day custom period for one configured day', function () {
    Carbon::setTestNow('2026-11-15');
    config()->set('moonshine-yandex-metrika.days', 1);

    $service = new MetrikaService;

    expect((new ReflectionProperty($service, 'date1'))->getValue($service))->toBe('2026-11-14')
        ->and((new ReflectionProperty($service, 'date2'))->getValue($service))->toBe('2026-11-15');
});

test('every dashboard request sends its exact query', function () {
    Carbon::setTestNow('2026-11-15');
    config()->set('moonshine-yandex-metrika.cache_ttl', 0);
    $counter = msmCounterId();
    $history = [];
    $service = new MetrikaService;

    msmMockHttp($service, array_fill(0, 10, apiJson(['data' => [], 'totals' => []])), $history);

    $service->totalVisits();
    $service->totalPageViews();
    $service->uniqueVisitors();
    $service->bounceRate();
    $service->topPages();
    $service->trafficSources();
    $service->searchPhrases();
    $service->geoCountries();
    $service->browsers();
    $service->visitsByDay();

    $base = ['ids' => $counter, 'date1' => '2026-11-15', 'date2' => '2026-11-15'];
    $queries = array_map(msmQuery(...), $history);

    expect($queries[0])->toBe($base + ['metrics' => 'ym:s:visits'])
        ->and($queries[1])->toBe($base + ['metrics' => 'ym:s:pageviews'])
        ->and($queries[2])->toBe($base + ['metrics' => 'ym:s:users'])
        ->and($queries[3])->toBe($base + ['metrics' => 'ym:s:bounceRate'])
        ->and($queries[4])->toBe($base + [
            'metrics' => 'ym:pv:pageviews',
            'dimensions' => 'ym:pv:URL',
            'limit' => '10',
            'sort' => '-ym:pv:pageviews',
        ])
        ->and($queries[5])->toBe($base + [
            'metrics' => 'ym:s:visits,ym:s:users',
            'dimensions' => 'ym:s:trafficSourceName',
            'limit' => '10',
            'sort' => '-ym:s:visits',
        ])
        ->and($queries[6])->toBe($base + [
            'metrics' => 'ym:s:visits',
            'dimensions' => 'ym:s:searchPhrase',
            'filters' => "ym:s:searchPhrase!='(not set)'",
            'limit' => '10',
            'sort' => '-ym:s:visits',
        ])
        ->and($queries[7])->toBe($base + [
            'metrics' => 'ym:s:visits',
            'dimensions' => 'ym:s:regionCountry',
            'limit' => '20',
            'sort' => '-ym:s:visits',
        ])
        ->and($queries[8])->toBe($base + [
            'metrics' => 'ym:s:visits',
            'dimensions' => 'ym:s:browser',
            'limit' => '10',
            'sort' => '-ym:s:visits',
        ])
        ->and($queries[9])->toBe($base + [
            'metrics' => 'ym:s:visits',
            'dimensions' => 'ym:s:date',
            'sort' => 'ym:s:date',
            'limit' => '1',
        ]);
});

test('visits by day requests one row per day of the period', function () {
    Carbon::setTestNow('2026-11-15');
    config()->set('moonshine-yandex-metrika.cache_ttl', 0);
    msmCounterId();
    $history = [];
    $service = new MetrikaService;
    msmMockHttp($service, [apiJson(['data' => [], 'totals' => []]), apiJson(['data' => [], 'totals' => []])], $history);

    $service->forPeriod(DatePeriod::fromPreset(
        DatePeriod::PRESET_WEEK,
    ))->visitsByDay();

    expect(msmQuery($history[0])['limit'])->toBe('8');
});

test('requests cache successful responses in the configured store', function () {
    Carbon::setTestNow('2026-11-15');
    config()->set('moonshine-yandex-metrika.cache_ttl', 60);
    config()->set('moonshine-yandex-metrika.cache_store', null);
    $counter = msmCounterId();
    $history = [];
    $service = new MetrikaService;
    msmMockHttp($service, [apiJson(['totals' => [5]])], $history);

    expect($service->totalVisits())->toBe(5)
        ->and($service->totalVisits())->toBe(5)
        ->and($history)->toHaveCount(1);

    $key = 'yandex_metrika_'.md5(serialize([
        'ids' => $counter,
        'date1' => '2026-11-15',
        'date2' => '2026-11-15',
        'metrics' => 'ym:s:visits',
    ]));
    expect(Cache::has($key))->toBeTrue();
});

test('requests use the configured cache store and skip caching with ttl zero', function () {
    Carbon::setTestNow('2026-11-15');
    config()->set('cache.stores.named', ['driver' => 'array']);
    config()->set('moonshine-yandex-metrika.cache_ttl', 60);
    config()->set('moonshine-yandex-metrika.cache_store', 'named');
    msmCounterId();
    $history = [];
    $service = new MetrikaService;
    msmMockHttp($service, [apiJson(['totals' => [1]])], $history);

    $service->totalVisits();

    $counter = app(YandexSettings::class)->counterId();
    $key = 'yandex_metrika_'.md5(serialize([
        'ids' => $counter,
        'date1' => '2026-11-15',
        'date2' => '2026-11-15',
        'metrics' => 'ym:s:visits',
    ]));
    expect(Cache::store('named')->has($key))->toBeTrue();

    config()->set('moonshine-yandex-metrika.cache_ttl', 1);
    $shortHistory = [];
    $short = new MetrikaService;
    msmMockHttp($short, [apiJson(['totals' => [2]])], $shortHistory);

    $short->totalPageViews();
    $short->totalPageViews();

    expect($shortHistory)->toHaveCount(1);

    config()->set('moonshine-yandex-metrika.cache_ttl', 0);
    $uncachedHistory = [];
    $uncached = new MetrikaService;
    msmMockHttp($uncached, [apiJson(['totals' => [1]]), apiJson(['totals' => [1]])], $uncachedHistory);

    $uncached->totalVisits();
    $uncached->totalVisits();

    expect($uncachedHistory)->toHaveCount(2);
});

test('requests hit the base url and return null for non array json', function () {
    Carbon::setTestNow('2026-11-15');
    config()->set('moonshine-yandex-metrika.cache_ttl', 0);
    msmCounterId();
    $history = [];
    $service = new MetrikaService;
    msmMockHttp($service, [
        new Response(200, [], '123'),
        new Response(200, [], '"text"'),
    ], $history, 'https://api.example.test/stat/v1/data');

    expect($service->request(['metrics' => 'ym:s:visits']))->toBeNull()
        ->and($service->request(['metrics' => 'ym:s:visits']))->toBeNull()
        ->and($history[0]['request']->getUri()->getPath())->toBe('/stat/v1/data');
});

test('request logs guzzle errors with the full message', function () {
    Carbon::setTestNow('2026-11-15');
    Log::shouldReceive('channel')->with('single')->andReturnSelf();
    Log::shouldReceive('error')->once()->with('[YandexMetrika] API error: boom');
    msmCounterId();
    $history = [];
    $service = new MetrikaService;
    msmMockHttp($service, [new ConnectException('boom', new PsrRequest('GET', 'https://api.example.test'))], $history);

    expect($service->request(['metrics' => 'ym:s:visits']))->toBeNull();
});

test('isConfigured requires both a token and a counter', function () {
    msmCounterId();

    expect((new MetrikaService)->isConfigured())->toBeTrue();

    config()->set('moonshine-yandex-metrika.token', '');
    app(YandexSettings::class)->refresh();
    expect((new MetrikaService)->isConfigured())->toBeFalse();

    config()->set('moonshine-yandex-metrika.token', 'test-token');
    config()->set('moonshine-yandex-metrika.counter_id', '');
    app(YandexSettings::class)->clear();
    $history = [];
    $service = new MetrikaService;
    msmMockHttp($service, [apiJson(['counters' => []])], $history, 'https://api.example.test/management/v1/');

    expect($service->isConfigured())->toBeFalse();
});

test('counters require a token and cache the parsed list by management url and token', function () {
    config()->set('moonshine-yandex-metrika.token', '');
    app(YandexSettings::class)->refresh();
    $history = [];
    $service = new MetrikaService;
    msmMockHttp($service, [apiJson(['counters' => [['id' => 1]]])], $history, 'https://api.example.test/management/v1/');

    expect($service->counters())->toBeNull()
        ->and($history)->toHaveCount(0);

    $key = 'yandex_metrika_counters_'.sha1('https://api-metrika.yandex.net/management/v1|');
    expect(Cache::has($key))->toBeFalse();
});

test('counters fetch, parse and reuse the cached list', function () {
    config()->set('moonshine-yandex-metrika.token', 'test-token');
    app(YandexSettings::class)->refresh();
    $history = [];
    $service = new MetrikaService;
    msmMockHttp($service, [apiJson(['counters' => [['id' => 7, 'name' => 'Demo', 'site' => 'demo.example']]])], $history, 'https://api.example.test/management/v1/');

    expect($service->counters())->toBe([['id' => '7', 'name' => 'Demo', 'site' => 'demo.example', 'sites' => ['demo.example']]])
        ->and($history)->toHaveCount(1)
        ->and(msmQuery($history[0]))->toBe(['per_page' => '1000'])
        ->and($history[0]['options']['timeout'])->toBe(10);

    $management = (new ReflectionProperty($service, 'managementUrl'))->getValue($service);
    $token = (new ReflectionProperty($service, 'token'))->getValue($service);
    $key = 'yandex_metrika_counters_'.sha1($management.'|'.$token);
    expect(Cache::has($key))->toBeTrue();

    $again = new MetrikaService;
    msmMockHttp($again, [], $history, 'https://api.example.test/management/v1/');
    expect($again->counters())->toBe([['id' => '7', 'name' => 'Demo', 'site' => 'demo.example', 'sites' => ['demo.example']]]);
});

test('counters cache in the configured store', function () {
    config()->set('cache.stores.named', ['driver' => 'array']);
    config()->set('moonshine-yandex-metrika.cache_store', 'named');
    $history = [];
    $service = new MetrikaService;
    msmMockHttp($service, [apiJson(['counters' => [['id' => 7]]])], $history, 'https://api.example.test/management/v1/');

    $service->counters();

    $management = (new ReflectionProperty($service, 'managementUrl'))->getValue($service);
    $token = (new ReflectionProperty($service, 'token'))->getValue($service);
    expect(Cache::store('named')->has('yandex_metrika_counters_'.sha1($management.'|'.$token)))->toBeTrue();
});

test('counters return null for invalid payloads and log guzzle errors', function () {
    config()->set('moonshine-yandex-metrika.token', 'test-token');
    app(YandexSettings::class)->refresh();
    Log::shouldReceive('warning')->once()->with('[YandexMetrika] counters: down');
    $history = [];
    $service = new MetrikaService;
    msmMockHttp($service, [
        new ConnectException('down', new PsrRequest('GET', 'https://api.example.test')),
        apiJson(['other' => []]),
        apiJson(['counters' => 'nope']),
    ], $history, 'https://api.example.test/management/v1/');

    expect($service->counters())->toBeNull()
        ->and($service->counters())->toBeNull()
        ->and($service->counters())->toBe([]);
});

test('counters from response skip invalid entries and collect unique sites', function () {
    $counters = MetrikaService::countersFromResponse([
        'counters' => [
            'invalid',
            ['name' => 'no id'],
            ['id' => 'not-numeric'],
            [
                'id' => 123,
                'name' => null,
                'site2' => ['site' => 'https://a.example', 'domain' => 'a.example'],
                'site' => 'https://a.example',
            ],
            [
                'id' => '456',
                'name' => 42,
                'site2' => 'broken',
                'site' => '',
            ],
        ],
    ]);

    expect($counters)->toBe([
        ['id' => '123', 'name' => '', 'site' => 'https://a.example', 'sites' => ['https://a.example', 'a.example']],
        ['id' => '456', 'name' => '42', 'site' => '', 'sites' => []],
    ]);
});

test('counter matching normalizes urls, www and ports', function () {
    $counters = [
        ['id' => '1', 'sites' => ['www.example.com']],
        ['id' => '2', 'sites' => ['example.org:8080']],
        ['id' => '3', 'sites' => ['https://plain.example/path']],
        ['id' => '4', 'sites' => ['example.net:80', 'example.edu:443']],
    ];

    expect(MetrikaService::matchCounterByUrl($counters, 'https://example.com'))->toBe('1')
        ->and(MetrikaService::matchCounterByUrl($counters, 'http://example.org:8080'))->toBe('2')
        ->and(MetrikaService::matchCounterByUrl($counters, 'plain.example'))->toBe('3')
        ->and(MetrikaService::matchCounterByUrl($counters, 'https://example.com:443'))->toBe('1')
        ->and(MetrikaService::matchCounterByUrl($counters, 'https://example.com:80'))->toBe('1')
        ->and(MetrikaService::matchCounterByUrl($counters, 'https://elsewhere.example'))->toBeNull()
        ->and(MetrikaService::matchCounterByUrl($counters, 'https://example.net'))->toBe('4')
        ->and(MetrikaService::matchCounterByUrl($counters, 'https://example.edu'))->toBe('4');
});

test('site keys handle empty invalid and port urls', function () {
    $siteKey = new ReflectionMethod(MetrikaService::class, 'siteKey');

    expect($siteKey->invoke(null, '  '))->toBeNull()
        ->and($siteKey->invoke(null, 'https://EXAMPLE.com:8443/path'))->toBe('example.com:8443')
        ->and($siteKey->invoke(null, 'example.com:443'))->toBe('example.com')
        ->and($siteKey->invoke(null, 'http:///just-a-path'))->toBeNull()
        ->and($siteKey->invoke(null, 'file:///tmp/report.csv'))->toBeNull();
});

test('metric totals handle missing invalid and numeric values', function () {
    Carbon::setTestNow('2026-11-15');
    config()->set('moonshine-yandex-metrika.cache_ttl', 0);
    msmCounterId();
    $history = [];
    $service = new MetrikaService;
    msmMockHttp($service, [
        apiJson(['totals' => '123']),
        apiJson(['totals' => ['4.9']]),
        apiJson(['totals' => []]),
        apiJson(['totals' => '123']),
        apiJson(['totals' => ['4.5678']]),
        apiJson(['totals' => []]),
        apiJson(['totals' => ['abc']]),
        apiJson(['totals' => ['abc']]),
    ], $history);

    expect($service->totalVisits())->toBe(0)
        ->and($service->totalVisits())->toBe(4)
        ->and($service->totalVisits())->toBe(0)
        ->and($service->bounceRate())->toBe(0.0)
        ->and($service->bounceRate())->toBe(4.57)
        ->and($service->bounceRate())->toBe(0.0)
        ->and($service->totalVisits())->toBe(0)
        ->and($service->bounceRate())->toBe(0.0);
});

test('extract rows keeps only valid rows and normalizes dimensions and metrics', function () {
    $extract = new ReflectionMethod(MetrikaService::class, 'extractRows');

    expect($extract->invoke(new MetrikaService, null))->toBe([])
        ->and($extract->invoke(new MetrikaService, ['data' => 'nope']))->toBe([])
        ->and($extract->invoke(new MetrikaService, ['data' => []]))->toBe([])
        ->and($extract->invoke(new MetrikaService, ['data' => [
            'invalid',
            ['dimensions' => [['id' => '7'], ['name' => ['nested']], ['name' => 5], 'bad', []], 'metrics' => ['a' => 1]],
            ['dimensions' => 'broken', 'metrics' => 'n/a'],
        ]]))->toBe([
            ['dimension' => '7 /  / 5 /  / ', 'metrics' => [1]],
            ['dimension' => '', 'metrics' => []],
        ]);
});
