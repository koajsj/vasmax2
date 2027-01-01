<?php

namespace App\Http\Requests\Admin;

use App\Services\Auth\WebCredentials;
use Illuminate\Validation\Rule;
use Illuminate\Foundation\Http\FormRequest;

class UserUpdate extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            'id' => 'required|integer',
            'email' => ['nullable', 'string', 'email:strict', 'max:64', Rule::unique('v2_user')->ignore((int) $this->input('id'))],
            'username' => ['sometimes', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9_.-]{2,63}$/D'],
            'password' => ['nullable', ...array_slice(WebCredentials::passwordRules(), 1)],
            'transfer_enable' => ['integer', 'between:0,9007199254740991'],
            'expired_at' => 'nullable|integer',
            'banned' => 'bool',
            'plan_id' => 'nullable|integer',
            'is_admin' => 'missing',
            'is_staff' => 'missing',
            'reset_count' => ['sometimes', 'integer', 'min:0'],
            'u' => ['integer', 'between:0,9007199254740991'],
            'd' => ['integer', 'between:0,9007199254740991'],
            'remarks' => 'nullable|string|max:1000',
            'speed_limit' => 'nullable|integer|min:0|max:100000',
            'upload_mbps' => 'nullable|integer|min:0|max:100000',
            'download_mbps' => 'nullable|integer|min:0|max:100000',
            'device_limit' => 'nullable|integer|min:0|max:10000'
        ];
    }

    public function messages()
    {
        return [
            'email.required' => '邮箱不能为空',
            'email.email' => '邮箱格式不正确',
            'transfer_enable.numeric' => '流量格式不正确',
            'expired_at.integer' => '到期时间格式不正确',
            'banned.in' => '是否封禁格式不正确',
            'plan_id.integer' => '订阅计划格式不正确',
            'u.integer' => '上行流量格式不正确',
            'd.integer' => '下行流量格式不正确',
            'speed_limit.integer' => '限速格式不正确',
            'device_limit.integer' => '设备数量格式不正确'
        ];
    }
}
