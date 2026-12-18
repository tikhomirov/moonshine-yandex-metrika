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
use Tikhomirov\MoonshineYandexMetrika\Services\WebmasterService;
use Tikhomirov\MoonshineYandexMetrika\Support\DatePeriod;
use Tikhomirov\MoonshineYandexMetrika\Support\YandexSettings;

covers(WebmasterService::class);

/**
 * @param  list<Response|Throwable>  $responses
 * @param  list<array{request: RequestInterface, options: array<string, mixed>}>  $history
 */
function wsmMockHttp(object $service, array $responses, array &$history, string $baseUri = 'https://api.webmaster.example/v4/'): void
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

function wsmHistoryQuery(array $entry): array
{
    parse_str($entry['request']->getUri()->getQuery(), $query);

    return $query;
}

function wsmReflect(object $service, string $property): mixed
{
    return (new ReflectionProperty($service, $property))->getValue($service);
}

test('constructor reads webmaster urls user id and cache config', function () {
    config()->set('moonshine-yandex-metrika.webmaster.user_id', 12345);
    config()->set('moonshine-yandex-metrika.webmaster.api_url', 'https://api.webmaster.example/v4/');
    config()->set('moonshine-yandex-metrika.cache_ttl', 99);

    $service = new WebmasterService;
    $http = wsmReflect($service, 'http');

    expect(wsmReflect($service, 'userId'))->toBe('12345')
        ->and(wsmReflect($service, 'apiUrl'))->toBe('https://api.webmaster.example/v4')
        ->and(wsmReflect($service, 'cacheTtl'))->toBe(99)
        ->and((string) $http->getConfig('base_uri'))->toBe('https://api.webmaster.example/v4/')
        ->and($http->getConfig('timeout'))->toBe(20)
        ->and($http->getConfig('headers')['Authorization'])->toBe('OAuth test-token')
        ->and($http->getConfig('headers')['Accept'])->toBe('application/json');
});

test('constructor ignores empty and non scalar webmaster user ids', function () {
    config()->set('moonshine-yandex-metrika.webmaster.user_id', '');
    expect(wsmReflect(new WebmasterService, 'userId'))->toBeNull();

    config()->set('moonshine-yandex-metrika.webmaster.user_id', ['nested']);
    expect(wsmReflect(new WebmasterService, 'userId'))->toBeNull();

    config()->set('moonshine-yandex-metrika.webmaster.user_id', null);
    expect(wsmReflect(new WebmasterService, 'cacheTtl'))->toBe(3600);

    config()->set('moonshine-yandex-metrika.cache_ttl', null);
    expect(wsmReflect(new WebmasterService, 'cacheTtl'))->toBe(3600);
});

test('isConfigured requires a token and a host', function () {
    migrateSettingsTable();
    app(YandexSettings::class)->save(['host_id' => 'https:demo.example:443']);

    expect((new WebmasterService)->isConfigured())->toBeTrue();

    config()->set('moonshine-yandex-metrika.token', '');
    app(YandexSettings::class)->refresh();
    expect((new WebmasterService)->isConfigured())->toBeFalse();

    config()->set('moonshine-yandex-metrika.token', 'test-token');
    app(YandexSettings::class)->clear();
    config()->set('moonshine-yandex-metrika.webmaster.host_id', '');
    config()->set('app.url', 'https://no-host.example');
    $history = [];
    $service = new WebmasterService;
    wsmMockHttp($service, [apiJson(['hosts' => []]), apiJson(['user_id' => 1])], $history);

    expect($service->isConfigured())->toBeFalse();
});

test('hosts need a token and a resolved user id', function () {
    config()->set('moonshine-yandex-metrika.token', '');
    config()->set('moonshine-yandex-metrika.webmaster.user_id', '42');
    app(YandexSettings::class)->refresh();
    $history = [];
    $service = new WebmasterService;
    wsmMockHttp($service, [], $history);

    expect($service->hosts())->toBeNull()
        ->and($history)->toHaveCount(0);

    config()->set('moonshine-yandex-metrika.token', 'test-token');
    config()->set('moonshine-yandex-metrika.webmaster.user_id', '');
    app(YandexSettings::class)->refresh();
    $noUser = new WebmasterService;
    wsmMockHttp($noUser, [apiJson(['error' => 'no user'])], $history);

    expect($noUser->hosts())->toBeNull();
});

