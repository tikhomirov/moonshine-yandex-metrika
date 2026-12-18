<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tikhomirov\MoonshineYandexMetrika\Models\YandexMetrikaSetting;
use Tikhomirov\MoonshineYandexMetrika\Services\ConnectionProbe;
use Tikhomirov\MoonshineYandexMetrika\Services\MetrikaService;
use Tikhomirov\MoonshineYandexMetrika\Services\WebmasterService;
use Tikhomirov\MoonshineYandexMetrika\Services\YandexAccountService;
use Tikhomirov\MoonshineYandexMetrika\Support\YandexSettings;

covers(YandexSettings::class);

test('scopes are known only for a stored token', function () {
    migrateSettingsTable();
    $settings = app(YandexSettings::class);

    $settings->save(['scopes' => ['metrika:read']]);
    expect($settings->scopes())->toBeNull();

    $settings->save(['token' => 'db-token-value', 'scopes' => ['metrika:read']]);
    expect($settings->scopes())->toBe(['metrika:read']);
});

test('scopes normalize stored values and treat empty lists as unknown', function () {
    migrateSettingsTable();
    $settings = app(YandexSettings::class);
    $settings->save(['token' => 'db-token-value']);
    $record = YandexMetrikaSetting::query()->firstOrFail();

    $record->scopes = ['b' => 'metrika:read', 'a' => 42];
    $record->save();
    $settings->refresh();
    expect($settings->scopes())->toBe(['metrika:read', '42']);

    $record->scopes = [];
    $record->save();
    $settings->refresh();
    expect($settings->scopes())->toBeNull();

    $record->scopes = null;
    $record->save();
    $settings->refresh();
    expect($settings->scopes())->toBeNull();
});

test('required scopes use the code defaults when config has none', function () {
    $package = config('moonshine-yandex-metrika');
    unset($package['oauth_scopes']);
    config()->set('moonshine-yandex-metrika', $package);

    expect(app(YandexSettings::class)->requiredScopes())->toBe([
        'metrika:read',
        'webmaster:verify',
        'webmaster:hostinfo',
    ]);
});

test('required scopes filter empties, cast scalars and reindex config', function () {
    $settings = app(YandexSettings::class);

    config()->set('moonshine-yandex-metrika.oauth_scopes', [
        'named' => 'metrika:read',
        0 => 42,
        1 => '',
        2 => null,
    ]);

    expect($settings->requiredScopes())->toBe(['metrika:read', '42']);

    config()->set('moonshine-yandex-metrika.oauth_scopes', 'single-scope');
    expect($settings->requiredScopes())->toBe(['single-scope']);
});

test('token obtained date follows the token source', function () {
    migrateSettingsTable();
    $settings = app(YandexSettings::class);

    expect($settings->tokenObtainedAt())->toBeNull();

    $settings->save(['token' => 'db-token-value']);
    expect($settings->tokenObtainedAt())->not->toBeNull();

    // Запись хранит дату, но токен пришёл из env: дата неизвестна.
    $record = YandexMetrikaSetting::query()->firstOrFail();
    $record->token = null;
    $record->token_obtained_at = now();
    $record->save();
    $settings->refresh();

    expect($settings->tokenObtainedAt())->toBeNull();
});

test('record is loaded once until refreshed', function () {
    migrateSettingsTable();
    $settings = app(YandexSettings::class);
    $settings->save(['counter_id' => '111']);

    YandexMetrikaSetting::query()->update(['counter_id' => '222']);
    expect($settings->counterId())->toBe('111');

    $settings->refresh();
    expect($settings->record()?->counter_id)->toBe('222');

    YandexMetrikaSetting::query()->update(['counter_id' => '333']);

    expect($settings->record()?->counter_id)->toBe('222');

    $settings->refresh();

    expect($settings->record()?->counter_id)->toBe('333');
});

test('a fresh settings instance loads the stored record', function () {
    migrateSettingsTable();
    app(YandexSettings::class)->save(['token' => 'db-token-value']);

    expect((new YandexSettings)->token())->toBe('db-token-value');
});

test('refresh drops the cached record so the next read hits the database', function () {
    migrateSettingsTable();
    $settings = app(YandexSettings::class);
    $settings->save(['token' => 'db-token-value']);

    $settings->refresh();

    expect($settings->token())->toBe('db-token-value');
});

test('save keeps untouched keys and preserves scopes without a token change', function () {
    migrateSettingsTable();
    $settings = app(YandexSettings::class);
    $settings->save(['token' => 'db-token-value', 'scopes' => ['metrika:read']]);
    $obtained = $settings->tokenObtainedAt();

    $settings->save(['counter_id' => '999']);

    expect($settings->scopes())->toBe(['metrika:read'])
        ->and($settings->tokenObtainedAt()?->equalTo($obtained))->toBeTrue()
        ->and($settings->counterId())->toBe('999');
});

