<?php

namespace Tests;

use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use League\OpenAPIValidation\PSR7\Exception\ValidationFailed;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use PHPUnit\Framework\Assert;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Throwable;

/**
 * Checks real requests and responses against openapi.yaml.
 */
final class OpenApiContract
{
    private static ?ValidatorBuilder $builder = null;

    /**
     * Fail unless openapi.yaml describes the response. A request that succeeded must be described as well.
     */
    public static function assertDescribes(TestResponse $response): void
    {
        $request = $response->baseRequest;
        $path = $request instanceof Request ? $request->route()?->uri() : null;

        // Routes that a test adds, and URLs without a route, are not part of the API. Any operation can fail with a 5xx.
        if ($path === null || $response->isServerError() || ! str_starts_with((string) $request->route()->getName(), 'api.')) {
            return;
        }

        $http = new HttpFactory;
        $psr = new PsrHttpFactory($http, $http, $http, $http);
        $operation = new OperationAddress('/'.$path, strtolower($request->method()));

        try {
            if ($response->isSuccessful()) {
                self::builder()->getServerRequestValidator()->validate($psr->createRequest($request));
            }

            self::builder()->getResponseValidator()->validate($operation, $psr->createResponse($response->baseResponse));
        } catch (ValidationFailed $e) {
            Assert::fail("openapi.yaml does not match {$request->method()} /{$path} ({$response->status()}): ".self::reasons($e));
        }
    }

    private static function builder(): ValidatorBuilder
    {
        return self::$builder ??= (new ValidatorBuilder)->fromYamlFile(__DIR__.'/../openapi.yaml');
    }

    private static function reasons(?Throwable $e): string
    {
        return $e === null ? '' : $e->getMessage().' '.self::reasons($e->getPrevious());
    }
}
