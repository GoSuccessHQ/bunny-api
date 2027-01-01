<?php

declare(strict_types=1);

/**
 * A keep-alive HTTP/1.1 server for the transport tests, which PHP's built-in web
 * server cannot replace: it closes every connection itself.
 *
 * The first request of a connection is answered with the numbers of requests
 * received so far, in total and only POST and PATCH, e.g. `{"requests":3,"writes":1}`.
 * Every later request is received completely, counted, and answered by closing the
 * connection.
 */

$server = stream_socket_server('tcp://127.0.0.1:0');

if ($server === false) {
    exit(1);
}

echo stream_socket_get_name($server, false), "\n";

/** @var array<int, array{socket: resource, buffer: string, answered: bool}> $clients */
$clients = [];
$requests = $writes = 0;

while (true) {
    $read = [$server, ...array_column($clients, 'socket')];
    $write = $except = null;

    if (stream_select($read, $write, $except, null) === false) {
        exit(1);
    }

    foreach ($read as $socket) {
        if ($socket === $server) {
            $client = stream_socket_accept($server);

            if ($client !== false) {
                $clients[(int) $client] = ['socket' => $client, 'buffer' => '', 'answered' => false];
            }

            continue;
        }

        $id = (int) $socket;
        $data = (string) fread($socket, 65536);

        if ($data === '') {
            fclose($socket);
            unset($clients[$id]);

            continue;
        }

        $client = $clients[$id];
        $client['buffer'] .= $data;
        $clients[$id] = $client;
        $parts = explode("\r\n\r\n", $client['buffer'], 2);
        $head = $parts[0];
        $body = $parts[1] ?? null;
        $length = preg_match('/^content-length:\s*(\d+)/im', $head, $match) === 1 ? (int) $match[1] : 0;

        if ($body === null || strlen($body) < $length) {
            continue;
        }

        ++$requests;

        if (preg_match('/^(POST|PATCH) /', $head) === 1) {
            ++$writes;
        }

        if ($client['answered']) {
            fclose($socket);
            unset($clients[$id]);

            continue;
        }

        $json = json_encode(['requests' => $requests, 'writes' => $writes], JSON_THROW_ON_ERROR);
        fwrite($socket, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($json) . "\r\n\r\n{$json}");
        $clients[$id] = ['socket' => $socket, 'buffer' => '', 'answered' => true];
    }
}
