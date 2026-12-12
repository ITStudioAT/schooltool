<?php

namespace Tests\Support;

use OpenSSLAsymmetricKey;
use RuntimeException;

final class WindowsExplorerTestKey
{
    public static function generate(): OpenSSLAsymmetricKey
    {
        $config = tmpfile();
        if ($config === false) {
            throw new RuntimeException('Unable to prepare a temporary OpenSSL test configuration.');
        }

        try {
            fwrite($config, "[req]\ndistinguished_name=dn\n[dn]\n");
            $key = openssl_pkey_new([
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
                'private_key_bits' => 2048,
                'config' => stream_get_meta_data($config)['uri'],
            ]);
            if ($key === false) {
                throw new RuntimeException('Unable to generate a synthetic Windows Explorer test key.');
            }

            return $key;
        } finally {
            fclose($config);
        }
    }

    /** @param array<string, mixed>|null $payload */
    public static function requestHeaders(OpenSSLAsymmetricKey $key, string $token, string $endpoint, ?array $payload = null): array
    {
        $time = (string) now()->timestamp;
        $nonce = bin2hex(random_bytes(16));
        $body = $payload === null ? '' : json_encode($payload, JSON_THROW_ON_ERROR);
        $message = implode("\n", ['schooltool-explorer-request-v1', $payload === null ? 'GET' : 'POST', 'windows-explorer.'.$endpoint,
            hash('sha256', $token), hash('sha256', $body), $time, $nonce]);
        expect(openssl_sign($message, $signature, $key, OPENSSL_ALGO_SHA256))->toBeTrue();

        return ['Authorization' => 'Bearer '.$token, 'X-Schooltool-Device-Time' => $time,
            'X-Schooltool-Device-Nonce' => $nonce, 'X-Schooltool-Device-Signature' => base64_encode($signature)];
    }
}
