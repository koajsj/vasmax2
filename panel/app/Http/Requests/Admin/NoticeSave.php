<?php

namespace App\Http\Requests\Admin;

use Illuminate\Database\Eloquent\Casts\Json;
use Illuminate\Foundation\Http\FormRequest;

class NoticeSave extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        return [
            'id' => 'sometimes|nullable|integer|min:1',
            ...self::fieldRules(),
        ];
    }

    public static function fieldRules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'content' => ['bail', 'required', 'string', function ($attribute, $value, $fail) {
                if (strlen($value) > 65535) {
                    $fail('正文字节数超过 65,535。');
                }
            }],
            'img_url' => ['nullable', 'url:http,https', 'max:255'],
            'tags' => ['bail', 'nullable', 'list', function ($attribute, $value, $fail) {
                $encoded = Json::encode($value);
                if (!is_string($encoded) || mb_strlen($encoded) > 255) {
                    $fail('标签格式有误或总长度超出限制。');
                }
            }],
            'tags.*' => ['required', 'string', 'max:255'],
            'show' => ['sometimes', 'boolean'],
        ];
    }

    public function messages()
    {
        return [
            'title.required' => '标题不能为空',
            'content.required' => '内容不能为空',
            'img_url.url' => '图片URL格式不正确',
            'tags.array' => '标签格式不正确'
        ];
    }
}
