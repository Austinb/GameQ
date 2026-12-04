<?php
/**
 * Reproduces TShock's early HTTP/1.0 close; persistent requests receive the full body.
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
$address = stream_socket_get_name($server, false);
echo $address, "\n";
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
$persistent = strpos($request, "GET /v2/server/status?players=true&rules=true HTTP/1.1\r\n") === 0
    && strpos($request, "\r\nConnection: keep-alive\r\n") !== false;
if ($persistent && strpos($request, "\r\nHost: " . $address . "\r\n") === false) {
    fwrite(STDERR, "Expected the REST address and port in the Host header.\n");
    exit(1);
}
$chunked = isset($argv[1]) && $argv[1] === 'chunked';
$stalled = isset($argv[1]) && $argv[1] === 'stalled';
$headers = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n"
    . ($chunked ? "Transfer-Encoding: chunked" : 'Content-Length: ' . strlen($body))
    . "\r\nConnection: " . ($persistent ? 'Keep-Alive' : 'Close') . "\r\n\r\n";
$initial = substr($body, 0, 1360);
$first = $headers . ($chunked ? dechex(strlen($initial)) . "\r\n" . $initial . "\r\n" : $initial);
if (fwrite($client, $first) !== strlen($first)) {
    fwrite(STDERR, "Unable to write the initial HTTP response.\n");
    exit(1);
}
if ($persistent) {
    if (!$stalled) {
        usleep(350000);
        $remaining = substr($body, 1360);
        if ($chunked) {
            $remaining = dechex(strlen($remaining)) . "\r\n" . $remaining . "\r\n0\r\n\r\n";
        }
        if (fwrite($client, $remaining) !== strlen($remaining)) {
            fwrite(STDERR, "Unable to write the rest of the HTTP response.\n");
            exit(1);
        }
    }
    if (fread($client, 1) !== '' || !feof($client)) {
        fwrite(STDERR, "Expected GameQ to close the persistent connection.\n");
        exit(1);
    }
}
fclose($client);
fclose($server);
