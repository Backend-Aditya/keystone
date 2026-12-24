<?php

/*
 * A small OTLP collector. It runs inside the app's container, and appends each body to a file. Without an answer
 * ("hang"), it accepts connections and leaves them open.
 */

$server = stream_socket_server('tcp://127.0.0.1:4318') ?: exit(1);
$open = [];

while (true) {
    if (! $connection = @stream_socket_accept($server, 600)) {
        continue;
    }

    // PHP would remember that the file existed.
    clearstatcache();

    if (is_file('/tmp/otlp-hang')) {
        $open[] = $connection;

        continue;
    }

    // The app gives up after a second, and then this must not wait for the rest.
    stream_set_timeout($connection, 1);
    $length = 0;

    while (($line = trim((string) fgets($connection))) !== '') {
        $length = stripos($line, 'content-length:') === 0 ? (int) substr($line, 15) : $length;
    }

    file_put_contents('/tmp/otlp.jsonl', stream_get_contents($connection, $length)."\n", FILE_APPEND);
    fwrite($connection, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: 2\r\nConnection: close\r\n\r\n{}");
    fclose($connection);
}
