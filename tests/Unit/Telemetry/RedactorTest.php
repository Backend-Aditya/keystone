<?php

use App\Telemetry\Redactor;

it('removes secrets from text', function (string $text, string $expected) {
    expect((new Redactor)->text($text))->toBe($expected);
})->with([
    'query string' => ['GET https://keystone.test/oauth/callback?code=abc&state=x failed', 'GET https://keystone.test/oauth/callback?[redacted] failed'],
    'password reset link' => ['https://keystone.test/reset-password/'.str_repeat('a1', 32), 'https://keystone.test/reset-password/[redacted]'],
    'email verification link' => ['/email/verify/7/'.sha1('ada@example.com'), '/email/verify/7/[redacted]'],
    'bearer token' => ['Authorization: Bearer abc.def-ghi', 'Authorization: [redacted]'],
    'JSON web token' => ['token eyJ0eXAiOiJKV1QifQ.eyJhdWQiOiIxIn0.c2ln_-x was refused', 'token [redacted] was refused'],
    'form value' => ['grant_type=client_credentials&client_secret=s3cret&scope=x', 'grant_type=client_credentials&client_secret=[redacted]&scope=x'],
    'JSON value' => ['{"password":"hunter2 \"x\"","name":"Acme"}', '{"password":"[redacted]","name":"Acme"}'],
    'email address' => ['No user ada.l+x@mail.example.com', 'No user [redacted]'],
    'nothing secret' => ['Tenant 0197f3a2-7c1e-7a53-9d2b-1f6f0f1e2d3c has 3 members', 'Tenant 0197f3a2-7c1e-7a53-9d2b-1f6f0f1e2d3c has 3 members'],
]);

it('removes values from database errors, and keeps the reason', function () {
    $message = "SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"users_name_unique\"\nDETAIL:  Key (name)=(Ada Lovelace) already exists.\nCONTEXT:  unnamed portal parameter \$1 = 'Ada Lovelace' (Connection: pgsql, Host: pgbouncer, Port: 6432, Database: keystone, SQL: insert into \"users\" (\"name\") values (Ada\nLovelace))";

    expect((new Redactor)->text($message))
        ->toBe("SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"users_name_unique\"\n[redacted]");
});

it('keeps the frames of a stack trace whose message has values', function () {
    $trace = "Illuminate\\Database\\QueryException: SQLSTATE[22P02]: ERROR:  invalid input syntax for type uuid: \"Ada\" (Connection: pgsql, SQL: select * from \"users\" where \"name\" = Ada)\n at App\\Modules\\Tenancy\\Service.find(Service.php:12)\n at {main}";

    expect((new Redactor)->text($trace))
        ->toBe("Illuminate\\Database\\QueryException: SQLSTATE[22P02]: ERROR:  invalid input syntax for type uuid: [redacted] [redacted]\n at App\\Modules\\Tenancy\\Service.find(Service.php:12)\n at {main}");
});

it('removes attributes that identify someone or hold secrets', function () {
    $attributes = (new Redactor)->attributes([
        'http.route' => 'api/v1/tenants/{tenant}',
        'http.response.status_code' => 200,
        'url.full' => 'https://keystone.test/api/v1/tenants?filter=ada',
        'url.query' => 'filter=ada',
        'client.address' => '203.0.113.9',
        'network.peer.address' => '203.0.113.9',
        'http.request.header.authorization' => ['Bearer abc'],
        'context' => ['tenant' => 'acme', 'user' => ['email' => 'ada@example.com', 'remember_token' => 'abc'], 'attempts' => 3, 'nothing' => null],
        'code.function.name' => 'App\\Http\\Kernel::handle',
    ]);

    expect($attributes)->toBe([
        'http.route' => 'api/v1/tenants/{tenant}',
        'http.response.status_code' => 200,
        'url.full' => 'https://keystone.test/api/v1/tenants?[redacted]',
        'http.request.header.authorization' => '[redacted]',
        'context' => ['tenant' => 'acme', 'user' => ['email' => '[redacted]', 'remember_token' => '[redacted]'], 'attempts' => 3, 'nothing' => null],
        'code.function.name' => 'App\\Http\\Kernel::handle',
    ]);
});

it('keeps only the name of a Redis command', function () {
    $redis = ['db.system.name' => 'redis', 'db.query.text' => 'EVAL local x 1 session:abc secret'];
    $sql = ['db.system.name' => 'postgresql', 'db.query.text' => 'select * from "tenants" where "id" = ?'];

    expect((new Redactor)->attributes($redis)['db.query.text'])->toBe('EVAL')
        ->and((new Redactor)->attributes($sql))->toBe($sql);
});

it('describes objects without their content', function () {
    $user = new class implements Stringable
    {
        public function __toString(): string
        {
            return 'ada@example.com';
        }
    };

    expect((new Redactor)->attributes(['context' => ['at' => $user, 'object' => new ArrayObject(['password' => 'x'])]]))
        ->toBe(['context' => ['at' => '[redacted]', 'object' => 'ArrayObject']]);
});
