<?php
/**
 * Local UDP and HTTPS fixture for the Satisfactory query.
 */

$udp = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
if ($udp === false) {
    fwrite(STDERR, "UDP fixture failed: {$error}\n");
    exit(1);
}
$address = stream_socket_get_name($udp, false);
$context = stream_context_create(['ssl' => ['local_cert' => $argv[1]]]);
$tcp = stream_socket_server('tcp://' . $address, $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if ($tcp === false) {
    fwrite(STDERR, "TCP fixture failed: {$error}\n");
    exit(1);
}
echo $address, "\n";
flush();

$request = stream_socket_recvfrom($udp, 1024, 0, $peer);
if ($request === false || strlen($request) !== 13) {
    fwrite(STDERR, "Invalid UDP request.\n");
    exit(1);
}
$response = file_get_contents(__DIR__ . '/../../Providers/Satisfactory/1_response.txt');
$response = substr_replace($response, substr($request, 4, 8), 4, 8);
stream_socket_sendto($udp, $response, 0, $peer);
$client = stream_socket_accept($tcp, 5);
if ($client === false) {
    exit(0);
}
if ($argv[2] === 'stall') {
    sleep(5);
    exit(0);
}
if (!@stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER)) {
    exit(0);
}
stream_set_timeout($client, 5);
$request = '';
while (($line = fgets($client)) !== false && $line !== "\r\n") {
    $request .= $line;
}
if (strpos($request, "POST /api/v1 HTTP/1.1\r\n") !== 0
    || strpos($request, "\r\nHost: fixture.example:" . substr(strrchr($address, ':'), 1) . "\r\n") === false
    || strpos($request, "\r\nAuthorization: Bearer test-token\r\n") === false
    || !preg_match('/\r\nContent-Length: (\d+)\r\n/i', $request . "\r\n", $length)
    || stream_get_contents($client, (int)$length[1]) !== '{"function":"QueryServerState"}'
) {
    fwrite(STDERR, "Invalid HTTPS request.\n");
    exit(1);
}
$body = json_encode(['data' => ['serverGameState' => [
    'numConnectedPlayers' => 3,
    'playerLimit' => 8,
    'padding' => $argv[2] === 'large' ? str_repeat('x', 100000) : '',
]]]);
fwrite($client, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body);
fclose($client);
fclose($tcp);
fclose($udp);
