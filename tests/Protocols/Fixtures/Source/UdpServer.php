<?php
/**
 * Local A2S fixture for INFO challenges, missing replies and compressed split RULES.
 */

if (!isset($argv[1], $argv[2])
    || !in_array(
        $argv[1],
        [
            'no-rules-challenge', 'info-challenge', 'info-only-challenge', 'plain-info',
            'silent-info', 'silent-follow-up', 'repeated-info-challenge',
            'compressed-rules', 'compressed-rules-reordered',
        ],
        true
    )
) {
    fwrite(STDERR, "Expected an A2S fixture mode and a base64 challenge.\n");
    exit(1);
}
$mode = $argv[1];
$rulesChallenge = base64_decode($argv[2], true);
if ($rulesChallenge === false || strlen($rulesChallenge) !== 4) {
    fwrite(STDERR, "Expected a four-byte challenge.\n");
    exit(1);
}

$server = stream_socket_server('udp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND);
if ($server === false) {
    fwrite(STDERR, "Unable to start A2S fixture: {$errstr}\n");
    exit(1);
}
echo stream_socket_get_name($server, false), "\n";
flush();

$info = "\xFF\xFF\xFF\xFF\x54Source Engine Query\x00";
$infoChallenge = "\x05%s\x08";
$answersRulesChallenge = !in_array($mode, ['no-rules-challenge', 'info-only-challenge'], true);
$requiresInfoChallenge = in_array(
    $mode,
    ['info-challenge', 'info-only-challenge', 'silent-follow-up', 'repeated-info-challenge'],
    true
);
$infoResponse = "\xFF\xFF\xFF\xFFI\x11A2S fixture\x00de_dust2\x00cstrike\x00Counter-Strike\x00"
    . pack('vCCC', 10, 1, 16, 0) . "dw\x00\x01" . "1.1.2.7/Stdio\x00";
if (strpos($mode, 'compressed-rules') === 0) {
    $compressedRules = require __DIR__ . '/CompressedRules.php';
}

while (($request = stream_socket_recvfrom($server, 1400, 0, $peer)) !== false && $request !== '') {
    $response = '';
    $responses = [];
    if ($request === "\xFF\xFF\xFF\xFF\x56\x00\x00\x00\x00") {
        if ($answersRulesChallenge) {
            $response = "\xFF\xFF\xFF\xFF\x41" . $rulesChallenge;
        }
    } elseif (substr($request, 0, strlen($info)) === $info) {
        echo base64_encode($request), "\n";
        flush();
        if ($requiresInfoChallenge) {
            if ($request === $info) {
                $response = "\xFF\xFF\xFF\xFF\x41" . $infoChallenge;
            } elseif ($request === $info . $infoChallenge
                && in_array($mode, ['info-challenge', 'info-only-challenge'], true)
            ) {
                $response = $infoResponse;
            } elseif ($request === $info . $infoChallenge && $mode === 'repeated-info-challenge') {
                $response = "\xFF\xFF\xFF\xFF\x41\x09\x0a\x0b\x0c";
            }
        } elseif ($mode !== 'silent-info' && $request === $info) {
            $response = $infoResponse;
        }
    } elseif ($answersRulesChallenge && $request === "\xFF\xFF\xFF\xFF\x55" . $rulesChallenge) {
        $response = "\xFF\xFF\xFF\xFF\x44\x01\x00Fixture Player\x00" . pack('V', 0) . "\x00\x00\x48\x41";
    } elseif ($answersRulesChallenge && $request === "\xFF\xFF\xFF\xFF\x56" . $rulesChallenge) {
        if (isset($compressedRules)) {
            $responses = $compressedRules['packets'];
            if ($mode === 'compressed-rules-reordered') {
                $responses = array_reverse($responses);
            }
        } else {
            $response = "\xFF\xFF\xFF\xFF\x45\x00\x00";
        }
    }

    if ($response !== '') {
        $responses[] = $response;
    }
    foreach ($responses as $response) {
        if (stream_socket_sendto($server, $response, 0, $peer) !== strlen($response)) {
            fwrite(STDERR, "Unable to write the complete A2S fixture response.\n");
            exit(1);
        }
    }
}

fclose($server);
