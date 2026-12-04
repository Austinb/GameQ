<?php

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "Unable to start UOX3 fixture: {$errstr}\n");
    exit(1);
}

echo stream_socket_get_name($server, false), "\n";
flush();
$client = stream_socket_accept($server, 5);
if ($client === false) {
    fwrite(STDERR, "UOX3 fixture did not receive a connection.\n");
    exit(1);
}

$request = '';
while (strlen($request) < 8 && !feof($client)) {
    $chunk = fread($client, 8 - strlen($request));
    if ($chunk === false || $chunk === '') {
        break;
    }
    $request .= $chunk;
}
echo bin2hex($request), "\n";
flush();

usleep(250000);
fwrite($client, 'UOX3, Local shard, Age=42, Cli');
usleep(250000);
fwrite($client, "ents=7, Items=0, Chars=0, Mem=0K\x00");
fclose($client);
fclose($server);
