<?php

namespace App\Http\Requests\Admin;

use App\Models\Plan;
use App\Services\VasmaX\AccountPolicy;
use Illuminate\Validation\Rule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Exceptions\HttpResponseException;

class PlanSave extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'id' => ['nullable', 'integer', 'min:1'],
            'name' => 'required|string|max:255',
            'content' => ['nullable', 'string', 'max:16000'],
            'reset_traffic_method' => ['nullable', Rule::in([0, 1, 2, 3, 4])],
            'transfer_enable' => 'integer|required|between:1,8388607',
            'prices' => ['nullable', 'array:' . implode(',', array_keys(Plan::getAvailablePeriods()))],
            'prices.*' => ['nullable', 'numeric', 'between:0,21474836.47', 'decimal:0,2'],
            'group_id' => ['required', 'integer', Rule::exists('v2_server_group', 'id')],
            'speed_limit' => 'integer|nullable|between:0,100000',
            'upload_mbps' => 'integer|nullable|between:0,100000',
            'download_mbps' => 'integer|nullable|between:0,100000',
            'device_limit' => 'integer|nullable|between:0,10000',
            'capacity_limit' => 'integer|nullable|between:0,2147483647',
            'tags' => ['nullable', 'list', 'max:30'],
            'tags.*' => ['string', 'max:64'],
            'show' => ['sometimes', 'boolean'],
            'sell' => ['sometimes', 'boolean'],
            'renew' => ['sometimes', 'boolean'],
            'force_update' => ['sometimes', 'boolean'],
            'allowed_protocols' => ['sometimes', 'nullable', 'list', 'max:12'],
            'allowed_protocols.*' => ['distinct', Rule::in(AccountPolicy::PROTOCOLS)],
            'allowed_node_ids' => ['sometimes', 'nullable', 'list', 'max:500'],
            'allowed_node_ids.*' => ['integer', 'distinct', Rule::exists('v2_server', 'id')],
        ];
    }

    /**
     * Get custom error messages for validator errors.
     */
    public function messages(): array
    {
        return [
            'name.required' => '套餐名称不能为空',
            'name.max' => '套餐名称不能超过 255 个字符',
            'transfer_enable.required' => '流量配额不能为空',
            'transfer_enable.integer' => '流量配额必须是整数',
            'transfer_enable.min' => '流量配额必须大于 0',
            'prices.array' => '价格配置格式错误',
            'prices.*.numeric' => '价格必须是数字',
            'prices.*.min' => '价格不能为负数',
            'group_id.integer' => '权限组ID必须是整数',
            'speed_limit.integer' => '速度限制必须是整数',
            'speed_limit.min' => '速度限制不能为负数',
            'device_limit.integer' => '设备限制必须是整数',
            'device_limit.min' => '设备限制不能为负数',
            'capacity_limit.integer' => '容量限制必须是整数',
            'capacity_limit.min' => '容量限制不能为负数',
            'tags.array' => '标签格式必须是数组',
        ];
    }

    /**
     * Handle a failed validation attempt.
     */
    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(
            response()->json([
                'data' => false,
                'message' => $validator->errors()->first(),
                'errors' => $validator->errors()->toArray()
            ], 422)
        );
    }
}
