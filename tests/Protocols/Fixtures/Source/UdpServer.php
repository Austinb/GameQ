<?php
/**
 * Local A2S fixture. Either ignores preliminary challenges and accepts plain
 * INFO, supplies a challenge and requires it, or reproduces Reunion's rejection
 * of challenged INFO while still accepting authenticated player/rule queries.
 */

if (!isset($argv[1], $argv[2])
    || !in_array($argv[1], ['no-challenge', 'challenge', 'reunion', 'no-info', 'retry-challenge'], true)
) {
    fwrite(STDERR, "Expected an A2S fixture mode and a base64 challenge.\n");
    exit(1);
}
$challenge = base64_decode($argv[2], true);
if ($challenge === false || strlen($challenge) !== 4) {
    fwrite(STDERR, "Expected a four-byte challenge.\n");
    exit(1);
}

$server = stream_socket_server('udp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND);
if ($server === false) {
    fwrite(STDERR, "Unable to start A2S fixture: {$errstr}\n");
    exit(1);
}
stream_set_timeout($server, 5);
echo stream_socket_get_name($server, false), "\n";
flush();

$info = "\xFF\xFF\xFF\xFF\x54Source Engine Query\x00";
$infoResponse = "\xFF\xFF\xFF\xFFI\x11A2S fixture\x00de_dust2\x00cstrike\x00Counter-Strike\x00"
    . pack('vCCC', 10, 1, 16, 0) . "dw\x00\x01" . "1.1.2.7/Stdio\x00";

while (($request = stream_socket_recvfrom($server, 1400, 0, $peer)) !== false && $request !== '') {
    $response = '';
    if ($request === "\xFF\xFF\xFF\xFF\x56\x00\x00\x00\x00") {
        if ($argv[1] !== 'no-challenge') {
            $response = "\xFF\xFF\xFF\xFF\x41" . $challenge;
        }
    } elseif (substr($request, 0, strlen($info)) === $info) {
        echo base64_encode($request), "\n";
        flush();
        $expected = $argv[1] === 'challenge' ? $info . $challenge : $info;
        if ($argv[1] === 'retry-challenge' && $request === $info) {
            $response = "\xFF\xFF\xFF\xFF\x41\x05\x06\x07\x08";
        } elseif ($argv[1] !== 'no-info' && $argv[1] !== 'retry-challenge' && $request === $expected) {
            $response = $infoResponse;
        }
    } elseif ($argv[1] !== 'no-challenge' && $request === "\xFF\xFF\xFF\xFF\x55" . $challenge) {
        $response = "\xFF\xFF\xFF\xFF\x44\x01\x00Fixture Player\x00" . pack('V', 0) . "\x00\x00\x48\x41";
    } elseif ($argv[1] !== 'no-challenge' && $request === "\xFF\xFF\xFF\xFF\x56" . $challenge) {
        $response = "\xFF\xFF\xFF\xFF\x45\x00\x00";
    }

    if ($response !== '' && stream_socket_sendto($server, $response, 0, $peer) !== strlen($response)) {
        fwrite(STDERR, "Unable to write the complete A2S fixture response.\n");
        exit(1);
    }
}

fclose($server);