test('save maps null and blank values back to env fallbacks', function () {
    migrateSettingsTable();
    $settings = app(YandexSettings::class);
    $settings->save(['counter_id' => '999']);

    $settings->save(['counter_id' => null]);
    expect($settings->counterId())->toBe('12345678');

    $settings->save(['counter_id' => '   ']);
    expect($settings->counterId())->toBe('12345678');
});

test('save normalizes scopes arrays and clears them for invalid input', function () {
    migrateSettingsTable();
    $settings = app(YandexSettings::class);

    $settings->save([
        'token' => 'db-token-value',
        'scopes' => ['metrika:read', 42, null, ''],
    ]);
    expect($settings->scopes())->toBe(['metrika:read', '42'])
        ->and($settings->record()?->scopes)->toBe(['metrika:read', '42']);

    $settings->save(['scopes' => ['', 'metrika:read']]);
    expect($settings->record()?->scopes)->toBe(['metrika:read']);

    $settings->save(['scopes' => 'not-an-array']);
    expect($settings->scopes())->toBeNull();

    $settings->save(['token' => 'db-token-value', 'scopes' => ['webmaster:verify']]);
    $settings->save(['token' => 'other-token-value']);
    expect($settings->scopes())->toBeNull();
});

test('save accepts only carbon token dates and resets them when the token changes', function () {
    migrateSettingsTable();
    $settings = app(YandexSettings::class);

    $settings->save([
        'token' => 'db-token-value',
        'token_obtained_at' => '2026-01-02 03:04:05',
    ]);
    expect($settings->tokenObtainedAt())->toBeNull();

    $settings->save(['token_obtained_at' => Carbon::parse('2026-01-02 03:04:05')]);
    expect($settings->tokenObtainedAt()?->format('Y-m-d H:i:s'))->toBe('2026-01-02 03:04:05');

    $settings->save(['token' => 'second-token-value']);
    expect($settings->tokenObtainedAt())->not->toBeNull();

    $settings->save(['token' => '']);
    expect($settings->tokenObtainedAt())->toBeNull();
});

test('clear works without the table and deletes rows with it', function () {
    $settings = app(YandexSettings::class);
    $settings->clear();

    migrateSettingsTable();
    $settings->save(['counter_id' => '999']);
    expect(YandexMetrikaSetting::query()->count())->toBe(1);

    $settings->clear();

    expect(YandexMetrikaSetting::query()->count())->toBe(0)
        ->and($settings->counterId())->toBe('12345678');
});

test('mask hides short secrets and keeps the last four characters', function () {
    expect(YandexSettings::mask('12345678'))->toBe('••••')
        ->and(YandexSettings::mask('123456789'))->toBe('••••6789')
        ->and(YandexSettings::mask('секрет-очень-длинный'))->toBe('••••нный');
});

test('stored values ignore unknown keys, missing records and trim text', function () {
    $settings = app(YandexSettings::class);

    expect($settings->storedValue('token'))->toBe('')
        ->and($settings->storedValue('unknown'))->toBe('');

    migrateSettingsTable();
    $settings->save(['counter_id' => ' 999 ']);

    expect($settings->storedValue('id'))->toBe('')
        ->and($settings->storedValue('counter_id'))->toBe('999');
});

test('save flushes token caches and service instances', function () {
    migrateSettingsTable();
    $settings = app(YandexSettings::class);

    foreach (YandexSettings::TOKEN_CACHE_KEYS as $key) {
        Cache::put($key, 'cached', 60);
    }
    $services = [
        MetrikaService::class,
        WebmasterService::class,
        YandexAccountService::class,
        ConnectionProbe::class,
    ];
    $instances = [];
    foreach ($services as $service) {
        $instances[$service] = app($service);
    }

    $settings->save(['counter_id' => '999']);

    foreach (YandexSettings::TOKEN_CACHE_KEYS as $key) {
        expect(Cache::has($key))->toBeFalse();
    }
    foreach ($services as $service) {
        expect(app($service))->not->toBe($instances[$service]);
    }
});

test('save flushes caches in the configured cache store', function () {
    config()->set('cache.stores.named', ['driver' => 'array']);
    config()->set('moonshine-yandex-metrika.cache_store', 'named');
    migrateSettingsTable();
    $settings = app(YandexSettings::class);
    $key = YandexSettings::TOKEN_CACHE_KEYS[0];

    Cache::store('named')->put($key, 'cached', 60);

    $settings->save(['counter_id' => '999']);
    expect(Cache::store('named')->has($key))->toBeFalse();

    Cache::store('named')->put($key, 'cached', 60);
    $settings->clear();
    expect(Cache::store('named')->has($key))->toBeFalse();
});

test('clear leaves an empty cached record until refresh', function () {
    migrateSettingsTable();
    $settings = app(YandexSettings::class);
    $settings->save(['counter_id' => '999']);
    $settings->clear();

    YandexMetrikaSetting::query()->create(['counter_id' => '777']);

    expect($settings->counterId())->toBe('12345678');

    $settings->refresh();

    expect($settings->counterId())->toBe('777');
});
