<?php

namespace App\Http\Requests\Admin;

use App\Models\Plan;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OrderAssign extends FormRequest
{
    public function rules(): array
    {
        return [
            'plan_id' => ['required', 'integer', 'min:1'],
            'user_id' => ['nullable', 'required_without:email', 'integer', 'min:1'],
            'email' => ['nullable', 'required_without:user_id', 'email', 'max:254'],
            'total_amount' => ['required', 'integer', 'between:1,1000000000'],
            'period' => ['required', Rule::in(array_merge(array_keys(Plan::LEGACY_PERIOD_MAPPING), array_values(Plan::LEGACY_PERIOD_MAPPING)))],
        ];
    }
}