test('hosts parse the response and cache it', function () {
    config()->set('moonshine-yandex-metrika.webmaster.user_id', '42');
    $history = [];
    $service = new WebmasterService;
    wsmMockHttp($service, [apiJson(['hosts' => [
        ['host_id' => 'https:demo.example:443', 'unicode_host_url' => 'https://demo.example/', 'verified' => true],
    ]])], $history);

    expect($service->hosts())->toBe([
        ['host_id' => 'https:demo.example:443', 'url' => 'https://demo.example', 'verified' => true],
    ])
        ->and($history[0]['request']->getUri()->getPath())->toBe('/v4/user/42/hosts');

    $key = 'yandex_webmaster_'.md5('user/42/hosts|'.serialize([]).'|'.sha1('test-token'));
    expect(Cache::has($key))->toBeTrue();
});

test('hosts from response skip invalid entries and use url fallbacks', function () {
    $hosts = WebmasterService::hostsFromResponse([
        'hosts' => [
            'invalid',
            ['no_host_id' => true],
            ['host_id' => ''],
            ['host_id' => 99, 'ascii_host_url' => 'https://ascii.example/'],
            ['host_id' => 'https:id.example:443', 'unicode_host_url' => 'https://unicode.example/', 'verified' => 1],
            ['host_id' => 'https:other.example:443', 'unicode_host_url' => ['nested']],
            ['host_id' => ['array'], 'unicode_host_url' => 'https:non-scalar.example:443'],
        ],
    ]);

    expect($hosts)->toBe([
        ['host_id' => '99', 'url' => 'https://ascii.example', 'verified' => false],
        ['host_id' => 'https:id.example:443', 'url' => 'https://unicode.example', 'verified' => true],
        ['host_id' => 'https:other.example:443', 'url' => 'https:other.example:443', 'verified' => false],
        ['host_id' => '', 'url' => 'https:non-scalar.example:443', 'verified' => false],
    ]);
});

test('host matching compares scheme host and port ignoring www and case', function () {
    $hosts = ['https:example.com:443', 'http:sub.example.org:8080', 'invalid', 'https:www.example.net:443'];

    expect(WebmasterService::matchHostByUrl($hosts, 'https://www.example.com/path'))->toBe('https:example.com:443')
        ->and(WebmasterService::matchHostByUrl($hosts, 'http://sub.example.org:8080'))->toBe('http:sub.example.org:8080')
        ->and(WebmasterService::matchHostByUrl($hosts, 'https://example.net'))->toBe('https:www.example.net:443')
        ->and(WebmasterService::matchHostByUrl($hosts, 'ftp://example.com'))->toBeNull()
        ->and(WebmasterService::matchHostByUrl($hosts, ''))->toBeNull()
        ->and(WebmasterService::matchHostByUrl($hosts, 'https://missing.example'))->toBeNull();
});

test('url keys require http scheme and host and default the port', function () {
    $urlKey = new ReflectionMethod(WebmasterService::class, 'urlKey');

    expect($urlKey->invoke(null, 'https://WWW.Example.com'))->toBe('https://example.com:443')
        ->and($urlKey->invoke(null, 'http://example.com'))->toBe('http://example.com:80')
        ->and($urlKey->invoke(null, 'https://example.com:8443/x'))->toBe('https://example.com:8443')
        ->and($urlKey->invoke(null, 'ftp://example.com'))->toBeNull()
        ->and($urlKey->invoke(null, 'not a url'))->toBeNull();
});

