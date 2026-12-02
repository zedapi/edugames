<?php

namespace App\Services\Notifications;

use Base64Url\Base64Url;
use Jose\Component\Core\JWK;
use Jose\Component\Core\Util\ECKey;
use Minishlink\WebPush\Encryption as VendorEncryption;
use Minishlink\WebPush\Utils;

class WebPushEncryption
{
    /**
     * @throws \ErrorException
     */
    public static function encrypt(string $payload, string $userPublicKey, string $userAuthToken, string $contentEncoding): array
    {
        return self::deterministicEncrypt(
            $payload,
            $userPublicKey,
            $userAuthToken,
            $contentEncoding,
            self::createLocalKeyObject(),
            random_bytes(16),
        );
    }

    public static function getContentCodingHeader(string $salt, string $localPublicKey, string $contentEncoding): string
    {
        return VendorEncryption::getContentCodingHeader($salt, $localPublicKey, $contentEncoding);
    }

    /**
     * @throws \RuntimeException
     */
    public static function deterministicEncrypt(
        string $payload,
        string $userPublicKey,
        string $userAuthToken,
        string $contentEncoding,
        array $localKeyObject,
        string $salt,
    ): array {
        $userPublicKey = Base64Url::decode($userPublicKey);
        $userAuthToken = Base64Url::decode($userAuthToken);

        /** @var JWK $localJwk */
        $localJwk = current($localKeyObject);
        $localPublicKey = hex2bin(Utils::serializePublicKeyFromJWK($localJwk));

        if (! $localPublicKey) {
            throw new \RuntimeException('Failed to convert local public key from hexadecimal to binary.');
        }

        [$userPublicKeyObjectX, $userPublicKeyObjectY] = Utils::unserializePublicKey($userPublicKey);
        $userJwk = new JWK([
            'kty' => 'EC',
            'crv' => 'P-256',
            'x' => Base64Url::encode($userPublicKeyObjectX),
            'y' => Base64Url::encode($userPublicKeyObjectY),
        ]);

        $sharedSecret = self::calculateAgreementKey($localJwk, $userJwk);
        $sharedSecret = str_pad($sharedSecret, 32, chr(0), STR_PAD_LEFT);

        $ikm = self::getIkm($userAuthToken, $userPublicKey, $localPublicKey, $sharedSecret, $contentEncoding);
        $context = self::createContext($userPublicKey, $localPublicKey, $contentEncoding);

        $contentEncryptionKey = self::hkdf(
            $salt,
            $ikm,
            self::createInfo($contentEncoding, $context, $contentEncoding),
            16,
        );

        $nonce = self::hkdf(
            $salt,
            $ikm,
            self::createInfo('nonce', $context, $contentEncoding),
            12,
        );

        $tag = '';
        $encryptedText = openssl_encrypt($payload, 'aes-128-gcm', $contentEncryptionKey, OPENSSL_RAW_DATA, $nonce, $tag);

        return [
            'localPublicKey' => $localPublicKey,
            'salt' => $salt,
            'cipherText' => $encryptedText.$tag,
        ];
    }

    private static function createLocalKeyObject(): array
    {
        $keyResource = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);

        if ($keyResource) {
            $details = openssl_pkey_get_details($keyResource);

            if ($details) {
                return [
                    new JWK([
                        'kty' => 'EC',
                        'crv' => 'P-256',
                        'x' => Base64Url::encode(self::addNullPadding($details['ec']['x'])),
                        'y' => Base64Url::encode(self::addNullPadding($details['ec']['y'])),
                        'd' => Base64Url::encode(self::addNullPadding($details['ec']['d'])),
                    ]),
                ];
            }
        }

        return [
            new JWK(app(P256KeyMaterialGenerator::class)->generateJwk()),
        ];
    }

    private static function hkdf(string $salt, string $ikm, string $info, int $length): string
    {
        $prk = hash_hmac('sha256', $ikm, $salt, true);

        return mb_substr(hash_hmac('sha256', $info.chr(1), $prk, true), 0, $length, '8bit');
    }

    /**
     * @throws \ErrorException
     */
    private static function createContext(string $clientPublicKey, string $serverPublicKey, string $contentEncoding): ?string
    {
        if ($contentEncoding === 'aes128gcm') {
            return null;
        }

        if (Utils::safeStrlen($clientPublicKey) !== 65) {
            throw new \ErrorException('Invalid client public key length');
        }

        if (Utils::safeStrlen($serverPublicKey) !== 65) {
            throw new \ErrorException('Invalid server public key length');
        }

        $len = chr(0).'A';

        return chr(0).$len.$clientPublicKey.$len.$serverPublicKey;
    }

    /**
     * @throws \ErrorException
     */
    private static function createInfo(string $type, ?string $context, string $contentEncoding): string
    {
        if ($contentEncoding === 'aesgcm') {
            if (! $context) {
                throw new \ErrorException('Context must exist');
            }

            if (Utils::safeStrlen($context) !== 135) {
                throw new \ErrorException('Context argument has invalid size');
            }

            return 'Content-Encoding: '.$type.chr(0).'P-256'.$context;
        }

        if ($contentEncoding === 'aes128gcm') {
            return 'Content-Encoding: '.$type.chr(0);
        }

        throw new \ErrorException('This content encoding is not supported.');
    }

    /**
     * @throws \ValueError
     */
    private static function getIkm(
        string $userAuthToken,
        string $userPublicKey,
        string $localPublicKey,
        string $sharedSecret,
        string $contentEncoding,
    ): string {
        if (empty($userAuthToken)) {
            return $sharedSecret;
        }

        $info = match ($contentEncoding) {
            'aesgcm' => 'Content-Encoding: auth'.chr(0),
            'aes128gcm' => 'WebPush: info'.chr(0).$userPublicKey.$localPublicKey,
            default => throw new \ValueError('This content encoding is not supported.'),
        };

        return self::hkdf($userAuthToken, $sharedSecret, $info, 32);
    }

    private static function calculateAgreementKey(JWK $privateKey, JWK $publicKey): string
    {
        $publicPem = ECKey::convertPublicKeyToPEM($publicKey);
        $privatePem = ECKey::convertPrivateKeyToPEM($privateKey);

        $result = openssl_pkey_derive($publicPem, $privatePem, 256);

        if ($result === false) {
            throw new \RuntimeException('Unable to compute the agreement key.');
        }

        return $result;
    }

    private static function addNullPadding(string $data): string
    {
        return str_pad($data, 32, chr(0), STR_PAD_LEFT);
    }
}
