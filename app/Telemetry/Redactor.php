<?php

namespace App\Telemetry;

use Stringable;

/**
 * Removes secrets and personal data from telemetry, before it leaves the app.
 */
final readonly class Redactor
{
    private const string REPLACEMENT = '[redacted]';

    /** Attributes that are never useful enough to send. "key" is that of a cache event, and can hold an IP address. */
    private const array DROPPED = ['url.query', 'client.address', 'client.port', 'network.peer.address', 'network.peer.port', 'key'];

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
        // Where a stack trace begins, in the formats of PHP and OpenTelemetry. Values can have lines that look similar.
        $end = '(?=\n#0 |\n\s+at (?:\{main\}|\S*\([^\s()]+:\d+\))|\nCaused by: |\z)';
        $secret = self::SECRET_NAMES;

        $rules = [
            // What PostgreSQL and Laravel add to a database error: the row, the parameters and the query with its values.
            "/(?:(?:DETAIL|CONTEXT|LINE \d+):|\(Connection: ).*?{$end}/s" => self::REPLACEMENT,
            '/(invalid input \w+(?: \w+)*: |\bout of range: |\bvalue )"[^"]*"/' => '$1'.self::REPLACEMENT,
            '/\b(Bearer|Basic)\s+[\w.~+\/=-]+/i' => self::REPLACEMENT,
            '/\beyJ[\w-]+\.[\w-]+(?:\.[\w-]*)?/' => self::REPLACEMENT,
            '/\b((?:set-)?cookie:\s*)[^\r\n]+/i' => '$1'.self::REPLACEMENT,
            // JSON, then forms and headers. A double colon is PHP code.
            "/(\"{$secret}\"\s*:\s*)\"(?:[^\"\\\\]|\\\\.)*\"/i" => '$1"'.self::REPLACEMENT.'"',
            "/(\"{$secret}\"\s*:\s*)[^\s\"\[{,}]+/i" => '$1'.self::REPLACEMENT,
            "/\b((?:{$secret}|code|code_verifier)=|{$secret}:(?!:)\s*)(?:\"[^\"]*\"|'[^']*'|[^&\s\"',;}]+)/i" => '$1'.self::REPLACEMENT,
            '/(\b[a-z][\w+.-]*:\/\/[^\s:@\/]*:)[^\s@\/]+@/i' => '$1'.self::REPLACEMENT.'@',
            '/(\/[^\s?"\']*\?)[^\s"\']+/' => '$1'.self::REPLACEMENT,
            '/(\/reset-password\/)[^\s\/?"\']+/' => '$1'.self::REPLACEMENT,
            // Hashes and random tokens. Ids of traces have 32 digits, and those of tenants have dashes.
            '/\b[0-9a-f]{40,}\b/i' => self::REPLACEMENT,
            // Email addresses, also in URLs.
            '/(?<![\p{L}\p{M}\p{N}_.+\'%-])[\p{L}\p{M}\p{N}_.+\'%-]+(?:@|%40)[\p{L}\p{M}\p{N}_-]+(?:\.[\p{L}\p{M}\p{N}_-]+)+/u' => self::REPLACEMENT,
            // IP addresses. Without "::", only eight groups are certain not to be a time.
            '/(?<![\w.])\d{1,3}(?:\.\d{1,3}){3}(?![\w.]*\d)/' => self::REPLACEMENT,
            '/(?<![\w:])(?:[0-9a-f]{1,4}:){7}[0-9a-f]{1,4}(?![\w:])/i' => self::REPLACEMENT,
            '/(?<![\w:])(?=[a-f:]*\d)(?:[0-9a-f]{1,4}(?::[0-9a-f]{1,4})*)?::(?:[0-9a-f]{1,4}(?::[0-9a-f]{1,4})*)?(?![\w:])/i' => self::REPLACEMENT,
        ];

        // Text that is too long to check, or is not valid UTF-8, is not sent.
        return preg_replace(array_keys($rules), array_values($rules), $text) ?? self::REPLACEMENT;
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
