<?php

namespace App\Services;

final class LegacyAdminAssets
{
    private const KNOWN_UNSAFE_ASSETS = [
        'e98cf0d5d490c6e14094a5b32f5501b5b4023c3b59e9cff079b460901801f39e',
        'f04f09a95bfdb04fa5132e336bf87c364d4e360cb95774872ff18eb69e9bcd77',
    ];
    public static function load(): ?array
    {
        $expected = config('vasmax.legacy_admin_manifest_sha256');
        if (!is_string($expected) || !preg_match('/\A[0-9a-f]{64}\z/D', $expected)) {
            return null;
        }

        // Deployments replace assets and restart the PHP workers together.
        static $checked = [];

        return array_key_exists($expected, $checked)
            ? $checked[$expected]
            : ($checked[$expected] = self::verify($expected));
    }

    private static function verify(string $expected): ?array
    {
        $directory = public_path('assets/admin');
        $manifest = $directory . '/vasmax-release.json';
        if (is_link($directory) || is_link($manifest) || !is_file($manifest) || filesize($manifest) > 65536) {
            return null;
        }
        $bytes = file_get_contents($manifest);
        if ($bytes === false || !hash_equals($expected, hash('sha256', $bytes))) {
            return null;
        }
        $release = json_decode($bytes, true, 8);
        if (!is_array($release) || !is_string($release['entry'] ?? null)
            || !is_array($release['files'] ?? null) || !is_array($release['styles'] ?? null)
            || !is_array($release['locales'] ?? null) || !array_is_list($release['styles'])
            || !array_is_list($release['locales'])) {
            return null;
        }
        $extensions = $release['extensions'] ?? [];
        if (!is_array($extensions) || !array_is_list($extensions)) {
            return null;
        }

        $files = $release['files'];
        foreach ($files as $name => $hash) {
            if (!is_string($name) || !preg_match('/\A(?:assets|locales)\/[A-Za-z0-9._-]+\.(?:js|css|woff2?|ttf|png|svg|webp)\z/D', $name)
                || !is_string($hash) || !preg_match('/\A[0-9a-f]{64}\z/D', $hash)
                || in_array($hash, self::KNOWN_UNSAFE_ASSETS, true)) {
                return null;
            }
            $file = $directory . '/' . $name;
            if (is_link($file) || is_link(dirname($file)) || !is_file($file)
                || !hash_equals($hash, hash_file('sha256', $file) ?: '')) {
                return null;
            }
        }
        if (!self::declared($files, $release['entry'], 'assets/', '.js')) {
            return null;
        }
        foreach ($release['styles'] as $style) {
            if (!self::declared($files, $style, 'assets/', '.css')) {
                return null;
            }
        }
        foreach ($release['locales'] as $locale) {
            if (!self::declared($files, $locale, 'locales/', '.js')) {
                return null;
            }
        }
        foreach ($extensions as $extension) {
            if (!self::declared($files, $extension, 'assets/', '.js')) {
                return null;
            }
        }

        return [
            'entry' => $release['entry'],
            'styles' => $release['styles'],
            'locales' => $release['locales'],
            'extensions' => $extensions,
        ];
    }

    private static function declared(array $files, mixed $name, string $prefix, string $suffix): bool
    {
        return is_string($name) && isset($files[$name]) && str_starts_with($name, $prefix)
            && str_ends_with($name, $suffix);
    }
}