test('host resolution prefers db then app url then env then a single host', function () {
    migrateSettingsTable();
    $settings = app(YandexSettings::class);
    $settings->save(['host_id' => 'https:db.example:443']);

    $db = new WebmasterService;
    expect($db->hostId())->toBe('https:db.example:443')
        ->and($db->hostSource())->toBe('db');

    $settings->clear();
    config()->set('moonshine-yandex-metrika.webmaster.host_id', '');
    config()->set('app.url', 'https://auto.example');
    $history = [];
    $auto = new WebmasterService;
    wsmMockHttp($auto, [apiJson(['user_id' => 1]), apiJson(['hosts' => [
        ['host_id' => 'https:auto.example:443'],
    ]])], $history);

    expect($auto->hostId())->toBe('https:auto.example:443')
        ->and($auto->hostSource())->toBe('auto');

    config()->set('app.url', 'https://no-match.example');
    config()->set('moonshine-yandex-metrika.webmaster.host_id', 'https:env.example:443');
    $env = new WebmasterService;
    wsmMockHttp($env, [apiJson(['user_id' => 1]), apiJson(['hosts' => [
        ['host_id' => 'https:other.example:443'],
    ]])], $history);

    expect($env->hostId())->toBe('https:env.example:443')
        ->and($env->hostSource())->toBe('env');

    config()->set('moonshine-yandex-metrika.webmaster.host_id', '');
    Cache::flush();
    $single = new WebmasterService;
    wsmMockHttp($single, [apiJson(['user_id' => 1]), apiJson(['hosts' => [
        ['host_id' => 'https:only.example:443'],
    ]])], $history);

    expect($single->hostId())->toBe('https:only.example:443')
        ->and($single->hostSource())->toBe('auto');

    Cache::flush();
    $none = new WebmasterService;
    wsmMockHttp($none, [apiJson(['user_id' => 1]), apiJson(['hosts' => []])], $history);

    expect($none->hostId())->toBe('')
        ->and($none->hostSource())->toBeNull();
});

test('summary parses problems counts and sqi', function () {
    migrateSettingsTable();
    app(YandexSettings::class)->save(['host_id' => 'https:demo.example:443']);
    config()->set('moonshine-yandex-metrika.webmaster.user_id', '7');
    $history = [];
    $service = new WebmasterService;
    wsmMockHttp($service, [apiJson([
        'site_problems' => ['FATAL' => '2', 'CRITICAL' => '1.9', 'POSSIBLE_PROBLEM' => 'x', 'RECOMMENDATION' => 4.9],
        'searchable_pages_count' => '10.7',
        'excluded_pages_count' => 'x',
        'sqi' => '8',
    ]), apiJson(['site_problems' => 'broken', 'sqi' => 'n/a'])], $history);

    expect($service->summary())->toBe([
        'searchable_pages_count' => 10,
        'excluded_pages_count' => 0,
        'site_problems' => [
            'FATAL' => 2,
            'CRITICAL' => 1,
            'POSSIBLE_PROBLEM' => 0,
            'RECOMMENDATION' => 4,
        ],
        'problems_total' => 7,
        'sqi' => 8,
    ])->and(tap($service, fn () => Cache::flush())->summary())->toBe([
        'searchable_pages_count' => 0,
        'excluded_pages_count' => 0,
        'site_problems' => [
            'FATAL' => 0,
            'CRITICAL' => 0,
            'POSSIBLE_PROBLEM' => 0,
            'RECOMMENDATION' => 0,
        ],
        'problems_total' => 0,
        'sqi' => null,
    ]);
});

test('summary and external links stop without a user or api data', function () {
    config()->set('moonshine-yandex-metrika.webmaster.user_id', '42');
    $history = [];
    $service = new WebmasterService;
    wsmMockHttp($service, [
        apiJson(['hosts' => []]),
        apiJson(['searchable_pages_count' => 5]),
        apiJson(['indicators' => ['LINKS_TOTAL_COUNT' => [['value' => 9]]]]),
    ], $history);

    // Не настроено (нет host_id): API не вызывается, даже когда user_id известен.
    expect($service->summary())->toBeNull()
        ->and($service->externalLinksTotal())->toBeNull()
        ->and($history)->toHaveCount(1);
});

