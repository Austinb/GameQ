<?php
/**
 * Synthetic Source 2006 RULES reply: one bzip2 stream split into UDP-sized fragments.
 */

$rules = [];
for ($index = 0; $index < 12; ++$index) {
    $value = '';
    for ($block = 0; $block < 8; ++$block) {
        $value .= hash('sha256', $index . ':' . $block);
    }
    $rules[sprintf('gameq_fixture_%02d', $index)] = substr($value, 0, 450);
}
$payload = "\xFF\xFF\xFF\xFFE" . pack('v', count($rules));
foreach ($rules as $name => $value) {
    $payload .= $name . "\x00" . $value . "\x00";
}
$compressed = bzcompress($payload);
if (!is_string($compressed)) {
    throw new \RuntimeException('Unable to compress the Source RULES fixture.');
}

// Only fragment zero carries the decoded length and CRC32, before the compressed stream.
$chunks = str_split(pack('V', strlen($payload)) . pack('V', crc32($payload)) . $compressed, 1390);
$packets = [];
foreach ($chunks as $index => $chunk) {
    $packets[] = "\xFE\xFF\xFF\xFF" . pack('V', 0x80000042) . chr(count($chunks)) . chr($index) . $chunk;
}

return ['rules' => $rules, 'payload' => $payload, 'packets' => $packets];
