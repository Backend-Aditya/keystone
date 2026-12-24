<?php

namespace App\Telemetry;

use Stringable;

/**
 * Removes secrets and personal data from telemetry, before it leaves the app.
 */
final readonly class Redactor
{
    private const string REPLACEMENT = '[redacted]';

    /** Attributes that are never useful enough to send. */
    private const array DROPPED = ['url.query', 'client.address', 'client.port', 'network.peer.address', 'network.peer.port'];

    private const string SECRET_NAMES = '[\w.-]*(?:password|passwd|secret|token|authorization|cookie|api[_-]?key|private[_-]?key)[\w.-]*';

    /**
     * @param  iterable<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public function attributes(iterable $attributes): array
    {
        $redacted = [];

        foreach ($attributes as $name => $value) {
            if (! in_array($name, self::DROPPED, true)) {
                $redacted[$name] = $this->value((string) $name, $value);
            }
        }

        // The arguments of a command are keys and values, such as sessions and cached data.
        if (($redacted['db.system.name'] ?? null) === 'redis' && is_string($redacted['db.query.text'] ?? null)) {
            $redacted['db.query.text'] = explode(' ', $redacted['db.query.text'], 2)[0];
        }

        return $redacted;
    }

    public function text(string $text): string
    {
        $end = '(?=\n\s+at |\n#\d|\nCaused by|\z)';

        return preg_replace([
            // What PostgreSQL and Laravel add to a database error: the row, the parameters and the query with its values.
            "/(?:(?:DETAIL|CONTEXT|LINE \d+):|\(Connection: ).*?{$end}/s",
            '/(invalid input \w+(?: \w+)*: )"[^"]*"/',
            '/\b(Bearer|Basic)\s+[\w.~+\/=-]+/i',
            '/\beyJ[\w-]+\.[\w-]+(?:\.[\w-]*)?/',
            '/("'.self::SECRET_NAMES.'"\s*:\s*)"(?:[^"\\\\]|\\\\.)*"/i',
            '/\b('.self::SECRET_NAMES.'=)[^&\s"\']+/i',
            '/(\bhttps?:\/\/[^\s?"\']+\?)[^\s"\']+/i',
            '/(\/reset-password\/)[^\s\/?"\']+/',
            // Hashes and random tokens. Ids of traces have 32 digits, and those of tenants have dashes.
            '/\b[0-9a-f]{40,}\b/i',
            '/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/',
        ], [
            self::REPLACEMENT,
            '$1'.self::REPLACEMENT,
            self::REPLACEMENT,
            self::REPLACEMENT,
            '$1"'.self::REPLACEMENT.'"',
            '$1'.self::REPLACEMENT,
            '$1'.self::REPLACEMENT,
            '$1'.self::REPLACEMENT,
            self::REPLACEMENT,
            self::REPLACEMENT,
        ], $text) ?? self::REPLACEMENT; // Text that is too long to check is not sent.
    }

    private function value(string $name, mixed $value): mixed
    {
        if ($value !== null && preg_match('/^'.self::SECRET_NAMES.'$/i', $name) === 1) {
            return self::REPLACEMENT;
        }

        return match (true) {
            is_string($value), $value instanceof Stringable => $this->text((string) $value),
            is_array($value) => $this->list($value),
            is_object($value) => $value::class,
            default => $value,
        };
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function list(array $values): array
    {
        $redacted = [];

        foreach ($values as $key => $value) {
            $redacted[$key] = $this->value((string) $key, $value);
        }

        return $redacted;
    }
}
