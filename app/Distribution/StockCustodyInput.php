<?php

namespace App\Distribution;

use App\Models\Stock;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class StockCustodyInput
{
    /** @return array{submission_id: string, item_ids: list<string>} */
    public static function validate(Request $request): array
    {
        if (array_diff(array_keys($request->except('_token')), ['confirmed', 'submission_id', 'item_ids']) !== []) {
            throw ValidationException::withMessages(['operation' => 'This request contains unsupported fields.']);
        }
        $data = $request->validate(['confirmed' => ['required', 'accepted'], 'submission_id' => ['required', 'uuid'],
            'item_ids' => ['required', 'array', 'list', 'min:1', 'max:'.Stock::MAX_PLANNED_QUANTITY],
            'item_ids.*' => ['required', 'uuid', 'distinct:ignore_case']]);

        return ['submission_id' => strtolower($data['submission_id']), 'item_ids' => array_values(array_map(strtolower(...), $data['item_ids']))];
    }
}
