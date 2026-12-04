<?php

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($server === false) {
    fwrite(STDERR, "Unable to start fixture: $error\n");
    exit(1);
}
$address = stream_socket_get_name($server, false);
echo (int)substr(strrchr($address, ':'), 1), "\n";
flush();
$bodies = [
    'info' => '{"servername":"Fixture World","version":"1.0"}',
    'metrics' => '{"currentplayernum":3,"maxplayernum":32}',
    'players' => '{"players":[{"name":"Fixture Player","playerId":"fixture-id","level":20,"ping":12}]}',
    'settings' => '{"ExpRate":1.5,"bIsPvP":true,"AdminPassword":"fixture-only",'
        . '"ServerPassword":"fixture-only","nested":{"apiToken":"fixture-only","enabled":true}}',
];
for ($iteration = 0; $iteration < 2; $iteration++) {
    $client = stream_socket_accept($server, 10);
    if ($client === false) {
        fwrite(STDERR, "No client connected.\n");
        exit(1);
    }
    stream_set_timeout($client, 5);
    foreach ($bodies as $endpoint => $body) {
        $request = '';
        while (($line = fgets($client)) !== false && $line !== "\r\n") {
            $request .= $line;
        }
        if (strpos($request, "GET /v1/api/$endpoint HTTP/1.1\r\n") !== 0
            || strpos($request, "\r\nAuthorization: Basic " . base64_encode('admin:fixture') . "\r\n") === false
        ) {
            fwrite(STDERR, "Invalid request for $endpoint.\n");
            exit(1);
        }
        $response = "HTTP/1.1 200\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body;
        usleep(120000);
        fwrite($client, substr($response, 0, 20));
        usleep(120000);
        fwrite($client, substr($response, 20));
    }
    fclose($client);
}
fclose($server);