test('external links total reads the last indicator value', function () {
    migrateSettingsTable();
    app(YandexSettings::class)->save(['host_id' => 'https:demo.example:443']);
    config()->set('moonshine-yandex-metrika.webmaster.user_id', '7');
    $history = [];
    $service = new WebmasterService;
    wsmMockHttp($service, [
        apiJson(['indicators' => ['LINKS_TOTAL_COUNT' => [['value' => 1], ['value' => '12']]]]),
        apiJson(['indicators' => ['LINKS_TOTAL_COUNT' => []]]),
        apiJson(['indicators' => ['LINKS_TOTAL_COUNT' => [['value' => 'n/a'], 'invalid']]]),
        apiJson(['indicators' => ['LINKS_TOTAL_COUNT' => 'broken']]),
        apiJson(['indicators' => ['LINKS_TOTAL_COUNT' => [['value' => 'x']]]]),
    ], $history);

    expect($service->externalLinksTotal())->toBe(12)
        ->and(tap($service, fn () => Cache::flush())->externalLinksTotal())->toBe(0)
        ->and(tap($service, fn () => Cache::flush())->externalLinksTotal())->toBe(0)
        ->and(tap($service, fn () => Cache::flush())->externalLinksTotal())->toBe(0)
        ->and(tap($service, fn () => Cache::flush())->externalLinksTotal())->toBe(0);

    expect(wsmHistoryQuery($history[0]))->toBe(['indicator' => 'LINKS_TOTAL_COUNT']);
});

test('popular queries report returns rows for the period', function () {
    Carbon::setTestNow('2026-11-15 12:00:00');
    migrateSettingsTable();
    app(YandexSettings::class)->save(['host_id' => 'https:demo.example:443']);
    config()->set('moonshine-yandex-metrika.webmaster.user_id', '7');
    $history = [];
    $service = new WebmasterService;
    wsmMockHttp($service, [apiJson([
        'queries' => [
            ['query_text' => 'flag', 'indicators' => [
                'TOTAL_SHOWS' => '10.9', 'TOTAL_CLICKS' => 2, 'AVG_SHOW_POSITION' => 1.26, 'AVG_CLICK_POSITION' => '3.456',
            ]],
            ['query_text' => 'odd', 'indicators' => ['TOTAL_SHOWS' => 'n/a', 'TOTAL_CLICKS' => 'x']],
            'invalid',
            ['query_text' => 42, 'indicators' => 'broken'],
        ],
        'date_from' => '2026-11-01T00:00:00+03:00',
        'date_to' => '2026-11-15T23:59:59+03:00',
    ])], $history);

    $report = $service
        ->forPeriod(DatePeriod::custom('2026-11-01', '2026-11-15'))
        ->popularQueriesReport(9999);

    expect($report['rows'])->toBe([
        ['query' => 'flag', 'shows' => 10, 'clicks' => 2, 'avg_show_position' => 1.3, 'avg_click_position' => 3.5],
        ['query' => 'odd', 'shows' => 0, 'clicks' => 0, 'avg_show_position' => null, 'avg_click_position' => null],
        ['query' => '', 'shows' => 0, 'clicks' => 0, 'avg_show_position' => null, 'avg_click_position' => null],
    ])
        ->and($report['date_from'])->toBe('2026-11-01')
        ->and($report['date_to'])->toBe('2026-11-15')
        ->and($report['used_fallback'])->toBeFalse();

    $rawQuery = $history[0]['request']->getUri()->getQuery();
    $query = wsmHistoryQuery($history[0]);
    expect($query['order_by'])->toBe('TOTAL_SHOWS')
        ->and($rawQuery)->toContain('query_indicator=TOTAL_SHOWS&query_indicator=TOTAL_CLICKS&query_indicator=AVG_SHOW_POSITION&query_indicator=AVG_CLICK_POSITION')
        ->and($query['device_type_indicator'])->toBe('ALL')
        ->and($query['limit'])->toBe('500')
        ->and($query['offset'])->toBe('0')
        ->and($query['date_from'])->toBe('2026-11-01T00:00:00+00:00')
        ->and($query['date_to'])->toBe('2026-11-15T23:59:59+00:00');
});

test('popular queries use the default limit', function () {
    migrateSettingsTable();
    app(YandexSettings::class)->save(['host_id' => 'https:demo.example:443']);
    config()->set('moonshine-yandex-metrika.webmaster.user_id', '7');
    $history = [];
    $service = new WebmasterService;
    wsmMockHttp($service, [apiJson(['queries' => [['query_text' => 'x', 'indicators' => []]]])], $history);

    $service->popularQueries();

    expect(wsmHistoryQuery($history[0])['limit'])->toBe('10');
});

