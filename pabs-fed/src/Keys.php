<?php

namespace Fed;

/**
 * The account's RSA key pair. Other servers check every activity against it, so it is made once and kept:
 * losing it (as happened with the old Mastodon) means losing the followers too. Back up the data volume.
 */
class Keys
{
    public static function privatePem(?Store $store = null): string
    {
        $store ??= Store::open();
        $pem = $store->get('private_key');
        if ($pem !== null) {
            return $pem;
        }
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($key === false || !openssl_pkey_export($key, $pem)) {
            throw new \RuntimeException('Could not generate the account key');
        }
        $store->setOnce('created_at', gmdate('Y-m-d\TH:i:s\Z'));
        return $store->setOnce('private_key', $pem);
    }

    public static function publicPem(?Store $store = null): string
    {
        $store ??= Store::open();
        $cached = $store->get('public_key');
        if ($cached !== null) {
            return $cached;
        }
        $details = openssl_pkey_get_details(openssl_pkey_get_private(self::privatePem($store)));
        return $store->setOnce('public_key', $details['key']);
    }

    /** SHA-256 of the public key, for checking at a glance that the key has not changed. */
    public static function fingerprint(?Store $store = null): string
    {
        $der = base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', self::publicPem($store)));
        return implode(':', str_split(strtoupper(hash('sha256', $der)), 2));
    }
}
