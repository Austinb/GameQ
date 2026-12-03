<?php
/**
 * Local Cfx players.json fixture. Reads the JSON body from stdin and
 * advertises its ephemeral address on stdout.
 */

$body = fgets(STDIN);
if ($body === false) {
    fwrite(STDERR, "Expected a JSON response body on stdin.\n");
    exit(1);
}
$body = rtrim($body, "\r\n");

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "Unable to start HTTP fixture: {$errstr}\n");
    exit(1);
}

echo stream_socket_get_name($server, false), "\n";
flush();

$client = stream_socket_accept($server, 10);
if ($client === false) {
    fwrite(STDERR, "No HTTP client connected to the fixture.\n");
    exit(1);
}
stream_set_timeout($client, 5);

$request = '';
while (($line = fgets($client)) !== false && $line !== "\r\n") {
    $request .= $line;
}
if (strpos($request, "GET /players.json HTTP/1.0\r\n") !== 0) {
    fwrite(STDERR, "Expected a GET request for /players.json.\n");
    exit(1);
}

$response = "HTTP/1.0 200 OK\r\nContent-Type: application/json\r\n"
    . 'Content-Length: ' . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body;
if (fwrite($client, $response) !== strlen($response)) {
    fwrite(STDERR, "Unable to write the complete HTTP fixture response.\n");
    exit(1);
}

fclose($client);
fclose($server);
