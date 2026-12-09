<?php

namespace App\Http\Requests\Manufacturing;

use App\Manufacturing\PieceRate;
use App\Manufacturing\WeeklyStockWorkforce;
use App\Models\Stock;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class AllocateWeeklyStockRequest extends FormRequest
{
    public function authorize(WeeklyStockWorkforce $workforce): bool
    {
        $user = $this->user();

        return $user instanceof User && $workforce->activeAllocationSupervisor($user->user_id);
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'expected' => ['required', 'array:outside_worker_id,week_start_date,planned_quantity'],
            'expected.outside_worker_id' => ['required', 'uuid'],
            'expected.week_start_date' => ['required', 'date_format:Y-m-d'],
            // The expected value may describe a pre-existing oversized Stock.
            'expected.planned_quantity' => ['required', 'integer:strict', 'min:1', 'max:2147483647'],
            'expected_rates' => ['required', 'array', 'min:1', 'max:'.Stock::MAX_PLANNED_QUANTITY],
            'expected_rates.*' => ['required', 'string', 'regex:'.PieceRate::PATTERN],
            ...self::lineRules(),
        ];
    }

    /** @return array<string, list<string>> */
    public static function lineRules(): array
    {
        return [
            'lines' => ['bail', 'required', 'array', 'list', 'min:1', 'max:'.Stock::MAX_PLANNED_QUANTITY],
            'lines.*' => ['required', 'array:net_type_id,quantity'],
            'lines.*.net_type_id' => ['required', 'uuid', 'distinct:ignore_case'],
            'lines.*.quantity' => ['bail', 'required', 'integer:strict', 'min:1', 'max:'.Stock::MAX_PLANNED_QUANTITY],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $body = $this->isJson() ? $this->json()->all() : $this->request->all();
            if (array_diff(array_keys($body), ['expected', 'lines', 'expected_rates']) !== []) {
                $validator->errors()->add('payload', 'Submit only the expected Stock header, allocation lines and displayed rates.');
            }
        }];
    }
}
