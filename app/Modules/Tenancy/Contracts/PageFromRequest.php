<?php

namespace App\Modules\Tenancy\Contracts;

use App\Http\JsonApi\InvalidQueryParameter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;
use Illuminate\Support\Str;

/**
 * Pages through a list by "page[size]" and "page[cursor]", in order of id. The ids are UUIDv7, so that is the order of creation.
 */
final class PageFromRequest
{
    private const int DEFAULT_SIZE = 50;

    private const int MAX_SIZE = 100;

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  'asc'|'desc'  $direction
     * @return CursorPaginator<int, TModel>
     *
     * @throws InvalidQueryParameter
     */
    public static function paginate(Request $request, Builder $query, string $direction = 'asc'): CursorPaginator
    {
        $page = $request->query('page', []);

        if (! is_array($page)) {
            throw new InvalidQueryParameter('page', 'Use page[size] and page[cursor].');
        }

        // Ignoring page[number] would return the first page forever.
        foreach (array_diff(array_keys($page), ['size', 'cursor']) as $unsupported) {
            throw new InvalidQueryParameter("page[{$unsupported}]", 'Use page[size] and page[cursor].');
        }

        $size = self::size($page['size'] ?? null);

        return $query
            ->orderBy('id', $direction)
            ->cursorPaginate($size, cursorName: 'page[cursor]', cursor: self::cursor($page['cursor'] ?? null))
            ->appends(isset($page['size']) ? ['page[size]' => $size] : []);
    }

    /**
     * The size as the caller wrote it, or 'default', if the request asks for a first page and nothing else.
     *
     * Laravel also reads "fields" and "include" from the body of a GET request, so this looks at all input.
     */
    public static function sizeOfPlainFirstPage(Request $request): ?string
    {
        $page = $request->query('page', []);

        if (array_diff(array_keys($request->all()), ['page']) !== [] || ! is_array($page) || array_diff(array_keys($page), ['size']) !== []) {
            return null;
        }

        $size = $page['size'] ?? 'default';

        return is_string($size) && preg_match('/^(default|[1-9]\d{0,2})$/D', $size) === 1 ? $size : null;
    }

    private static function size(mixed $size): int
    {
        if ($size === null) {
            return self::DEFAULT_SIZE;
        }

        $number = filter_var($size, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_SIZE]]);

        return is_int($number)
            ? $number
            : throw new InvalidQueryParameter('page[size]', 'The page size must be between 1 and '.self::MAX_SIZE.'.');
    }

    /**
     * Clients can send anything, and Laravel does not check what the cursor points to.
     */
    private static function cursor(mixed $encoded): ?Cursor
    {
        if ($encoded === null) {
            return null;
        }

        $cursor = Cursor::fromEncoded($encoded);

        return $cursor !== null && Str::isUuid($cursor->toArray()['id'] ?? null)
            ? $cursor
            : throw new InvalidQueryParameter('page[cursor]', 'The cursor is invalid.');
    }
}
