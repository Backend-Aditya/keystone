<?php

namespace App\Modules\Notifications\Audit;

use App\Modules\Notifications\Models\AuditEntry;
use App\Modules\Tenancy\Contracts\TenantEvent;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Facades\DB;
use JsonException;
use TypeError;

/**
 * The audit log of the active tenant. Each entry holds the hash of the one before it, so a change breaks the chain.
 */
final class AuditChain
{
    /**
     * Add the event to the end of the log, unless it is there already.
     */
    public function append(TenantEvent $event): void
    {
        // Two consumers may briefly share a tenant. This is the only lock in the transaction, so it cannot deadlock.
        DB::statement('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["audit:{$event->tenantId}"]);

        if (AuditEntry::query()->where('event_id', $event->id)->exists()) {
            return;
        }

        $last = AuditEntry::query()->latest('sequence')->first();

        $entry = new AuditEntry([
            'sequence' => ($last->sequence ?? 0) + 1,
            'event_id' => $event->id,
            'event' => $event->type->value,
            'actor_type' => $event->actor->type->value,
            'actor_id' => $event->actor->id,
            'subject_id' => $event->subjectId,
            'data' => $event->data,
            'occurred_at' => $event->occurredAt,
            'previous_hash' => $last->hash ?? AuditHash::START,
        ]);
        $entry->tenant_id = $event->tenantId;
        $entry->hash = AuditHash::of($entry);
        $entry->save();
    }

    /**
     * Check every entry of the log, in order, up to the first that does not fit.
     */
    public function verify(): AuditVerification
    {
        $length = 0;
        $lastHash = AuditHash::START;

        foreach (AuditEntry::query()->lazyById(500, 'sequence') as $entry) {
            $isIntact = $entry->sequence === $length + 1
                && $entry->previous_hash === $lastHash
                && $this->hasValidHash($entry);

            if (! $isIntact) {
                return new AuditVerification($length, $lastHash, $entry->sequence);
            }

            $length++;
            $lastHash = $entry->hash;
        }

        return new AuditVerification($length, $lastHash);
    }

    private function hasValidHash(AuditEntry $entry): bool
    {
        try {
            return hash_equals(AuditHash::of($entry), $entry->hash);
        } catch (TypeError|JsonException|InvalidFormatException) {
            // The app never writes values that it cannot read back, so somebody changed this entry.
            return false;
        }
    }
}
