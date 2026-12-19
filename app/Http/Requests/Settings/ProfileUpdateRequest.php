<?php

namespace App\Http\Requests\Settings;

use App\Actions\WriteStaffProfile;
use App\Concerns\ProfileValidationRules;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class ProfileUpdateRequest extends FormRequest
{
    use ProfileValidationRules;

    protected function prepareForValidation(): void
    {
        $this->merge([
            'name' => is_string($this->input('name')) ? trim($this->input('name')) : $this->input('name'),
            'email' => is_string($this->input('email')) ? trim($this->input('email')) : $this->input('email'),
        ]);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $user = $this->user();

        if (! $user instanceof User) {
            abort(403);
        }

        $staffRules = WriteStaffProfile::rules($this, $user->supportedRole(), $user);
        $staffRules['zone_id'] = ['missing'];
        $staffRules['description'] = ['missing'];

        return [...$this->profileRules($user), ...$staffRules];
    }
}
