<?php

namespace App\Http\Requests\Manufacturing;

use App\Manufacturing\WeeklyStockWorkforce;
use App\Models\Stock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StoreWeeklyStockRequest extends FormRequest
{
    private ?CarbonImmutable $actionDate = null;

    public function authorize(WeeklyStockWorkforce $workforce): bool
    {
        $user = $this->user();

        return $user instanceof User && $workforce->hasSupervisorProfile($user->user_id);
    }

    public function actionDate(): CarbonImmutable
    {
        return $this->actionDate ??= CarbonImmutable::today(Stock::BUSINESS_TIMEZONE);
    }

    /**
     * @return array<string, list<string|Closure>>
     */
    public function rules(): array
    {
        $currentWeek = $this->actionDate()->startOfWeek(CarbonInterface::MONDAY)->toDateString();

        return [
            'outside_worker_id' => ['required', 'uuid'],
            'week_start_date' => [
                'bail',
                'required',
                'date_format:Y-m-d',
                function (string $attribute, string $value, Closure $fail): void {
                    if (! CarbonImmutable::parse($value, Stock::BUSINESS_TIMEZONE)->isMonday()) {
                        $fail('The production week must start on a Monday.');
                    }
                },
                'after_or_equal:'.$currentWeek,
            ],
            'planned_quantity' => [
                'bail',
                'required',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_int($value) && ! is_string($value)) {
                        $fail('Enter a whole number for the planned quantity.');
                    }
                },
                'integer',
                'min:1',
                'max:'.Stock::MAX_PLANNED_QUANTITY,
            ],
            'status' => ['missing'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'outside_worker_id.required' => 'Select an outside worker.',
            'week_start_date.after_or_equal' => 'Select the current production week or a future week.',
            'planned_quantity.max' => 'A Stock can have at most '.number_format(Stock::MAX_PLANNED_QUANTITY).' items.',
            'status.missing' => 'Batch status cannot be set through this form.',
        ];
    }
}
