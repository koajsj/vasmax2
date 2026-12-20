<?php

namespace App\Http\Controllers\V2;

use App\Http\Controllers\Controller;
use App\Services\CaptchaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LocalCaptchaController extends Controller
{
    public function generate(Request $request, CaptchaService $captcha): JsonResponse
    {
        $type = $request->input('type') === 'math' ? 'math' : 'char';
        return response()->json(['data' => $captcha->generate($type)])->header('Cache-Control', 'no-store');
    }

    public function config(Request $request): JsonResponse
    {
        return response()->json(['data' => CaptchaService::getEnabledTypes($this->scene($request))]);
    }

    public function bundle(Request $request, CaptchaService $captcha): JsonResponse
    {
        return response()->json(['data' => $captcha->bundle($this->scene($request))])->header('Cache-Control', 'no-store');
    }

    private function scene(Request $request): string
    {
        return $request->input('scene') === 'admin' ? 'admin' : 'frontend';
    }
}
