<?php

use App\Manufacturing\RecordWorkerProgress;
use Illuminate\Validation\ValidationException;

test('sequential stages calculate exact twenty percent increments', function (int $count) {
    $values = [];
    foreach (RecordWorkerProgress::SECTION_KEYS as $index => $key) {
        $values[$key] = $index < $count ? 100 : 0;
    }
    expect(RecordWorkerProgress::sectionOverall($values))->toBe($count * 20);
})->with([0, 1, 2, 3, 4, 5]);

test('fractional or skipped manufacturing stages are rejected', function (array $values) {
    expect(fn () => RecordWorkerProgress::sectionOverall(array_combine(RecordWorkerProgress::SECTION_KEYS, $values)))->toThrow(ValidationException::class);
})->with([
    [[0, 100, 0, 0, 0]], [[100, 0, 100, 0, 0]], [[0, 0, 0, 0, 100]],
    [[15, 0, 0, 0, 0]], [[35, 0, 0, 0, 0]], [[75, 0, 0, 0, 0]], [[100, 100, 100, 100, 99]],
]);
