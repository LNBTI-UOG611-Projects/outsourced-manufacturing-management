<?php

namespace App\Concerns;

use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;

trait ProfileValidationRules
{
    /**
     * Get the validation rules used to validate user profiles.
     *
     * @return array<string, array<int, callable|ValidationRule|string>>
     */
    protected function profileRules(?User $user = null): array
    {
        return [
            'name' => $this->nameRules(),
            'email' => $this->emailRules($user),
        ];
    }

    /**
     * Get the validation rules used to validate user names.
     *
     * @return array<int, ValidationRule|string>
     */
    protected function nameRules(): array
    {
        return ['required', 'string', 'max:160'];
    }

    /**
     * Get the validation rules used to validate user emails.
     *
     * @return array<int, callable|ValidationRule|string>
     */
    protected function emailRules(?User $user = null): array
    {
        return [
            'required',
            'string',
            'email',
            'max:254',
            function (string $attribute, mixed $value, \Closure $fail) use ($user): void {
                if (! is_string($value)) {
                    return;
                }

                $exists = User::query()->whereRaw('LOWER(email) = LOWER(?)', [$value])
                    ->when($user, fn ($query) => $query->whereKeyNot($user->getKey()))
                    ->exists();
                if ($exists) {
                    $fail('This email address is already in use.');
                }
            },
        ];
    }
}
