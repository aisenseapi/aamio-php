<?php

/**
 * A service double that holds reads, for the check of Http::callMany in http-many.inc.php.
 *
 *     php held-server.php FOLDER
 *
 * It listens on a free port of 127.0.0.1 and writes the port to FOLDER/port. GET /{w}/after/{n}/wait/{s} is answered
 * when the file FOLDER/{w}.msg is there, with one message, or when s seconds are up, with none. A read whose client
 * goes away before it is answered is written down in FOLDER/gone.log, one address a line. It stops when FOLDER/stop is
 * there, or after two minutes. Many reads are held at once, as the service holds them, which PHP's built-in server
 * cannot do.
 */

$folder = $argv[1] ?? '';
if ($folder === '' || !is_dir($folder)) {
    fwrite(STDERR, "held-server.php FOLDER\n");
    exit(2);
}
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "no socket: $errstr\n");
    exit(1);
}
stream_set_blocking($server, false);
$name = (string) stream_socket_get_name($server, false);
file_put_contents($folder . '/port', substr($name, strrpos($name, ':') + 1));

$clients = [];
// Two minutes at most, whatever happens to whoever started it.
$deadline = microtime(true) + 120;
while (!is_file($folder . '/stop') && microtime(true) < $deadline) {
    $read = [$server];
    foreach ($clients as $client) {
        $read[] = $client['socket'];
    }
    $write = null;
    $except = null;
    if (@stream_select($read, $write, $except, 0, 50000) === false) {
        usleep(50000);
    }
    foreach ($read as $socket) {
        if ($socket === $server) {
            $connection = @stream_socket_accept($server, 0);
            if ($connection !== false) {
                stream_set_blocking($connection, false);
                $clients[(int) $connection] = ['socket' => $connection, 'text' => '', 'w' => null];
            }
            continue;
        }
        $id = (int) $socket;
        $data = fread($socket, 8192);
        if ($data === '' || $data === false) {
            if (feof($socket)) {
                if ($clients[$id]['w'] !== null) {
                    file_put_contents($folder . '/gone.log', $clients[$id]['w'] . "\n", FILE_APPEND);
                }
                fclose($socket);
                unset($clients[$id]);
            }
            continue;
        }
        $clients[$id]['text'] .= $data;
        if ($clients[$id]['w'] === null && str_contains($clients[$id]['text'], "\r\n\r\n")) {
            if (preg_match('!^GET /([a-z2-7]+)/after/(\d+)/wait/(\d+)!', $clients[$id]['text'], $m) === 1) {
                $clients[$id] += ['after' => (int) $m[2], 'began' => microtime(true), 'seconds' => (int) $m[3]];
                $clients[$id]['w'] = $m[1];
            } else {
                fwrite($socket, "HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
                fclose($socket);
                unset($clients[$id]);
            }
        }
    }
    foreach ($clients as $id => $client) {
        if ($client['w'] === null) {
            continue;
        }
        $has = is_file($folder . '/' . $client['w'] . '.msg');
        if (!$has && microtime(true) < $client['began'] + $client['seconds']) {
            continue;
        }
        $body = json_encode([
            'exists' => true,
            'messages' => $has ? [['seq' => $client['after'] + 1, 'body' => 'here']] : [],
            'next' => $client['after'] + ($has ? 1 : 0),
            'waited' => (int) round(microtime(true) - $client['began']),
        ]);
        @fwrite($client['socket'], "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
        fclose($client['socket']);
        unset($clients[$id]);
    }
}
