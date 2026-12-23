<?php

namespace App\Http\JsonApi;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Turns an exception into a JSON:API error document, without revealing anything about the code.
 */
final class ErrorResponse
{
    /**
     * @return JsonResponse|null null when the exception already carries its own response
     */
    public static function from(Throwable $e): ?JsonResponse
    {
        return match (true) {
            $e instanceof HttpResponseException => null,
            $e instanceof ValidationException => self::make($e->status, self::validationErrors($e)),
            $e instanceof AuthenticationException => self::make(401),
            // Validation catches duplicates first, so this means a simultaneous request won.
            $e instanceof UniqueConstraintViolationException => self::make(409, [
                ['detail' => 'This conflicts with an existing record.'],
            ]),
            $e instanceof HttpExceptionInterface => self::make($e->getStatusCode(), [self::describe($e)], $e->getHeaders()),
            default => self::make(500),
        };
    }

    /**
     * @param  list<array<string, mixed>>  $errors
     * @param  array<string, mixed>  $headers
     */
    private static function make(int $status, array $errors = [[]], array $headers = []): JsonResponse
    {
        $common = ['status' => (string) $status, 'title' => Response::$statusTexts[$status] ?? 'Error'];

        return new JsonResponse(
            ['jsonapi' => ['version' => '1.1'], 'errors' => array_map(fn (array $error) => [...$common, ...$error], $errors)],
            $status,
            [...$headers, 'Content-Type' => 'application/vnd.api+json'],
        );
    }

    /**
     * Only messages written for clients are shown. One that wraps another exception can name classes and tables.
     *
     * @return array{detail?: string, source?: array{parameter: string}}
     */
    private static function describe(HttpExceptionInterface $e): array
    {
        if ($e instanceof InvalidQueryParameter) {
            return ['detail' => $e->getMessage(), 'source' => ['parameter' => $e->parameter]];
        }

        return $e->getStatusCode() < 500 && $e->getPrevious() === null && $e->getMessage() !== ''
            ? ['detail' => $e->getMessage()]
            : [];
    }

    /**
     * @return list<array{detail: string, source: array{pointer: string}}>
     */
    private static function validationErrors(ValidationException $e): array
    {
        $errors = [];

        foreach ($e->errors() as $field => $messages) {
            foreach ($messages as $message) {
                $errors[] = ['detail' => $message, 'source' => ['pointer' => '/'.str_replace('.', '/', $field)]];
            }
        }

        return $errors;
    }
}
