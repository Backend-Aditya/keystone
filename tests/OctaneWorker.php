<?php

namespace Tests;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\CurrentApplication;
use Laravel\Octane\RequestContext;
use Laravel\Octane\Testing\Fakes\FakeClient;
use Laravel\Octane\Testing\Fakes\FakeWorker;
use RuntimeException;

/**
 * One Octane worker inside the test's process. It boots its own application once and keeps it for every request.
 *
 * It has its own database connections, so it sees only committed rows.
 */
final class OctaneWorker
{
    private readonly FakeWorker $worker;

    private readonly FakeClient $client;

    private readonly Application $testApplication;

    public function __construct()
    {
        $this->testApplication = app();
        $this->client = new FakeClient([]);
        $this->worker = new FakeWorker(new ApplicationFactory(base_path()), $this->client);

        // The tests' array sessions would not survive the request that wrote them.
        $_SERVER['SESSION_DRIVER'] = 'database';

        try {
            $this->worker->boot();
        } finally {
            unset($_SERVER['SESSION_DRIVER']);
            $this->use($this->testApplication);
        }
    }

    /**
     * The application that the worker keeps between requests.
     */
    public function application(): Application
    {
        return $this->worker->application();
    }

    /**
     * Send an API request. Without a token it is anonymous.
     */
    public function api(string $method, string $uri, ?string $token = null): TestResponse
    {
        $server = ['HTTP_ACCEPT' => 'application/json'] + ($token === null ? [] : ['HTTP_AUTHORIZATION' => "Bearer {$token}"]);

        return $this->send(Request::create("/api/v1{$uri}", $method, server: $server));
    }

    public function send(Request $request): TestResponse
    {
        $this->use($this->application());

        try {
            // Octane's FrankenPHP loop handles requests under an "@" as well, which hides PHP's warnings.
            @$this->worker->handle($request, new RequestContext(['request' => $request]));
        } finally {
            $this->use($this->testApplication);
        }

        if ($this->client->errors !== []) {
            throw new RuntimeException(array_pop($this->client->errors));
        }

        return TestResponse::fromBaseResponse(array_pop($this->client->responses), $request);
    }

    public function stop(): void
    {
        foreach ($this->application()->make('db')->getConnections() as $connection) {
            $connection->disconnect();
        }

        $this->use($this->testApplication);
    }

    /**
     * Two applications share this process. Point the static parts of Laravel at one of them.
     */
    private function use(Application $application): void
    {
        CurrentApplication::set($application);
        Model::setConnectionResolver($application->make('db'));
        Model::setEventDispatcher($application->make('events'));
    }
}
