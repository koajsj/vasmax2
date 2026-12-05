<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Services\ThemeService;
use Illuminate\Http\Request;

class ThemeController extends Controller
{
    private $themeService;

    public function __construct(ThemeService $themeService)
    {
        $this->themeService = $themeService;
    }

    /**
     * 删除主题
     */
    public function delete(Request $request)
    {
        $payload = $request->validate([
            'name' => 'required|string|max:64'
        ]);
        $this->themeService->delete($payload['name']);
        return $this->success(true);
    }

    /**
     * 获取所有主题和其配置列
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getThemes()
    {
        $data = [
            'themes' => $this->themeService->getList(),
            'active' => admin_setting('frontend_theme', 'Xboard')
        ];
        return $this->success($data);
    }

    /**
     * 获取主题配置
     */
    public function getThemeConfig(Request $request)
    {
        $payload = $request->validate([
            'name' => 'required|string|max:64'
        ]);
        $data = $this->themeService->getConfig($payload['name']);
        return $this->success($data);
    }

    /**
     * 保存主题配置
     */
    public function saveThemeConfig(Request $request)
    {
        $payload = $request->validate([
            'name' => 'required|string|max:64',
            'config' => 'required|array'
        ]);
        $this->themeService->updateConfig($payload['name'], $payload['config']);
        $config = $this->themeService->getConfig($payload['name']);
        return $this->success($config);
    }
}
