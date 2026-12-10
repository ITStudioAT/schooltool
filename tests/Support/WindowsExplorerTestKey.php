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
}
