<?php

namespace App\Services\VasmaX;

use Symfony\Component\HttpFoundation\StreamedResponse;

final class AuditCsv
{
    /** @param iterable<array> $rows */
    public static function download(string $filename, array $columns, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(static function () use ($columns, $rows): void {
            $output = fopen('php://output', 'wb');
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, $columns, ',', '"', '', "\r\n");
            foreach ($rows as $row) {
                fputcsv($output, array_map(self::cell(...), $row), ',', '"', '', "\r\n");
            }
            fclose($output);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private static function cell(mixed $value): mixed
    {
        // Treat untrusted text as text when opened in a spreadsheet.
        return is_string($value) && preg_match('/\A(?:[\t\r\n]|[\p{Z}\x00-\x20]*[=+@\-＝＋＠－])/u', $value)
            ? "'" . $value : $value;
    }
}
