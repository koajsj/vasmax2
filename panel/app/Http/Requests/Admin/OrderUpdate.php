<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class OrderUpdate extends FormRequest
{
    public function rules(): array
    {
        return [
            'trade_no' => ['required', 'string', 'max:36'],
            'status' => ['prohibited'],
            'commission_status' => ['required', 'integer', 'in:0,1,3'],
        ];
    }
}
