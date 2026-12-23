<?php

namespace App\Http\JsonApi;

use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

final class InvalidQueryParameter extends BadRequestHttpException
{
    /**
     * @param  string  $parameter  the name as it appears in the URL, such as "page[size]"
     */
    public function __construct(public readonly string $parameter, string $message)
    {
        parent::__construct($message);
    }
}
