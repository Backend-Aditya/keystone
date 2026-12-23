<?php

use Illuminate\Support\Str;
use Junges\Kafka\Contracts\ConsumerMessage;
use Junges\Kafka\Facades\Kafka;

it('publishes a message and consumes it again', function () {
    $topic = 'test.'.Str::uuid();
    $body = ['value' => Str::random()];
    $received = null;

    Kafka::publishSync($topic)->withKey('key')->withBody($body)->send();

    Kafka::consumer([$topic], "{$topic}.group")
        ->withHandler(function (ConsumerMessage $message) use (&$received): void {
            $received = $message;
        })
        ->stopAfterMessages(1)
        ->stopAfterSeconds(20)
        ->build()
        ->consume();

    expect($received?->getBody())->toBe($body)
        ->and($received->getKey())->toBe('key');
});
