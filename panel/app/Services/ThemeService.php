<?php

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;
use Illuminate\Http\UploadedFile;
use Exception;
use ZipArchive;
use App\Support\SafeZip;

class ThemeService
{
    private const SYSTEM_THEME_DIR = 'theme/';
    private const USER_THEME_DIR = '/storage/theme/';
    private const CONFIG_FILE = 'config.json';
    private const SETTING_PREFIX = 'theme_';
    private const SYSTEM_THEMES = ['Xboard', 'v2board'];

    public function __construct()
    {
        $this->registerThemeViewPaths();
    }

    /**
     * Register theme view paths
     */
    private function registerThemeViewPaths(): void
    {
        $systemPath = base_path(self::SYSTEM_THEME_DIR);
        if (File::exists($systemPath)) {
            View::addNamespace('theme', $systemPath);
        }

        $userPath = base_path(self::USER_THEME_DIR);
        if (File::exists($userPath)) {
            View::prependNamespace('theme', $userPath);
        }
    }

    /**
     * Get theme view path
     */
    public function getThemeViewPath(string $theme): ?string
    {
        $themePath = $this->getThemePath($theme);
        if (!$themePath) {
            return null;
        }
        $view = $themePath . '/dashboard.blade.php';
        return File::isFile($view) && !is_link($view) ? $view : null;
    }

    /**
     * Get all available themes
     */
    public function getList(): array
    {
        $themes = [];

        // 获取系统主题
        $systemPath = base_path(self::SYSTEM_THEME_DIR);
        if (File::exists($systemPath)) {
            $themes = $this->getThemesFromPath($systemPath, false);
        }

        // 获取用户主题
        $userPath = base_path(self::USER_THEME_DIR);
        if (File::exists($userPath)) {
            $themes = array_merge($themes, $this->getThemesFromPath($userPath, true));
        }

        return $themes;
    }

    /**
     * Get themes from specified path
     */
    private function getThemesFromPath(string $path, bool $canDelete): array
    {
        return collect(File::directories($path))
            ->mapWithKeys(function ($dir) use ($canDelete) {
                $name = basename($dir);
                if (
                    !File::exists($dir . '/' . self::CONFIG_FILE) ||
                    !File::exists($dir . '/dashboard.blade.php')
                ) {
                    return [];
                }
                $config = $this->readConfigFile($name);
                if (!$config) {
                    return [];
                }

                $config['can_delete'] = $canDelete && $name !== admin_setting('current_theme');
                $config['is_system'] = !$canDelete;
                return [$name => $config];
            })->toArray();
    }

