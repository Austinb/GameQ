<?php
/**
 * This file is part of GameQ.
 *
 * GameQ is free software; you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * GameQ is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Lesser General Public License for more details.
 *
 * You should have received a copy of the GNU Lesser General Public License
 * along with this program.  If not, see <http://www.gnu.org/licenses/>.
 */

namespace GameQ\Tests\Protocols;

class Source extends Base
{
    /**
     * Holds stub on setup
     *
     * @var \GameQ\Protocols\Source
     */
    protected $stub;

    /**
     * Holds the expected packets for this protocol class
     *
     * @var array
     */
    protected $packets = [
        \GameQ\Protocol::PACKET_CHALLENGE => "\xFF\xFF\xFF\xFF\x56\x00\x00\x00\x00",
        \GameQ\Protocol::PACKET_DETAILS   => "\xFF\xFF\xFF\xFFTSource Engine Query\x00",
        \GameQ\Protocol::PACKET_PLAYERS   => "\xFF\xFF\xFF\xFF\x55%s",
        \GameQ\Protocol::PACKET_RULES     => "\xFF\xFF\xFF\xFF\x56%s",
    ];

    /**
     * Setup
     *
     * @before
     */
    public function customSetUp()
    {
        // Create the stub class
        $this->stub = new \GameQ\Protocols\Source();
    }

    /**
     * Test the packets to make sure they are correct for source
     */
    public function testPackets()
    {
        // Test to make sure packets are defined properly
        $this->assertEquals($this->packets, $this->stub->getPacket());
    }

    /**
     * Test the challenge application
     */
    public function testChallengeapply()
    {
        $packets = $this->packets;

        // Set what the packets should look like
        $packets[\GameQ\Protocol::PACKET_PLAYERS] = "\xFF\xFF\xFF\xFF\x55test";
        $packets[\GameQ\Protocol::PACKET_RULES] = "\xFF\xFF\xFF\xFF\x56test";

        // Create a fake buffer
        $challenge_buffer = new \GameQ\Buffer("\xFF\xFF\xFF\xFF\x41test");

        // Apply the challenge
        $this->stub->challengeParseAndApply($challenge_buffer);

        $this->assertEquals($packets, $this->stub->getPacket());
    }

    /**
     * Test that the challenge application is skipped if packet is not a challenge
     */
    public function testSkipChallengeApply()
    {
        $packets = $this->packets;

        // Set what the packets should look like
        $packets[\GameQ\Protocol::PACKET_PLAYERS] = "\xFF\xFF\xFF\xFF\x55%s";
        $packets[\GameQ\Protocol::PACKET_RULES] = "\xFF\xFF\xFF\xFF\x56%s";

        // Create a fake buffer
        $challenge_buffer = new \GameQ\Buffer("\xFF\xFF\xFF\xFF\xFFtest");

        $this->stub->challengeParseAndApply($challenge_buffer);
        $this->assertEquals($packets, $this->stub->getPacket());
    }

    public function testInfoDoesNotUseRulesChallenge()
    {
        $info = "\xFF\xFF\xFF\xFF\x54Source Engine Query\x00";
        $this->assertSame(
            [\GameQ\Protocol::PACKET_DETAILS => $info],
            $this->stub->getPacket('!' . \GameQ\Protocol::PACKET_CHALLENGE)
        );
        $this->assertSame($this->packets, $this->stub->getPacket());

        $challenge = "\x01%s\x04";
        $this->stub->challengeParseAndApply(new \GameQ\Buffer("\xFF\xFF\xFF\xFF\x41" . $challenge));
        $this->assertSame(
            [
                \GameQ\Protocol::PACKET_DETAILS => $info,
                \GameQ\Protocol::PACKET_PLAYERS => "\xFF\xFF\xFF\xFF\x55" . $challenge,
                \GameQ\Protocol::PACKET_RULES => "\xFF\xFF\xFF\xFF\x56" . $challenge,
            ],
            $this->stub->getPacket('!' . \GameQ\Protocol::PACKET_CHALLENGE)
        );
    }

