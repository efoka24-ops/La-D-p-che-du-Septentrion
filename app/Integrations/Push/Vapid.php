<?php

declare(strict_types=1);

namespace App\Integrations\Push;

/**
 * Clés VAPID (RFC 8292) et jeton ES256 signé avec OpenSSL. La clé publique est le point P-256
 * non compressé (65 octets) en base64url ; la clé privée est le PEM PKCS#8 encodé en base64 (une ligne).
 */
final class Vapid
{
    /** @return array{public: string, private: string} */
    public static function generate(): array
    {
        $options = ['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC];
        $key = @openssl_pkey_new($options);
        if ($key === false) {
            // PHP pour Windows : openssl.cnf est livré à côté de php.exe
            $cnf = dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf';
            $key = is_file($cnf) ? openssl_pkey_new($options + ['config' => $cnf]) : false;
            if ($key === false) {
                throw new \RuntimeException('OpenSSL ne sait pas créer de clé P-256 ici.');
            }
            openssl_pkey_export($key, $pem, null, ['config' => $cnf]);
        } else {
            openssl_pkey_export($key, $pem);
        }
        $details = openssl_pkey_get_details($key);

        return [
            'public' => self::b64url("\x04" . str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT)),
            'private' => base64_encode($pem),
        ];
    }

    public function __construct(private string $publicKey, private string $privateKey, private string $subject)
    {
    }

    public function configured(): bool
    {
        return $this->publicKey !== '' && $this->privateKey !== '';
    }

    public function publicKey(): string
    {
        return $this->publicKey;
    }

    /** En-tête Authorization pour un point d'accès donné. */
    public function authorization(string $endpoint, int $now): string
    {
        $parts = parse_url($endpoint);
        $audience = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $header = self::b64url((string) json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = self::b64url((string) json_encode(['aud' => $audience, 'exp' => $now + 12 * 3600, 'sub' => $this->subject], JSON_UNESCAPED_SLASHES));
        $key = openssl_pkey_get_private((string) base64_decode($this->privateKey, true));
        if ($key === false || !openssl_sign("$header.$claims", $der, $key, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Clé VAPID privée illisible.');
        }

        return 'vapid t=' . "$header.$claims." . self::b64url(self::derToRaw($der)) . ', k=' . $this->publicKey;
    }

    /** Signature ECDSA DER (SEQUENCE de deux INTEGER) vers r||s de 64 octets, comme l'exige JWS. */
    public static function derToRaw(string $der): string
    {
        $offset = 2;
        if (ord($der[1]) & 0x80) {
            $offset += ord($der[1]) & 0x7F;
        }
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            $length = ord($der[$offset + 1]);
            $int = substr($der, $offset + 2, $length);
            $out .= str_pad(ltrim($int, "\0"), 32, "\0", STR_PAD_LEFT);
            $offset += 2 + $length;
        }

        return $out;
    }

    public static function b64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