test('popular queries fall back to the last available window', function () {
    migrateSettingsTable();
    app(YandexSettings::class)->save(['host_id' => 'https:demo.example:443']);
    config()->set('moonshine-yandex-metrika.webmaster.user_id', '7');
    $history = [];
    $service = new WebmasterService;
    wsmMockHttp($service, [
        apiJson(['queries' => []]),
        apiJson(['queries' => [['query_text' => 'late', 'indicators' => []]], 'date_from' => ['array']]),
    ], $history);

    $report = $service->popularQueriesReport(0);

    expect($report['rows'])->toHaveCount(1)
        ->and($report['used_fallback'])->toBeTrue()
        ->and($report['date_from'])->toBeNull()
        ->and(wsmHistoryQuery($history[1]))->not->toHaveKey('date_from')
        ->and(wsmHistoryQuery($history[0])['limit'])->toBe('1');
});

test('popular queries report is empty when not configured', function () {
    config()->set('moonshine-yandex-metrika.token', '');
    app(YandexSettings::class)->refresh();

    expect((new WebmasterService)->popularQueriesReport())->toBe([
        'rows' => [],
        'date_from' => null,
        'date_to' => null,
        'used_fallback' => false,
    ]);
});

test('cabinet urls use the host id or display host', function () {
    migrateSettingsTable();
    $settings = app(YandexSettings::class);
    $settings->save(['host_id' => 'https:demo.example:443']);
    $service = new WebmasterService;

    expect($service->cabinetSummaryUrl())->toBe('https://webmaster.yandex.ru/site/https:demo.example:443/dashboard')
        ->and($service->cabinetIndexingUrl())->toEndWith('/indexing')
        ->and($service->cabinetDiagnosticsUrl())->toEndWith('/diagnostics')
        ->and($service->cabinetLinksUrl())->toEndWith('/links')
        ->and($service->cabinetQueriesUrl())->toEndWith('/search/?queryType=POPULAR');

    $settings->clear();
    config()->set('moonshine-yandex-metrika.webmaster.host_id', '');
    $history = [];
    $empty = new WebmasterService;
    wsmMockHttp($empty, [apiJson(['user_id' => 1]), apiJson(['hosts' => []])], $history);

    expect($empty->cabinetSummaryUrl())->toBe('https://webmaster.yandex.ru/site/site/dashboard');

    $cabinet = new ReflectionMethod(WebmasterService::class, 'cabinetUrl');
    $cabinet->setAccessible(true);
    expect($cabinet->invoke($empty, '/diagnostics'))->toBe('https://webmaster.yandex.ru/site/site/diagnostics');
});

test('display host strips the scheme and port', function () {
    migrateSettingsTable();
    $settings = app(YandexSettings::class);

    $settings->save(['host_id' => 'https:demo.example:443']);
    expect((new WebmasterService)->displayHost())->toBe('demo.example');

    $settings->save(['host_id' => 'custom-host']);
    expect((new WebmasterService)->displayHost())->toBe('custom-host');

    $settings->clear();
    config()->set('moonshine-yandex-metrika.webmaster.host_id', '');
    $history = [];
    $service = new WebmasterService;
    wsmMockHttp($service, [apiJson(['user_id' => 1]), apiJson(['hosts' => []])], $history);

    expect($service->displayHost())->toBe('site');
});

test('resolve user id caches the api value', function () {
    $history = [];
    $service = new WebmasterService;
    wsmMockHttp($service, [apiJson(['user_id' => '555'])], $history);

    expect($service->resolveUserId())->toBe('555')
        ->and($service->resolveUserId())->toBe('555')
        ->and($history)->toHaveCount(1);

    config()->set('moonshine-yandex-metrika.token', '');
    app(YandexSettings::class)->refresh();
    $noToken = new WebmasterService;
    wsmMockHttp($noToken, [apiJson(['user_id' => 5])], $history);
    expect($noToken->resolveUserId())->toBeNull();

    config()->set('moonshine-yandex-metrika.token', 'test-token');
    app(YandexSettings::class)->refresh();
    Cache::flush();
    $invalid = new WebmasterService;
    wsmMockHttp($invalid, [apiJson(['user_id' => ['array']])], $history);
    expect($invalid->resolveUserId())->toBeNull();

    $missing = new WebmasterService;
    wsmMockHttp($missing, [apiJson(['error' => 'none'])], $history);
    expect($missing->resolveUserId())->toBeNull();
});

