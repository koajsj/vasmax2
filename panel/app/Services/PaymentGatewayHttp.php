<?php

namespace App\Services;

use App\Exceptions\ApiException;

final class PaymentGatewayHttp
{
    public static function request(string $url, #[\SensitiveParameter] array $headers, #[\SensitiveParameter] ?string $data = null): array
    {
        $target = parse_url($url);
        if (preg_match('/[\x00-\x20\x7f]/', $url) || str_contains($url, chr(92))
            || !$target || strtolower($target['scheme'] ?? '') !== 'https' || empty($target['host'])
            || isset($target['user']) || isset($target['pass']) || isset($target['fragment'])) {
            throw new ApiException('Payment gateway requires a valid HTTPS URL', 503);
        }
        $host = strtolower(trim($target['host'], '[]'));
        $port = $target['port'] ?? 443;
        $literal = filter_var($host, FILTER_VALIDATE_IP);
        $addresses = $literal ? [$host] : self::resolve($host);
        foreach ($addresses as $address) {
            $packed = inet_pton($address);
            if (!$packed || (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff")
                || !filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
                throw new ApiException('Payment gateway is outside the permitted address range', 503);
            }
        }

        foreach ($headers as $header) {
            if (preg_match('/[\r\n\x00]/', $header)) {
                throw new ApiException('Payment gateway credentials are invalid', 503);
            }
        }
        $curl = curl_init($url);
        if (!$curl) {
            throw new ApiException('Payment gateway transport is unavailable', 503);
        }
        $body = '';
        try {
            $options = [
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_PROXY => '',
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $part) use (&$body): int {
                    if (strlen($body) + strlen($part) > 524288) {
                        return 0;
                    }
                    $body .= $part;
                    return strlen($part);
                },
            ];
            if (!$literal) {
                $resolved = array_map(fn (string $ip): string => str_contains($ip, ':') ? '[' . $ip . ']' : $ip, $addresses);
                $options[CURLOPT_RESOLVE] = [$host . ':' . $port . ':' . implode(',', $resolved)];
            }
            if ($data !== null) {
                $options[CURLOPT_POST] = true;
                $options[CURLOPT_POSTFIELDS] = $data;
            }
            if (!curl_setopt_array($curl, $options)) {
                throw new ApiException('Payment gateway transport is unavailable', 503);
            }
            $ok = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($ok !== true || $status < 200 || $status >= 300) {
                throw new ApiException('Payment gateway request failed', 503);
            }
            $result = json_decode($body, true);
            if (!is_array($result)) {
                throw new ApiException('Payment gateway response was invalid', 503);
            }
            return $result;
        } finally {
            curl_close($curl);
        }
    }

    private static function resolve(string $host): array
    {
        if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || !str_contains($host, '.')) {
            throw new ApiException('Payment gateway hostname is invalid', 503);
        }
        $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
        $addresses = [];
        foreach ($records as $record) {
            if ($ip = $record['ip'] ?? $record['ipv6'] ?? null) {
                $addresses[] = $ip;
            }
        }
        if (!$addresses) {
            throw new ApiException('Payment gateway could not be resolved', 503);
        }
        return array_unique($addresses);
    }
}
