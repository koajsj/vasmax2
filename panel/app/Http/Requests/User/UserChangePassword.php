<?php

namespace App\Http\Requests\User;

use App\Services\Auth\WebCredentials;
use Illuminate\Foundation\Http\FormRequest;

class UserChangePassword extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            'old_password' => ['required', 'string', 'max:1024'],
            'new_password' => WebCredentials::passwordRules(),
        ];
    }

    public function messages()
    {
        return [
            'old_password.required' => __('Old password cannot be empty'),
            'new_password.required' => __('New password cannot be empty'),
        ];
    }
}