    /**
     * Upload new theme
     */
    public function upload(UploadedFile $file): bool
    {
        $zip = new ZipArchive;
        $tmpPath = storage_path('tmp/theme-' . bin2hex(random_bytes(16)));
        $opened = false;

        try {
            if ($zip->open($file->path()) !== true) {
                throw new Exception('Invalid theme package');
            }

            $opened = true;
            $configEntry = collect(SafeZip::extract($zip, $tmpPath))
                ->first(fn (string $name) => basename($name) === self::CONFIG_FILE);
            if (!$configEntry) {
                throw new Exception('Theme config file not found');
            }

            $relative = dirname($configEntry);
            $sourcePath = $relative === '.' ? $tmpPath : $tmpPath . '/' . $relative;
            $configFile = $sourcePath . '/' . self::CONFIG_FILE;

            if (!File::exists($configFile)) {
                throw new Exception('Theme config file not found');
            }

            $config = json_decode(File::get($configFile), true);
            if (!is_string($config['name'] ?? null) || !preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}\z/', $config['name'])) {
                throw new Exception('Theme name is invalid');
            }

            if (in_array($config['name'], self::SYSTEM_THEMES)) {
                throw new Exception('Cannot upload theme with same name as system theme');
            }

            if (!File::exists($sourcePath . '/dashboard.blade.php')) {
                throw new Exception('Missing required theme file: dashboard.blade.php');
            }

            $userThemePath = base_path(self::USER_THEME_DIR);
            if (!File::exists($userThemePath)) {
                File::makeDirectory($userThemePath, 0755, true);
            }

            $targetPath = $userThemePath . $config['name'];
            if (File::exists($targetPath)) {
                $oldConfigFile = $targetPath . '/config.json';
                if (!File::exists($oldConfigFile)) {
                    throw new Exception('Existing theme missing config file');
                }
                $oldConfig = json_decode(File::get($oldConfigFile), true);
                $oldVersion = $oldConfig['version'] ?? '0.0.0';
                $newVersion = $config['version'] ?? '0.0.0';
                if (version_compare($newVersion, $oldVersion, '>')) {
                    $this->cleanupThemeFiles($config['name']);
                    File::deleteDirectory($targetPath);
                    File::copyDirectory($sourcePath, $targetPath);
                    // 更新主题时保留用户配置
                    $this->initConfig($config['name'], true);
                    return true;
                } else {
                    throw new Exception('Theme exists and not a newer version');
                }
            }

            File::copyDirectory($sourcePath, $targetPath);
            $this->initConfig($config['name']);

            return true;

        } finally {
            if ($opened) {
                $zip->close();
            }
            if (File::exists($tmpPath)) {
                File::deleteDirectory($tmpPath);
            }
        }
    }

    /**
     * Switch theme
     */
    public function switch(string|null $theme): bool
    {
        if ($theme === null) {
            return true;
        }

        $currentTheme = admin_setting('current_theme');

        try {
            $themePath = $this->getThemePath($theme);
            if (!$themePath) {
                throw new Exception('Theme not found');
            }

            if (!File::exists($this->getThemeViewPath($theme))) {
                throw new Exception('Theme view file not found');
            }

            $this->publishAssets($theme);
            admin_setting(['current_theme' => $theme]);

            if ($currentTheme && $currentTheme !== $theme) {
                $this->cleanupThemeFiles($currentTheme);
            }
            return true;

        } catch (Exception $e) {
            Log::error('Theme switch failed', ['theme' => $theme, 'error' => $e->getMessage()]);
            throw $e;
        }
    }

    /**
     * Delete theme
     */
    public function delete(string $theme): bool
    {
        if (!$this->validThemeName($theme)) {
            throw new Exception('Invalid theme name');
        }

        try {
            if (in_array($theme, self::SYSTEM_THEMES)) {
                throw new Exception('System theme cannot be deleted');
            }

            if ($theme === admin_setting('current_theme')) {
                throw new Exception('Current theme cannot be deleted');
            }

            $themePath = base_path(self::USER_THEME_DIR . $theme);
            if (!File::exists($themePath)) {
                throw new Exception('Theme not found');
            }

            $this->cleanupThemeFiles($theme);
            File::deleteDirectory($themePath);
            admin_setting([self::SETTING_PREFIX . $theme => null]);
            return true;

        } catch (Exception $e) {
            Log::error('Theme deletion failed', ['theme' => $theme, 'error' => $e->getMessage()]);
            throw $e;
        }
    }

    /**
     * Check if theme exists
     */
    public function exists(string $theme): bool
    {
        return $this->getThemePath($theme) !== null;
    }

    /**
     * Get theme path
     */
    public function getThemePath(string $theme): ?string
    {
        if (!$this->validThemeName($theme)) {
            return null;
        }

        $systemPath = base_path(self::SYSTEM_THEME_DIR . $theme);
        if (File::isDirectory($systemPath) && !is_link($systemPath)) {
            return $systemPath;
        }

        $userPath = base_path(self::USER_THEME_DIR . $theme);
        if (File::isDirectory($userPath) && !is_link($userPath)) {
            return $userPath;
        }

        return null;
    }

    private function validThemeName(string $theme): bool
    {
        return preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}\z/', $theme) === 1;
    }

    /**
     * Get theme config
     */
    public function getConfig(string $theme): ?array
    {
        $config = admin_setting(self::SETTING_PREFIX . $theme);
        if ($config === null) {
            $this->initConfig($theme);
            $config = admin_setting(self::SETTING_PREFIX . $theme);
        }
        return $config === null ? null : array_diff_key($config, ['custom_html' => true]);
    }

    /**
     * Update theme config
     */
    public function updateConfig(string $theme, array $config): bool
    {
        try {
            if (!$this->getThemePath($theme)) {
                throw new Exception('Theme not found');
            }

            $schema = $this->readConfigFile($theme);
            if (!$schema) {
                throw new Exception('Invalid theme config file');
            }

            $validFields = collect($schema['configs'] ?? [])->pluck('field_name')->toArray();
            $validConfig = collect($config)
                ->only($validFields)
                ->toArray();

            // Keep existing values in storage while removing browser-managed script content.
            unset($validConfig['custom_html']);
            $currentConfig = admin_setting(self::SETTING_PREFIX . $theme) ?? [];
            $newConfig = array_merge($currentConfig, $validConfig);

            admin_setting([self::SETTING_PREFIX . $theme => $newConfig]);
            return true;

        } catch (Exception $e) {
            Log::error('Config update failed', ['theme' => $theme, 'error' => $e->getMessage()]);
            throw $e;
        }
    }

    /**
     * Read theme config file
     */
    private function readConfigFile(string $theme): ?array
    {
        $themePath = $this->getThemePath($theme);
        if (!$themePath) {
            return null;
        }

        $file = $themePath . '/' . self::CONFIG_FILE;
        return File::exists($file) ? json_decode(File::get($file), true) : null;
    }

    public function ensurePublishedAssets(string $theme): void
    {
        $this->publishAssets($theme, onlyIfMissing: true);
    }

    private function publishAssets(string $theme, bool $onlyIfMissing = false): void
    {
        $themePath = $this->getThemePath($theme);
        if ($themePath === null) {
            throw new Exception('Theme not found');
        }

        $root = public_path('theme');
        if (is_link($root)) {
            throw new Exception('Theme publication directory may not be a symlink');
        }
        $target = $root . '/' . $theme;
        if ($onlyIfMissing && is_file($target . '/.vasmax-assets') && !is_link($target)) {
            return;
        }

        Cache::lock('vasmax:publish-theme:' . $theme, 60)->block(5, function () use ($root, $target, $themePath, $onlyIfMissing): void {
            if ($onlyIfMissing && is_file($target . '/.vasmax-assets') && !is_link($target)) {
                return;
            }
            if (is_link($target) || (file_exists($target) && !is_dir($target))) {
                throw new Exception('Invalid public theme destination');
            }
            $assets = $themePath . '/assets';
            if (is_link($assets)) {
                throw new Exception('Theme assets may not be symlinks');
            }

            $staging = $root . '/.vasmax-stage-' . bin2hex(random_bytes(12));
            $previous = $root . '/.vasmax-old-' . bin2hex(random_bytes(12));
            File::ensureDirectoryExists($staging . '/assets', 0755, true);
            try {
                if (is_dir($assets)) {
                    foreach (File::allFiles($assets) as $file) {
                        if (!$file->isFile() || $file->isLink()
                            || !preg_match('/\.(?:js|mjs|css|json|woff2?|ttf|otf|eot|svg|png|jpe?g|gif|webp|avif|ico)(?:\.(?:gz|br))?$/i', $file->getFilename())) {
                            continue;
                        }
                        $output = $staging . '/assets/' . $file->getRelativePathname();
                        File::ensureDirectoryExists(dirname($output), 0755, true);
                        if (!File::copy($file->getPathname(), $output)) {
                            throw new Exception('Could not copy public theme asset');
                        }
                    }
                }
                if (File::put($staging . '/.vasmax-assets', "1\n") === false) {
                    throw new Exception('Could not mark published theme assets');
                }
                if (is_dir($target) && !File::move($target, $previous)) {
                    throw new Exception('Could not move previous public theme assets');
                }
                if (!File::move($staging, $target)) {
                    if (is_dir($previous)) {
                        File::move($previous, $target);
                    }
                    throw new Exception('Could not publish theme assets');
                }
                if (is_dir($previous)) {
                    File::deleteDirectory($previous);
                }
            } finally {
                if (is_dir($staging)) {
                    File::deleteDirectory($staging);
                }
            }
        });
    }

    /**
     * Clean up theme files including public directory
     */
    public function cleanupThemeFiles(string $theme): void
    {
        if (!$this->validThemeName($theme) || is_link(public_path('theme'))) {
            return;
        }
        try {
            $publicThemePath = public_path('theme/' . $theme);
            if (File::isDirectory($publicThemePath) && !is_link($publicThemePath)) {
                File::deleteDirectory($publicThemePath);
                Log::info('Cleaned up public theme files', ['theme' => $theme, 'path' => $publicThemePath]);
            }

            $cacheKey = "theme_{$theme}_assets";
            if (cache()->has($cacheKey)) {
                cache()->forget($cacheKey);
                Log::info('Cleaned up theme cache', ['theme' => $theme, 'cache_key' => $cacheKey]);
            }

        } catch (Exception $e) {
            Log::warning('Failed to cleanup theme files', [
                'theme' => $theme,
                'error' => $e->getMessage()
            ]);
        }
    }

    /**
     * Force refresh current theme public files
     */
    public function refreshCurrentTheme(): bool
    {
        try {
            $currentTheme = admin_setting('current_theme');
            if (!$currentTheme) {
                return false;
            }

            $this->publishAssets($currentTheme);

            Log::info('Refreshed current theme files', ['theme' => $currentTheme]);
            return true;

        } catch (Exception $e) {
            Log::error('Failed to refresh current theme', [
                'theme' => $currentTheme,
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Initialize theme config
     * 
     * @param string $theme 主题名称
     * @param bool $preserveExisting 是否保留现有配置（更新主题时使用）
     */
    private function initConfig(string $theme, bool $preserveExisting = false): void
    {
        $config = $this->readConfigFile($theme);
        if (!$config) {
            return;
        }

        $defaults = collect($config['configs'] ?? [])
            ->mapWithKeys(fn($col) => [$col['field_name'] => $col['default_value'] ?? ''])
            ->toArray();

        if ($preserveExisting) {
            $existingConfig = admin_setting(self::SETTING_PREFIX . $theme) ?? [];
            $mergedConfig = array_merge($defaults, $existingConfig);
            admin_setting([self::SETTING_PREFIX . $theme => $mergedConfig]);
        } else {
            admin_setting([self::SETTING_PREFIX . $theme => $defaults]);
        }
    }
}
