<?php

namespace App\Modules\Notifications\Audit;

use App\Modules\Notifications\Models\AuditEntry;
use RuntimeException;

/**
 * The keyed hash of an entry and the hash before it. Without the key, nobody can recompute the chain after a change.
 */
final class AuditHash
{
    /** Stands in for the hash before the first entry. */
    public const string START = '0000000000000000000000000000000000000000000000000000000000000000';

    public static function of(AuditEntry $entry): string
    {
        // Never change this list or its order: older entries would no longer match.
        $content = json_encode([
            $entry->previous_hash,
            $entry->tenant_id,
            $entry->sequence,
            $entry->event_id,
            $entry->event,
            $entry->actor_type,
            $entry->actor_id,
            $entry->subject_id,
            self::sortKeys($entry->data),
            $entry->occurred_at->utc()->format('Y-m-d\TH:i:s.u\Z'),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return hash_hmac('sha256', $content, self::key());
    }

    /**
     * @throws RuntimeException when no key is set
     */
    public static function key(): string
    {
        $key = config()->string('app.audit_key');

        return $key === '' ? throw new RuntimeException('Set AUDIT_KEY to a secret value before using the audit log.') : $key;
    }

    /**
     * PostgreSQL does not keep the order of the keys in a jsonb column.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private static function sortKeys(array $data): array
    {
        ksort($data);

        return array_map(fn (mixed $value) => is_array($value) ? self::sortKeys($value) : $value, $data);
    }
}
