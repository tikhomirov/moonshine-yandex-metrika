<?php

declare(strict_types=1);

use Carbon\Carbon;
use Tikhomirov\MoonshineYandexMetrika\Support\DatePeriod;

test('today preset is a single day', function () {
    $now = Carbon::parse('2026-11-15');
    $period = DatePeriod::fromPreset(DatePeriod::PRESET_TODAY, $now);

    expect($period->date1())->toBe('2026-11-15')
        ->and($period->date2())->toBe('2026-11-15')
        ->and($period->dayCount())->toBe(1);
});

test('week preset is today minus 7 days through today', function () {
    $now = Carbon::parse('2026-11-15');
    $period = DatePeriod::fromPreset(DatePeriod::PRESET_WEEK, $now);

    expect($period->date1())->toBe('2026-11-08')
        ->and($period->date2())->toBe('2026-11-15')
        ->and($period->dayCount())->toBe(8);
});

test('month preset starts at first day of current month', function () {
    $now = Carbon::parse('2026-11-15');
    $period = DatePeriod::fromPreset(DatePeriod::PRESET_MONTH, $now);

    expect($period->date1())->toBe('2026-11-01')
        ->and($period->date2())->toBe('2026-11-15');
});

test('quarter preset starts at first day of current quarter', function () {
    $now = Carbon::parse('2026-11-15');
    $period = DatePeriod::fromPreset(DatePeriod::PRESET_QUARTER, $now);

    expect($period->date1())->toBe('2026-10-01')
        ->and($period->date2())->toBe('2026-11-15');
});

test('half year preset uses july for second half', function () {
    $now = Carbon::parse('2026-11-15');
    $period = DatePeriod::fromPreset(DatePeriod::PRESET_HALF_YEAR, $now);

    expect($period->date1())->toBe('2026-07-01')
        ->and($period->date2())->toBe('2026-11-15');
});

test('year preset starts at january first', function () {
    $now = Carbon::parse('2026-11-15');
    $period = DatePeriod::fromPreset(DatePeriod::PRESET_YEAR, $now);

    expect($period->date1())->toBe('2026-01-01')
        ->and($period->date2())->toBe('2026-11-15');
});

test('custom dates from request override preset', function () {
    $period = DatePeriod::fromRequest('week', '2026-01-01', '2026-01-10');

    expect($period->preset)->toBe(DatePeriod::PRESET_CUSTOM)
        ->and($period->date1())->toBe('2026-01-01')
        ->and($period->date2())->toBe('2026-01-10');
});

test('yesterday preset is a single previous day', function () {
    $now = Carbon::parse('2026-11-15');
    $period = DatePeriod::fromPreset(DatePeriod::PRESET_YESTERDAY, $now);

    expect($period->date1())->toBe('2026-11-14')
        ->and($period->date2())->toBe('2026-11-14');
});

test('unknown preset falls back to today via request', function () {
    $period = DatePeriod::fromRequest('not-a-preset', null, null, Carbon::parse('2026-11-15'));

    expect($period->preset)->toBe(DatePeriod::PRESET_TODAY);
});

test('custom period accepts carbon instances and half year starts in january', function () {
    $now = Carbon::parse('2026-05-15');
    $custom = DatePeriod::custom($now->copy()->subDays(2), $now);

    expect($custom->date1())->toBe('2026-05-13')
        ->and(DatePeriod::fromPreset(DatePeriod::PRESET_HALF_YEAR, $now)->date1())->toBe('2026-01-01');
});

test('request without dates defaults to today', function () {
    Carbon::setTestNow('2026-11-15');

    $period = DatePeriod::fromRequest(null, null, null);

    expect($period->preset)->toBe(DatePeriod::PRESET_TODAY)
        ->and($period->date1())->toBe('2026-11-15');

    Carbon::setTestNow();
});

test('presets list contains every supported preset exactly once', function () {
    expect(DatePeriod::PRESETS)->toBe([
        'today',
        'yesterday',
        'week',
        'month',
        'quarter',
        'half_year',
        'year',
    ]);
});

test('half year boundary switches in july exactly', function () {
    expect(DatePeriod::fromPreset(DatePeriod::PRESET_HALF_YEAR, Carbon::parse('2026-06-30'))->date1())->toBe('2026-01-01')
        ->and(DatePeriod::fromPreset(DatePeriod::PRESET_HALF_YEAR, Carbon::parse('2026-07-01'))->date1())->toBe('2026-07-01');
});

test('toQuery keeps the preset for presets and includes dates only for custom', function () {
    $preset = DatePeriod::fromPreset(DatePeriod::PRESET_WEEK, Carbon::parse('2026-11-15'));
    $custom = DatePeriod::custom('2026-01-01', '2026-01-10');

    expect($preset->toQuery())->toBe(['preset' => 'week'])
        ->and($custom->toQuery())->toBe([
            'preset' => 'custom',
            'date_from' => '2026-01-01',
            'date_to' => '2026-01-10',
        ]);
});

test('request normalizes empty dates and presets to the today preset', function () {
    $now = Carbon::parse('2026-11-15');

    expect(DatePeriod::fromRequest('', '', '', $now)->preset)->toBe(DatePeriod::PRESET_TODAY)
        ->and(DatePeriod::fromRequest(null, '', null, $now)->preset)->toBe(DatePeriod::PRESET_TODAY)
        ->and(DatePeriod::fromRequest(null, null, '', $now)->preset)->toBe(DatePeriod::PRESET_TODAY);
});

test('request with only one custom date falls back to the preset', function () {
    $now = Carbon::parse('2026-11-15');

    expect(DatePeriod::fromRequest('week', '2026-01-01', null, $now)->date1())->toBe('2026-11-08')
        ->and(DatePeriod::fromRequest('week', null, '2026-01-10', $now)->date1())->toBe('2026-11-08');
});

test('custom copies carbon inputs without mutating them', function () {
    $from = Carbon::parse('2026-05-13 18:45:00');
    $to = Carbon::parse('2026-05-20 09:10:00');

    $period = DatePeriod::custom($from, $to);

    expect($period->date1())->toBe('2026-05-13')
        ->and($period->date2())->toBe('2026-05-20')
        ->and($from->format('Y-m-d H:i'))->toBe('2026-05-13 18:45')
        ->and($to->format('Y-m-d H:i'))->toBe('2026-05-20 09:10');
});

test('custom rejects a period that ends before it starts', function () {
    DatePeriod::custom('2026-05-20', '2026-05-13');
})->throws(InvalidArgumentException::class);

test('request treats an empty from or to as absent even when the other side is set', function () {
    $now = Carbon::parse('2026-11-15');

    expect(DatePeriod::fromRequest(null, '', '2026-01-10', $now)->preset)->toBe(DatePeriod::PRESET_TODAY)
        ->and(DatePeriod::fromRequest(null, '2026-01-01', '', $now)->preset)->toBe(DatePeriod::PRESET_TODAY);
});
