<?php

final class ElogTranslationHttp
{
    public static function post(string $url, string $request, array $credentials, int $timeout = 60): array
    {
        return self::send('POST', $url, $request, $credentials, $timeout);
    }

    public static function get(string $url, array $credentials, int $timeout = 15): array
    {
        return self::send('GET', $url, null, $credentials, $timeout);
    }

    private static function send(string $method, string $url, ?string $request, array $credentials, int $timeout): array
    {
        $headers = array_merge(['Accept: application/json'], $credentials);
        if ($request !== null) array_unshift($headers, 'Content-Type: application/json');
        $buffer = '';
        $curl = curl_init($url);
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$buffer): int {
                if (strlen($buffer) + strlen($chunk) > 1024 * 1024) return 0;
                $buffer .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($request !== null) $options[CURLOPT_POSTFIELDS] = $request;
        curl_setopt_array($curl, $options);
        $completed = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        if ($completed === false) return ['unknown', null, 'The provider request did not complete. Usage is unconfirmed.'];
        $response = json_decode($buffer, true);
        if ($status < 200 || $status >= 300) {
            return ['failed', $response, "The provider returned HTTP $status."];
        }
        return ['success', $response, ''];
    }
}
