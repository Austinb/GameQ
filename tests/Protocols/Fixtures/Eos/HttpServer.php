<?php
/**
 * Local EOS HTTP fixture. Advertises its ephemeral address on stdout and
 * returns plain or gzipped JSON according to the requested fixture mode.
 */

if (!isset($argv[1]) || !in_array($argv[1], ['identity', 'gzip'], true)) {
    fwrite(STDERR, "Expected fixture encoding: identity or gzip.\n");
    exit(1);
}

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "Unable to start HTTP fixture: {$errstr}\n");
    exit(1);
}

echo stream_socket_get_name($server, false), "\n";
flush();

while ($client = stream_socket_accept($server, 30)) {
    stream_set_timeout($client, 5);
    $headers = '';
    while (($line = fgets($client)) !== false && $line !== "\r\n") {
        $headers .= $line;
    }

    if (preg_match('/^Content-Length:\s*(\d+)/mi', $headers, $matches)) {
        $remaining = (int)$matches[1];
        while ($remaining > 0 && ($chunk = fread($client, $remaining)) !== false && $chunk !== '') {
            $remaining -= strlen($chunk);
        }
    }

    $body = '{"access_token":"local-test-token"}';
    $encoding = '';
    if ($argv[1] === 'gzip') {
        $body = gzencode($body);
        $encoding = "Content-Encoding: gzip\r\n";
    }

    fwrite(
        $client,
        "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n"
        . $encoding . 'Content-Length: ' . strlen($body)
        . "\r\nConnection: close\r\n\r\n" . $body
    );
    fclose($client);
}

fclose($server);
