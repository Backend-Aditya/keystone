<?php

namespace App\Database;

/**
 * Hashes a password the way PostgreSQL stores it (RFC 5803), so that the server never sees the password itself.
 */
final class ScramSha256
{
    private const int ITERATIONS = 4096;

    public static function hash(string $password): string
    {
        $salt = random_bytes(16);
        $salted = hash_pbkdf2('sha256', $password, $salt, self::ITERATIONS, binary: true);
        $storedKey = hash('sha256', hash_hmac('sha256', 'Client Key', $salted, true), true);
        $serverKey = hash_hmac('sha256', 'Server Key', $salted, true);

        return sprintf('SCRAM-SHA-256$%d:%s$%s:%s', self::ITERATIONS, base64_encode($salt), base64_encode($storedKey), base64_encode($serverKey));
    }
}