    /**
     * @dataProvider infoChallengeModes
     */
    public function testInfoQueryChallengeHandling($mode, array $expected)
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            $this->markTestSkipped('The local UDP fixture requires a POSIX shell.');
        }
        $rules_challenge = "\x01%s\x04";
        $process = proc_open(
            'exec ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/Fixtures/Source/UdpServer.php')
            . ' ' . escapeshellarg($mode) . ' ' . escapeshellarg(base64_encode($rules_challenge)),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertTrue(is_resource($process), 'Unable to start the local A2S fixture.');

        try {
            fclose($pipes[0]);
            unset($pipes[0]);
            $address = $this->readFixtureLine($pipes[1]);
            $this->assertNotSame('', $address, 'Local A2S fixture did not become ready.');

            $gameq = new \GameQ\GameQ();
            $gameq->setOption('debug', $expected['online']);
            $gameq->setOption('timeout', 1);
            $gameq->setOption('stream_timeout', 100000);
            $gameq->removeFilter('normalize');
            $gameq->addServer([
                'id' => 'fixture',
                'type' => isset($expected['rules']) ? 'source' : 'cs16',
                'host' => $address,
            ]);
            $results = $gameq->process();

            foreach ($expected['requests'] as $expected_request) {
                $request = base64_decode($this->readFixtureLine($pipes[1]), true);
                $this->assertSame($expected_request, $request, 'Unexpected A2S request or challenge token.');
            }
            stream_set_blocking($pipes[1], false);
            $this->assertSame('', stream_get_contents($pipes[1]), 'Unexpected additional A2S request.');
            $this->assertSame($expected['online'], $results['fixture']['gq_online']);
            if (!$expected['online']) {
                return;
            }
            if ($expected['has_info']) {
                $this->assertSame('A2S fixture', $results['fixture']['hostname']);
                $this->assertSame('de_dust2', $results['fixture']['map']);
            } else {
                $this->assertArrayNotHasKey('hostname', $results['fixture']);
            }

            if (!in_array($mode, ['no-rules-challenge', 'info-only-challenge'], true)) {
                $this->assertCount(1, $results['fixture']['players']);
                if (isset($expected['rules'])) {
                    $this->assertSame(count($expected['rules']), $results['fixture']['num_rules']);
                    $this->assertSame(
                        $expected['rules'],
                        array_intersect_key($results['fixture'], $expected['rules'])
                    );
                } else {
                    $this->assertSame(0, $results['fixture']['num_rules']);
                }
            } else {
                $this->assertArrayNotHasKey('num_rules', $results['fixture']);
            }
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_terminate($process);
            proc_close($process);
        }
    }

    public function infoChallengeModes()
    {
        $compressed = require __DIR__ . '/Fixtures/Source/CompressedRules.php';

        $cases = [
            'preliminary challenge unanswered' => [
                'no-rules-challenge', ['follow_up' => false, 'has_info' => true, 'online' => true],
            ],
            'INFO requires its own challenge' => [
                'info-challenge', ['follow_up' => true, 'has_info' => true, 'online' => true],
            ],
            'INFO challenge works without a RULES challenge' => [
                'info-only-challenge', ['follow_up' => true, 'has_info' => true, 'online' => true],
            ],
            'Reunion-style server needs only one plain INFO' => [
                'plain-info', ['follow_up' => false, 'has_info' => true, 'online' => true],
            ],
            'silence does not trigger a follow-up' => [
                'silent-info', ['follow_up' => false, 'has_info' => false, 'online' => true],
            ],
            'silence after authentication does not trigger another follow-up' => [
                'silent-follow-up', ['follow_up' => true, 'has_info' => false, 'online' => true],
            ],
            'repeated challenges retain the parse error without looping' => [
                'repeated-info-challenge', ['follow_up' => true, 'has_info' => false, 'online' => false],
            ],
            'compressed RULES over UDP' => [
                'compressed-rules',
                ['follow_up' => false, 'has_info' => true, 'online' => true, 'rules' => $compressed['rules']],
            ],
            'reordered compressed RULES over UDP' => [
                'compressed-rules-reordered',
                ['follow_up' => false, 'has_info' => true, 'online' => true, 'rules' => $compressed['rules']],
            ],
            'PLAYERS requires a replacement challenge' => [
                'players-challenge',
                ['follow_up' => false, 'has_info' => true, 'online' => true, 'rechallenge' => ['U']],
            ],
            'RULES requires a replacement challenge' => [
                'rules-challenge',
                ['follow_up' => false, 'has_info' => true, 'online' => true, 'rechallenge' => ['V']],
            ],
            'PLAYERS and RULES require a replacement challenge' => [
                'players-rules-challenge',
                ['follow_up' => false, 'has_info' => true, 'online' => true, 'rechallenge' => ['U', 'V']],
            ],
            'INFO and player/rule follow-ups share one round' => [
                'all-queries-challenge',
                ['follow_up' => true, 'has_info' => true, 'online' => true, 'rechallenge' => ['U', 'V']],
            ],
            'repeated PLAYERS challenges do not loop' => [
                'repeated-players-challenge',
                ['follow_up' => false, 'has_info' => true, 'online' => false, 'rechallenge' => ['U']],
            ],
            'repeated RULES challenges do not loop' => [
                'repeated-rules-challenge',
                ['follow_up' => false, 'has_info' => true, 'online' => false, 'rechallenge' => ['V']],
            ],
        ];
        $header = "\xFF\xFF\xFF\xFF";
        foreach ($cases as $name => $case) {
            list($mode, $expected) = $case;
            $requests = [$header . "V\x00\x00\x00\x00", \GameQ\Protocols\Source::A2S_INFO_REQUEST];
            if (!in_array($mode, ['no-rules-challenge', 'info-only-challenge'], true)) {
                $requests[] = $header . "U\x01%s\x04";
                $requests[] = $header . "V\x01%s\x04";
            }
            if ($expected['follow_up']) {
                $requests[] = \GameQ\Protocols\Source::A2S_INFO_REQUEST . "\x05%s\x08";
            }
            foreach (isset($expected['rechallenge']) ? $expected['rechallenge'] : [] as $type) {
                $requests[] = $header . $type . "\x05%s\x08";
            }
            $cases[$name][1]['requests'] = $requests;
        }

        return $cases;
    }

    protected function readFixtureLine($pipe)
    {
        $read = [$pipe];
        $write = $except = null;
        $this->assertSame(1, stream_select($read, $write, $except, 5), 'Timed out waiting for the local A2S fixture.');
        $line = fgets($pipe);
        $this->assertNotSame(false, $line, 'The local A2S fixture closed its output unexpectedly.');

        return trim($line);
    }

    /**
     * @dataProvider infoResponseFraming
     */
    public function testInfoFollowUpRespectsResponseFraming($protocol_class, array $responses)
    {
        $protocol = new $protocol_class();
        $protocol->challengeParseAndApply(new \GameQ\Buffer("\xFF\xFF\xFF\xFF\x41\x01%s\x04"));
        $packets = $protocol->getPacket();
        $challenge = "\xFF\xFF\xFF\xFF\x41\x05%s\x08";
        $this->assertSame(
            [
                \GameQ\Protocol::PACKET_PLAYERS => "\xFF\xFF\xFF\xFFU\x05%s\x08",
                \GameQ\Protocol::PACKET_RULES => "\xFF\xFF\xFF\xFFV\x05%s\x08",
            ],
            $protocol->getFollowUpPackets(array_merge([$challenge], $responses))
        );
        $this->assertSame($packets, $protocol->getPacket());
        $protocol->packetResponse($responses);
        $result = $protocol->processResponse();
        $this->assertSame('A2S fixture', $result['hostname']);
    }

    public function infoResponseFraming()
    {
        $header = "\xFF\xFF\xFF\xFF";
        $info = $header . "I\x11A2S fixture\x00de_dust2\x00cstrike\x00Counter-Strike\x00"
            . pack('vCCC', 10, 1, 16, 0) . "dw\x00\x01v\x00";
        $gold = $header . "m127.0.0.1:27015\x00A2S fixture\x00de_dust2\x00cstrike\x00Counter-Strike\x00"
            . pack('CCC', 1, 16, 48) . "dw\x00\x00\x01\x00";
        $split = "\xFE\xFF\xFF\xFF" . pack('V', 1);

        return [
            'single Source INFO' => [\GameQ\Protocols\Source::class, [$info]],
            'single GoldSource INFO' => [\GameQ\Protocols\Cs16::class, [$gold]],
            'split Source INFO' => [\GameQ\Protocols\Source::class, [
                $split . "\x02\x00" . pack('v', 1248) . substr($info, 0, 30),
                $split . "\x02\x01" . pack('v', 1248) . substr($info, 30),
            ]],
            'split Source 2006 INFO' => [\GameQ\Protocols\Source::class, [
                $split . "\x02\x00" . substr($info, 0, 30),
                $split . "\x02\x01" . substr($info, 30),
            ]],
            'split GoldSource INFO' => [\GameQ\Protocols\Cs16::class, [
                $split . "\x02" . substr($gold, 0, 30),
                $split . "\x12" . substr($gold, 30),
            ]],
        ];
    }

    /**
     * @dataProvider splitRulesResponses
     */
    public function testSplitRulesResponses($protocol_class, array $responses, array $expected)
    {
        $protocol = new $protocol_class();
        $protocol->packetResponse($responses);

        $this->assertSame($expected, $protocol->processResponse());
    }

    public function splitRulesResponses()
    {
        $compressed_fixture = require __DIR__ . '/Fixtures/Source/CompressedRules.php';
        $payload = "\xFF\xFF\xFF\xFFE\x02\x00hostname\x00Split fixture\x00mp_timelimit\x0030\x00";
        $expected = ['num_rules' => 2, 'hostname' => 'Split fixture', 'mp_timelimit' => '30'];
        $chunks = [substr($payload, 0, 16), substr($payload, 16, -2), substr($payload, -2)];
        $header = "\xFE\xFF\xFF\xFF" . pack('V', 1);
        $source = [];
        $legacy_source = [];
        $gold = [];
        foreach ($chunks as $index => $chunk) {
            $source[] = $header . "\x03" . chr($index) . pack('v', 1248) . $chunk;
            $legacy_source[] = $header . "\x03" . chr($index) . $chunk;
            $gold[] = $header . chr(($index << 4) | 3) . $chunk;
        }

        $cases = [];
        foreach ([
            'in order' => [0, 1, 2],
            'first two swapped' => [1, 0, 2],
            'short last fragment first' => [2, 0, 1],
        ] as $name => $order) {
            $cases['Source ' . $name] = [
                \GameQ\Protocols\Source::class,
                [$source[$order[0]], $source[$order[1]], $source[$order[2]]],
                $expected,
            ];
            $cases['Source 2006 ' . $name] = [
                \GameQ\Protocols\Source::class,
                [$legacy_source[$order[0]], $legacy_source[$order[1]], $legacy_source[$order[2]]],
                $expected,
            ];
            $cases['GoldSource ' . $name] = [
                \GameQ\Protocols\Cs16::class,
                [$gold[$order[0]], $gold[$order[1]], $gold[$order[2]]],
                $expected,
            ];
            $compressed = [];
            foreach ($order as $index) {
                $compressed[] = $compressed_fixture['packets'][$index];
            }
            $cases['Source compressed ' . $name] = [
                \GameQ\Protocols\Source::class,
                $compressed,
                ['num_rules' => count($compressed_fixture['rules'])] + $compressed_fixture['rules'],
            ];
        }

        $cases['Source compressed single response'] = [
            \GameQ\Protocols\Source::class,
            [
                "\xFE\xFF\xFF\xFF" . pack('V', 0x80000042) . "\x01\x00"
                . pack('V', strlen($payload)) . pack('V', crc32($payload)) . bzcompress($payload),
            ],
            $expected,
        ];

        return $cases;
    }

    public function invalidCompressedResponses()
    {
        $fixture = require __DIR__ . '/Fixtures/Source/CompressedRules.php';
        $packets = $fixture['packets'];
        $wrong_size = $wrong_crc = $invalid_bzip = $truncated = $packets;
        $wrong_size[0] = substr_replace($packets[0], pack('V', strlen($fixture['payload']) + 1), 10, 4);
        $wrong_crc[0] = substr_replace($packets[0], pack('V', crc32($fixture['payload']) ^ 1), 14, 4);
        $invalid_bzip[0] = substr_replace($packets[0], 'BAD', 18, 3);
        $truncated[0] = substr($packets[0], 0, 16);

        return [
            'decoded size mismatch' => [$wrong_size, 'Decompressed response length mismatch'],
            'CRC32 mismatch' => [$wrong_crc, 'CRC32 checksum mismatch'],
            'invalid bzip2 stream' => [$invalid_bzip, 'Unable to decompress Source response'],
            'missing fragment zero' => [array_slice($packets, 1), 'Missing first compressed Source fragment'],
            'missing middle fragment' => [[$packets[0], $packets[2]], null],
            'truncated compression metadata' => [$truncated, 'Unable to read length=4 from buffer'],
        ];
    }

    /**
     * @dataProvider malformedInfoReplies
     * @dataProvider invalidCompressedResponses
     */
    public function testMalformedRepliesKeepParseErrors(array $responses, $message = null)
    {
        $this->stub->challengeParseAndApply(new \GameQ\Buffer("\xFF\xFF\xFF\xFF\x41\x01%s\x04"));
        $this->assertSame([], $this->stub->getFollowUpPackets($responses));
        $this->stub->packetResponse($responses);
        $this->expectException(\GameQ\Exception\Protocol::class);
        if ($message !== null) {
            $this->expectExceptionMessage($message);
        }
        $this->stub->processResponse();
    }

    public function malformedInfoReplies()
    {
        return [
            'truncated header' => [["\xFF\xFF"]],
            'truncated challenge' => [["\xFF\xFF\xFF\xFF\x41\x01"]],
            'oversized challenge' => [["\xFF\xFF\xFF\xFF\x41\x01\x02\x03\x04\x05"]],
        ];
    }

    public function testChallengeFilteringKeepsErrors()
    {
        $player = "\xFF\xFF\xFF\xFF\x44\x00";
        $challenge = "\xFF\xFF\xFF\xFF\x41\x01\x02\x03\x04";
        $malformed = "\xFF\xFF\xFF\xFF\x41\x01";
        $this->assertSame(
            [\GameQ\Protocol::PACKET_DETAILS => \GameQ\Protocols\Source::A2S_INFO_REQUEST . "\x01\x02\x03\x04"],
            $this->stub->getFollowUpPackets([$player, $challenge])
        );
        $responses = $this->stub->filterConsumedResponses([$player, $challenge, $malformed]);
        $this->assertSame([$player, $malformed], $responses);
        $this->stub->packetResponse($responses);
        $this->expectException(\GameQ\Exception\Protocol::class);
        $this->stub->processResponse();
    }

    public function testUnconsumedChallengesKeepParseErrors()
    {
        $challenge = "\xFF\xFF\xFF\xFF\x41\x01\x02\x03\x04";
        $this->stub->challengeParseAndApply(new \GameQ\Buffer($challenge));
        $this->stub->packetResponse([$challenge]);
        $this->expectException(\GameQ\Exception\Protocol::class);
        $this->stub->processResponse();
    }

    /**
     * Test invalid packet type without debug
     */
    public function testInvalidPacketType()
    {
        // Read in a css source file
        $source = file_get_contents(sprintf('%s/Providers/Css/1_response.txt', __DIR__));

        // Change the first packet to some unknown header
        $source = str_replace("\xFF\xFF\xFF\xFFI", "\xFF\xFF\xFF\xFFX", $source);

        // Should show up as offline
        $testResult = $this->queryTest('127.0.0.1:27015', 'css', explode(PHP_EOL . '||' . PHP_EOL, $source), false);

        $this->assertFalse($testResult['gq_online']);
    }

    /**
     * Test for invalid packet type in response
     */
    public function testInvalidPacketTypeDebug()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage("GameQ\Protocols\Source::processResponse response type 'X' is not valid");

        // Read in a css source file
        $source = file_get_contents(sprintf('%s/Providers/Css/1_response.txt', __DIR__));

        // Change the first packet to some unknown header
        $source = str_replace("\xFF\xFF\xFF\xFFI", "\xFF\xFF\xFF\xFFX", $source);

        // Should fail out
        $this->queryTest('127.0.0.1:27015', 'css', explode(PHP_EOL . '||' . PHP_EOL, $source), true);
    }
}
