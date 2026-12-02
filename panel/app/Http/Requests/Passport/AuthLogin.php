<?php

namespace App\Http\Requests\Passport;

use Illuminate\Foundation\Http\FormRequest;

class AuthLogin extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            'email' => ['nullable', 'required_without:username', 'prohibits:username', 'string', 'max:64'],
            'username' => ['nullable', 'required_without:email', 'string', 'max:64', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]{2,63}$/D'],
            'password' => ['required', 'string', 'max:1024'],
            'security_card_challenge_id' => ['nullable', 'string', 'max:64', 'alpha_num:ascii'],
            'security_card_answers' => ['nullable', 'array', 'max:6'],
            'security_card_answers.*' => ['string', 'max:16']
        ];
    }

    public function messages()
    {
        return [
            'email.required' => __('Email can not be empty'),
            'password.required' => __('Password can not be empty')
        ];
    }
}