test('requests cache by path query and token and log guzzle errors', function () {
    $history = [];
    $service = new WebmasterService;
    wsmMockHttp($service, [apiJson(['ok' => true])], $history);
    $get = new ReflectionMethod(WebmasterService::class, 'get');
    $get->setAccessible(true);

    expect($get->invoke($service, 'user/1/hosts'))->toBe(['ok' => true]);

    $key = 'yandex_webmaster_'.md5('user/1/hosts|'.serialize([]).'|'.sha1('test-token'));
    expect(Cache::has($key))->toBeTrue();

    Cache::flush();
    Log::shouldReceive('channel')->with('single')->andReturnSelf();
    Log::shouldReceive('error')->once()->with('[YandexWebmaster] API error: down');
    $error = new WebmasterService;
    wsmMockHttp($error, [new ConnectException('down', new PsrRequest('GET', 'https://api.webmaster.example'))], $history);

    expect($get->invoke($error, 'user/1/hosts'))->toBeNull();
});

test('requests return null for non array json and respect the cache ttl switch', function () {
    $history = [];
    $service = new WebmasterService;
    wsmMockHttp($service, [new Response(200, [], '123')], $history);
    $get = new ReflectionMethod(WebmasterService::class, 'get');
    $get->setAccessible(true);

    expect($get->invoke($service, 'user/1/hosts'))->toBeNull();

    config()->set('moonshine-yandex-metrika.cache_ttl', 0);
    $uncached = new WebmasterService;
    wsmMockHttp($uncached, [apiJson(['a' => 1]), apiJson(['a' => 1])], $history);

    $get->invoke($uncached, 'user/1/hosts');
    $get->invoke($uncached, 'user/1/hosts');

    expect($history)->toHaveCount(3);
});

test('requests use the configured store and honour short ttls', function () {
    config()->set('cache.stores.named', ['driver' => 'array']);
    config()->set('moonshine-yandex-metrika.cache_store', 'named');
    config()->set('moonshine-yandex-metrika.cache_ttl', 60);
    $history = [];
    $service = new WebmasterService;
    wsmMockHttp($service, [apiJson(['a' => 1]), apiJson(['b' => 2]), apiJson(['c' => 3])], $history);
    $get = new ReflectionMethod(WebmasterService::class, 'get');
    $get->setAccessible(true);

    $get->invoke($service, 'user/9/hosts');

    $key = 'yandex_webmaster_'.md5('user/9/hosts|'.serialize([]).'|'.sha1('test-token'));
    expect(Cache::store('named')->has($key))->toBeTrue();

    // Явный ttl меньше cache_ttl: запись должна истечь через секунду.
    $get->invoke($service, 'user/9/pages', [], 1);
    $shortKey = 'yandex_webmaster_'.md5('user/9/pages|'.serialize([]).'|'.sha1('test-token'));
    expect(Cache::store('named')->has($shortKey))->toBeTrue();
    sleep(2);
    expect(Cache::store('named')->has($shortKey))->toBeFalse();

    // Явный ttl больше cache_ttl: всё равно ограничен cache_ttl.
    config()->set('moonshine-yandex-metrika.cache_ttl', 1);
    $bounded = new WebmasterService;
    wsmMockHttp($bounded, [apiJson(['a' => 2])], $history);
    $get->invoke($bounded, 'user/9/stats', [], 3600);
    $boundedKey = 'yandex_webmaster_'.md5('user/9/stats|'.serialize([]).'|'.sha1('test-token'));
    expect(Cache::store('named')->has($boundedKey))->toBeTrue();
    sleep(2);
    expect(Cache::store('named')->has($boundedKey))->toBeFalse();
});

test('flatten query converts scalars and arrays to strings', function () {
    $flatten = new ReflectionMethod(WebmasterService::class, 'flattenQuery');
    $flatten->setAccessible(true);

    expect($flatten->invoke(new WebmasterService, [
        'scalar' => 5,
        'bool' => true,
        'null' => null,
        'array' => ['a' => 1, 'b' => ['nested'], 'c' => null],
    ]))->toBe([
        'scalar' => '5',
        'bool' => '1',
        'null' => '',
        'array' => ['1', '', ''],
    ]);
});
