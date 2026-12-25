<?php

use App\Support\Export\CsvCell;

test('CsvCell leaves safe values unchanged', function () {
    expect(CsvCell::cell('hello'))->toBe('hello')
        ->and(CsvCell::cell('2026-10-05T12:00:00+00:00'))->toBe('2026-10-05T12:00:00+00:00')
        ->and(CsvCell::cell(''))->toBe('')
        ->and(CsvCell::cell(null))->toBe('')
        ->and(CsvCell::cell(42))->toBe('42');
});

test('CsvCell neutralizes leading formula characters', function (string $value): void {
    expect(CsvCell::cell($value))->toBe("'{$value}");
})->with([
    'equals' => '=1+1',
    'plus' => '+SUM(A1:A2)',
    'minus' => '-1+2',
    'at' => '@import',
    'tab' => "\t=cmd",
    'carriage return' => "\r=cmd",
]);

test('CsvCell only neutralizes the leading character', function () {
    expect(CsvCell::cell(' value=1'))->toBe(' value=1')
        ->and(CsvCell::cell('x=SUM(1)'))->toBe('x=SUM(1)');
});
