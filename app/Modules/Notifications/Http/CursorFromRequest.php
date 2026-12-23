<?php

namespace App\Modules\Notifications\Http;

use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Str;

/**
 * Reads the cursor of a list ordered by a UUID. Clients can send anything, and Laravel does not check it.
 */
final class CursorFromRequest
{
    public static function read(Request $request): ?Cursor
    {
        if (! $request->has('cursor')) {
            return null;
        }

        $cursor = Cursor::fromEncoded($request->query('cursor'));
        $parameters = $cursor?->toArray() ?? [];

        abort_unless(Str::isUuid($parameters['id'] ?? null), 400, 'The cursor is invalid.');

        return $cursor;
    }
}
