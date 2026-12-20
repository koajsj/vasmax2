<?php

namespace App\Http\Requests\Admin;

use App\Services\Auth\WebCredentials;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UserGenerate extends FormRequest
{
    public function rules(): array
    {
        return [
            'generate_count' => ['required_without:email_prefix', 'nullable', 'integer', 'min:1', 'max:500'],
            'expired_at' => ['nullable', 'integer', 'min:1'],
            'plan_id' => ['nullable', 'integer', Rule::exists('v2_plan', 'id')->whereNull('archived_at')],
            'email_prefix' => ['nullable', 'string', 'max:24', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.+-]*$/D'],
            'email_suffix' => ['required', 'string', 'max:39', 'regex:/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/iD'],
            'password' => WebCredentials::passwordRules(),
            'download_csv' => ['sometimes', 'boolean'],
        ];
    }
}
