<?php

namespace App\Http\Requests\Manufacturing;

use App\Manufacturing\PieceRate;
use App\Models\NetType;
use App\NetTypeStatus;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

class SaveNetTypeRequest extends FormRequest
{
    /**
     * @return array<string, list<string|Closure|Enum>>
     */
    public function rules(): array
    {
        $netType = $this->route('netType');
        $updating = $netType instanceof NetType;

        return [
            'type_name' => [
                'bail',
                $updating ? 'required_without_all:unit_mfg_price,status' : 'required',
                'filled',
                'string',
                'max:150',
                'not_regex:/\x00/',
                function (string $attribute, string $value, Closure $fail) use ($netType): void {
                    // Give immediate feedback. The unique index also checks the name when saving.
                    $query = NetType::query()->whereRaw('lower(type_name) = lower(?)', [$value]);

                    if ($netType instanceof NetType) {
                        $query->whereKeyNot($netType->net_type_id);
                    }

                    if ($query->exists()) {
                        $fail('A net type with this name already exists.');
                    }
                },
            ],
            'unit_mfg_price' => [
                'bail',
                $updating ? 'required_without_all:type_name,status' : 'required',
                'filled',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_scalar($value) && str_starts_with((string) $value, '-')) {
                        $fail('Price cannot be negative.');
                    }
                },
                'regex:'.PieceRate::PATTERN,
            ],
            ...($updating ? [
                'status' => ['sometimes', 'required', 'string', Rule::enum(NetTypeStatus::class)],
                'expected_unit_mfg_price' => ['required_with:unit_mfg_price', 'filled', 'regex:'.PieceRate::PATTERN],
            ] : []),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'type_name.required' => 'Enter a net type name.',
            'type_name.filled' => 'Enter a net type name.',
            'type_name.not_regex' => 'Enter a valid net type name.',
            'type_name.max' => 'The net type name must be at most 150 characters.',
            'unit_mfg_price.required' => 'Enter a unit manufacturing price.',
            'unit_mfg_price.filled' => 'Enter a unit manufacturing price.',
            'unit_mfg_price.regex' => 'Enter a valid price with up to two decimal places.',
        ];
    }
}
