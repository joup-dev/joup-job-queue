<?php

/**
 * Joup Queue
 *
 * Generate isolated test signatures without the publisher's private key or persistent files.
 *
 * File: license.php
 * Copyright John Upchurch
 * Licensed under MIT. Retain copyright and license notices.
 *
 * @license MIT See LICENSE.
 */
declare(strict_types=1);

use JOUP\Queue\Server\Application\JobQueueLicense;
use JOUP\Queue\Server\Application\Licensing\JobQueueLicenseVerifier;
use JOUP\Queue\Server\Infrastructure\Persistence\Options\Options;

/**
 * Hold only test license options; never replace the queue settings Options factory.
 */
final class ClientTestLicenseOptions extends Options {
    public int $reads = 0;

    /**
     * @param mixed $key Fixture license text, including deliberately malformed values.
     */
    public function __construct(public mixed $key = '') {
    }

    /** @inheritDoc */
    public function get(string $name, mixed $default = null): mixed {
        if ($name !== JobQueueLicense::OPTION) {
            throw new LogicException('Unexpected license option name.');
        }
        $this->reads++;
        return $this->key;
    }

    /** @inheritDoc */
    public function set(string $name, mixed $value): bool {
        $this->key = $value;
        return true;
    }

    /** @inheritDoc */
    public function delete(string $name): bool {
        $this->key = '';
        return true;
    }
}

/**
 * Build authentic fixture licenses signed by a separate ephemeral test authority.
 */
final class ClientTestLicense {
    private static ?OpenSSLAsymmetricKey $key = null;

    /**
     * @return OpenSSLAsymmetricKey Test-only signing key retained in this process.
     */
    public static function key(): OpenSSLAsymmetricKey {
        return self::$key ??= openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    }

    /**
     * @return JobQueueLicenseVerifier Verifier trusting only the ephemeral test authority.
     */
    public static function verifier(): JobQueueLicenseVerifier {
        return new JobQueueLicenseVerifier(openssl_pkey_get_details(self::key())['key']);
    }

    /**
     * @param array<string,mixed> $claims Claims replacing authentic defaults to test validation.
     * @return string Fixture token signed exactly as the production issuer signs it.
     */
    public static function token(array $claims = []): string {
        return self::sign(json_encode(array_replace(['product' => 'joup-queue', 'edition' => 'pro',
            'license_id' => 'fixture-license', 'customer' => 'Fixture Customer', 'expires' => '20991231'], $claims), JSON_THROW_ON_ERROR));
    }

    /**
     * @param string $payload Raw JSON or deliberately malformed signed payload.
     * @return string Authentic test signature over the fixed format prefix and encoded payload.
     */
    public static function sign(string $payload): string {
        $message = 'JQ1.' . rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
        openssl_sign($message, $signature, self::key(), OPENSSL_ALGO_SHA256);
        return $message . '.' . rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    }

    /**
     * @param mixed $token License text, or null for a valid Pro fixture.
     * @return JobQueueLicense Isolated Options-backed service suitable for explicit test configuration.
     */
    public static function service(mixed $token = null): JobQueueLicense {
        return new JobQueueLicense(new ClientTestLicenseOptions($token ?? self::token()), self::verifier());
    }
}
