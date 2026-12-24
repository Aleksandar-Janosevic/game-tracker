<?php

namespace App\Http\Requests;

use App\Models\User;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UpdateProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        // Emails are stored lowercase, as in AuthController.
        if (is_string($this->input('email'))) {
            $this->merge(['email' => Str::lower(trim($this->input('email')))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $user = $this->user();

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required', 'string', 'email', 'max:255',
                Rule::unique('users', 'email')->ignore($user),
                // Admin access follows the email address, so nobody can move onto or away from an admin one here.
                function (string $attribute, mixed $value, Closure $fail) use ($user) {
                    if ($value !== $user->email && ($user->isAdmin() || User::isAdminEmail((string) $value))) {
                        $fail($user->isAdmin() ? 'The admin account\'s email can\'t be changed here.' : 'This email can\'t be used.');
                    }
                },
            ],
            'timezone' => ['required', 'timezone:all'],
            // The email is the login, so changing it takes the password.
            'email_password' => $this->input('email') === $user->email
                ? ['exclude']
                : ['required', 'string', 'current_password'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email_password.required' => 'Enter your password to change your email.',
            'email_password.current_password' => 'The password is incorrect.',
        ];
    }
}
