<?php

declare(strict_types=1);

/**
 * A store on loopback for storage.inc.php and process.inc.php, one request at a time, which PHP's built-in server cannot
 * be: it answers late, refuses, sends a little at a time, or stops half way, as the first part of the path says.
 *
 *     php store-server.php FOLDER
 *
 * It writes its port to FOLDER/port and stops when FOLDER/stop is there, or after five minutes.
 *
 * Under /api it keeps objects and answers as AiSense Storage does. Each request there is a line in FOLDER/seen, an upload
 * with the token it gave. FOLDER/given holds the JSON an upload answers with in place of the token's two fields, and
 * FOLDER/answer the whole answer a deletion gets in place of its own: the bytes, with NAME for the object, or nothing.
 */

$folder = $argv[1] ?? '';
$server = is_dir($folder) ? stream_socket_server('tcp://127.0.0.1:0') : false;
if ($server === false) {
    fwrite(STDERR, "store-server.php FOLDER\n");
    exit(2);
}
$name = (string) stream_socket_get_name($server, false);
file_put_contents($folder . '/port', substr($name, strrpos($name, ':') + 1));
$until = microtime(true) + 300;
$objects = $tokens = [];
while (!is_file($folder . '/stop') && microtime(true) < $until) {
    $client = @stream_socket_accept($server, 0.1);
    if ($client === false) {
        continue;
    }
    // The test adds and removes files here between two requests, and PHP 8.1 remembers one that is gone.
    clearstatcache();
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
        case 'dav':
            fwrite($client, "HTTP/1.1 201 Created\r\nContent-Length: 0\r\n\r\n");
            break;
        case 'api':
            preg_match('~^(\w+) /api/([^/ ]+)/([^/ ]+)(?:/([^/ ]+))? ~', $head, $path);
            [, $method, $id, $action] = $path + ['', '', '', ''];
            $authorization = preg_match('/^authorization: *(.*?)\r?$/mi', $head, $found) === 1 ? $found[1] : null;
            $token = null;
            $json = static fn (int $status, array $value): string => "HTTP/1.1 $status Status\r\nContent-Type: application/json\r\nContent-Length: "
                . strlen(json_encode($value)) . "\r\n\r\n" . json_encode($value);
            $answer = $json(404, ['error' => 'Storage id unknown']);
            if ($method === 'POST' && $id === 'max_downloads') {
                $start = strpos($body, "\r\n\r\n") + 4;
                $blob = substr($body, $start, strrpos($body, "\r\n--") - $start);
                $id = preg_replace('/\A(.{8})(.{4})(.{4})(.{4})(.{12})\z/', '$1-$2-$3-$4-$5', bin2hex(random_bytes(16)));
                $token = bin2hex(random_bytes(32));
                [$objects[$id], $tokens[$id]] = [$blob, $token];
                $given = @file_get_contents($folder . '/given');
                $answer = $json(200, ['storage_id' => $id, 'bytes' => strlen($blob), 'sha256_hash' => hash('sha256', $blob)]
                    + ($given === false ? ['delete_token' => $token, 'delete_url' => 'https://invalid.example/elsewhere'] : json_decode($given, true)));
            } elseif ($method === 'GET' && $action === 'sha256' && isset($objects[$id]) && hash('sha256', $objects[$id]) === ($path[4] ?? '')) {
                $answer = "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($objects[$id]) . "\r\n\r\n" . $objects[$id];
            } elseif ($method === 'POST' && is_file($folder . '/answer')) {
                $answer = str_replace('NAME', $id, (string) file_get_contents($folder . '/answer'));
            } elseif ($method === 'POST') {
                $answer = $json(403, ['error' => 'The delete_token does not belong to this id']);
                if ($action === 'delete' && $body === '' && $authorization === 'Bearer ' . ($tokens[$id] ?? '?')) {
                    unset($objects[$id]);
                    $answer = is_file($folder . '/lost') ? '' : $json(200, ['ok' => true, 'id' => $id, 'deleted' => true]);
                }
            }
            $row = ['method' => $method, 'id' => $id, 'action' => $action, 'authorization' => $authorization, 'length' => $length,
                'typed' => preg_match('/^content-type:/mi', $head) === 1, 'token' => $token, 'left' => count($objects)];
            file_put_contents($folder . '/seen', json_encode($row) . "\n", FILE_APPEND);
            if ($answer === 'late') {
                usleep(3000000);
                break;
            }
            @fwrite($client, $answer);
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
