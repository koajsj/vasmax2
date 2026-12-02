<?php

namespace App\Support;

use RuntimeException;
use ZipArchive;

final class SafeZip
{
    private const MAX_ENTRIES = 10000;
    private const MAX_EXPANDED_BYTES = 256 * 1024 * 1024;

    /** @return list<string> Validated relative archive entry names. */
    public static function extract(ZipArchive $zip, string $directory): array
    {
        if ($zip->numFiles < 1 || $zip->numFiles > self::MAX_ENTRIES) {
            throw new RuntimeException('The archive contains an invalid number of files.');
        }

        $names = [];
        $size = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = $zip->statIndex($index);
            $name = $entry['name'] ?? '';
            $normalized = rtrim($name, '/');
            $parts = explode('/', $normalized);
            $unixType = $zip->getExternalAttributesIndex($index, $system, $attributes)
                && $system === ZipArchive::OPSYS_UNIX ? ($attributes >> 16) & 0xF000 : 0;
            if (!$entry || $normalized === '' || strlen($normalized) > 1024
                || preg_match('/[\x00-\x1f\x7f:\\\\]/', $name)
                || array_intersect($parts, ['', '.', '..'])
                || isset($names[$normalized])
                || !in_array($unixType, [0, 0x4000, 0x8000], true)) {
                throw new RuntimeException('The archive contains an unsupported entry.');
            }

            $size += $entry['size'];
            if ($size > self::MAX_EXPANDED_BYTES) {
                throw new RuntimeException('The expanded archive exceeds the size limit.');
            }
            $names[$normalized] = $name;
        }

        if (!mkdir($directory, 0700, true) || !$zip->extractTo($directory)) {
            throw new RuntimeException('The archive could not be extracted.');
        }

        return array_values($names);
    }
}
