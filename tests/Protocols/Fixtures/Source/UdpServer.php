<?php
/**
 * Local A2S fixture for query challenges, missing replies and compressed split RULES.
 */

if (!isset($argv[1], $argv[2])
    || !in_array(
        $argv[1],
        [
            'no-rules-challenge', 'info-challenge', 'info-only-challenge', 'plain-info',
            'silent-info', 'silent-follow-up', 'repeated-info-challenge',
            'compressed-rules', 'compressed-rules-reordered',
            'players-challenge', 'rules-challenge', 'players-rules-challenge', 'all-queries-challenge',
            'repeated-players-challenge', 'repeated-rules-challenge',
            'reuse-rotating', 'reuse-no-challenge', 'reuse-silent', 'delayed-info', 'silent-data',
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
    ['info-challenge', 'info-only-challenge', 'silent-follow-up', 'repeated-info-challenge', 'all-queries-challenge'],
    true
);
$playerChallenge = in_array(
    $mode,
    ['players-challenge', 'players-rules-challenge', 'all-queries-challenge', 'repeated-players-challenge'],
    true
) ? $infoChallenge : $rulesChallenge;
$ruleQueryChallenge = in_array(
    $mode,
    ['rules-challenge', 'players-rules-challenge', 'all-queries-challenge', 'repeated-rules-challenge'],
    true
) ? $infoChallenge : $rulesChallenge;
$infoResponse = "\xFF\xFF\xFF\xFFI\x11A2S fixture\x00de_dust2\x00cstrike\x00Counter-Strike\x00"
    . pack('vCCC', 10, 1, 16, 0) . "dw\x00\x01" . "1.1.2.7/Stdio\x00";
if (strpos($mode, 'compressed-rules') === 0) {
    $compressedRules = require __DIR__ . '/CompressedRules.php';
}
$round = 0;

while (($request = stream_socket_recvfrom($server, 1400, 0, $peer)) !== false && $request !== '') {
    echo base64_encode($request), "\n";
    flush();
    if ($mode === 'silent-data' && $request !== "\xFF\xFF\xFF\xFF\x56\x00\x00\x00\x00") {
        continue;
    }
    $response = '';
    $responses = [];
    if ($request === "\xFF\xFF\xFF\xFF\x56\x00\x00\x00\x00") {
        $round++;
        if ($mode === 'reuse-rotating' && $round > 1) {
            $rulesChallenge = $playerChallenge = $ruleQueryChallenge = "\x05%s\x08";
        }
        if ($answersRulesChallenge && !($round > 1 && in_array($mode, ['reuse-no-challenge', 'reuse-silent'], true))) {
            $response = "\xFF\xFF\xFF\xFF\x41" . $rulesChallenge;
        }
    } elseif (substr($request, 0, strlen($info)) === $info) {
        if ($mode === 'reuse-silent' && $round > 1) {
            continue;
        } elseif ($requiresInfoChallenge) {
            if ($request === $info) {
                $response = "\xFF\xFF\xFF\xFF\x41" . $infoChallenge;
            } elseif ($request === $info . $infoChallenge
                && in_array($mode, ['info-challenge', 'info-only-challenge', 'all-queries-challenge'], true)
            ) {
                $response = $infoResponse;
            } elseif ($request === $info . $infoChallenge && $mode === 'repeated-info-challenge') {
                $response = "\xFF\xFF\xFF\xFF\x41\x09\x0a\x0b\x0c";
            }
        } elseif ($mode !== 'silent-info' && $request === $info) {
            if ($mode === 'delayed-info') {
                usleep(350000);
            }
            $response = $infoResponse;
        }
    } elseif ($answersRulesChallenge && substr($request, 0, 5) === "\xFF\xFF\xFF\xFF\x55") {
        if (substr($request, 5) !== $playerChallenge) {
            $response = "\xFF\xFF\xFF\xFFA" . $playerChallenge;
        } elseif ($mode === 'repeated-players-challenge') {
            $response = "\xFF\xFF\xFF\xFFA\x09\x0a\x0b\x0c";
        } else {
            $response = "\xFF\xFF\xFF\xFF\x44\x01\x00Fixture Player\x00" . pack('V', 0) . "\x00\x00\x48\x41";
        }
    } elseif ($answersRulesChallenge && substr($request, 0, 5) === "\xFF\xFF\xFF\xFF\x56") {
        if (substr($request, 5) !== $ruleQueryChallenge) {
            $response = "\xFF\xFF\xFF\xFFA" . $ruleQueryChallenge;
        } elseif ($mode === 'repeated-rules-challenge') {
            $response = "\xFF\xFF\xFF\xFFA\x09\x0a\x0b\x0c";
        } elseif (isset($compressedRules)) {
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
