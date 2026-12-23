<?php

use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | Topics
    |--------------------------------------------------------------------------
    */

    'topics' => [
        'tenant_events' => env('KAFKA_TENANT_EVENTS_TOPIC', 'keystone.tenant-events'),
        'dead_letters' => env('KAFKA_DEAD_LETTERS_TOPIC', 'keystone.tenant-events.dlq'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Connections (mateusjunges/laravel-kafka)
    |--------------------------------------------------------------------------
    */

    'default' => env('KAFKA_CONNECTION', 'default'),

    'connections' => [
        'default' => [
            'brokers' => env('KAFKA_BROKERS', '127.0.0.1:19092'),
            'security_protocol' => env('KAFKA_SECURITY_PROTOCOL', 'PLAINTEXT'),

            'sasl' => [
                'mechanism' => env('KAFKA_MECHANISM', 'PLAIN'),
                'username' => env('KAFKA_USERNAME'),
                'password' => env('KAFKA_PASSWORD'),
            ],

            'options' => [],

            'producer' => [
                'flush_timeout_ms' => 1000,
                'flush_retries' => 10,
                'flush_retry_sleep_ms' => 100,
                'transaction_timeout_ms' => 30000,
                'serializer' => null,
                'options' => [
                    // Wait for every replica, and let the broker drop the producer's own retries.
                    'acks' => 'all',
                    'enable.idempotence' => 'true',
                    // The package's default, snappy, is missing from the Windows build of rdkafka.
                    'compression.codec' => env('KAFKA_COMPRESSION_TYPE', 'none'),
                ],
            ],

            'consumer' => [
                'group_id' => env('KAFKA_CONSUMER_GROUP_ID', Str::slug((string) env('APP_NAME', 'laravel'))),
                // An offset is stored only after its message was handled, then committed in the background.
                'auto_commit' => env('KAFKA_AUTO_COMMIT', true),
                'timeout_ms' => env('KAFKA_CONSUMER_DEFAULT_TIMEOUT', 2000),
                'deserializer' => null,
                'options' => [
                    // "latest" would skip events published before a consumer group first runs.
                    'auto.offset.reset' => env('KAFKA_OFFSET_RESET', 'earliest'),
                    // How soon a consumer notices a topic created after it started. The default is 5 minutes.
                    'topic.metadata.refresh.interval.ms' => '5000',
                ],
            ],
        ],
    ],

    'cache_store' => env('KAFKA_CACHE_STORE') ?: null,

    'message_id_key' => env('KAFKA_MESSAGE_ID_KEY', 'laravel-kafka::message-id'),

];
