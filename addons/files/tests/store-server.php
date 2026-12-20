<?php

declare(strict_types=1);

/**
 * A store on loopback for storage.inc.php, one request at a time, which PHP's built-in server cannot be: it answers late,
 * refuses, sends a little at a time, or stops half way, as the last part of the path says.
 *
 *     php store-server.php FOLDER
 *
 * It writes its port to FOLDER/port and stops when FOLDER/stop is there, or after a minute.
 */

$folder = $argv[1] ?? '';
$server = is_dir($folder) ? stream_socket_server('tcp://127.0.0.1:0') : false;
if ($server === false) {
    fwrite(STDERR, "store-server.php FOLDER\n");
    exit(2);
}
$name = (string) stream_socket_get_name($server, false);
file_put_contents($folder . '/port', substr($name, strrpos($name, ':') + 1));
$until = microtime(true) + 60;
while (!is_file($folder . '/stop') && microtime(true) < $until) {
    $client = @stream_socket_accept($server, 0.1);
    if ($client === false) {
        continue;
    }
    $text = '';
    while (!str_contains($text, "\r\n\r\n") && !feof($client)) {
        $text .= (string) fread($client, 4096);
    }
    [$head, $body] = explode("\r\n\r\n", $text, 2) + ['', ''];
    $length = preg_match('/^content-length: *(\d+)/mi', $head, $found) === 1 ? (int) $found[1] : 0;
    while (strlen($body) < $length && !feof($client)) {
        $body .= (string) fread($client, 65536);
    }
    preg_match('~^\w+ /(\w+)/~', $head, $found);
    switch ($found[1] ?? '') {
        case 'late':
            usleep(1200000);
            fwrite($client, "HTTP/1.1 201 Created\r\nContent-Length: 0\r\n\r\n");
            break;
        case 'never':
            usleep(2500000);
            break;
        case 'full':
            fwrite($client, "HTTP/1.1 429 Too Many Requests\r\nContent-Length: 0\r\n\r\n");
            break;
        case 'drips':
            fwrite($client, "HTTP/1.1 200 OK\r\n\r\n");
            for ($i = 0; $i < 60 && @fwrite($client, 'x') !== false; $i++) {
                usleep(50000);
            }
            break;
    }
    fclose($client);
}
