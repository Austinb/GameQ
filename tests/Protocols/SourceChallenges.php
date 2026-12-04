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

use GameQ\Buffer;
use GameQ\Protocol;
use GameQ\Protocols\Source as SourceProtocol;

class SourceChallenges extends Base
{
    /**
     * @dataProvider delayedSourceProtocols
     */
    public function testDelayedFirstReply($type)
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            $this->markTestSkipped('The local UDP fixture requires a POSIX shell.');
        }
        $process = proc_open(
            'exec ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/Fixtures/Source/UdpServer.php')
            . ' delayed-info ' . escapeshellarg(base64_encode('test')),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertTrue(is_resource($process), 'Unable to start the local A2S fixture.');

        try {
            fclose($pipes[0]);
            unset($pipes[0]);
            $address = $this->readFixtureLine($pipes[1]);
            $gameq = new \GameQ\GameQ();
            $gameq->setOption('timeout', 1);
            $gameq->addServer(['id' => 'fixture', 'type' => $type, 'host' => $address]);

            $result = $gameq->process()['fixture'];
            $this->assertTrue($result['gq_online']);
            $this->assertSame('A2S fixture', $result['gq_hostname']);
            $this->assertSame('de_dust2', $result['gq_mapname']);
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_terminate($process);
            proc_close($process);
        }
    }

    public function delayedSourceProtocols()
    {
        return [['tf2'], ['gmod']];
    }

    public function testSilentSourceRespectsQueryTimeout()
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            $this->markTestSkipped('The local UDP fixture requires a POSIX shell.');
        }
        $process = proc_open(
            'exec ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/Fixtures/Source/UdpServer.php')
            . ' silent-data ' . escapeshellarg(base64_encode('test')),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertTrue(is_resource($process), 'Unable to start the local A2S fixture.');

        try {
            fclose($pipes[0]);
            unset($pipes[0]);
            $address = $this->readFixtureLine($pipes[1]);
            $gameq = new \GameQ\GameQ();
            $gameq->setOption('timeout', 1);
            $gameq->addServer(['id' => 'fixture', 'type' => 'tf2', 'host' => $address]);

            $start = microtime(true);
            $result = $gameq->process()['fixture'];
            $elapsed = microtime(true) - $start;
            $this->assertFalse($result['gq_online']);
            $this->assertGreaterThanOrEqual(1, $elapsed);
            $this->assertLessThan(2, $elapsed);
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_terminate($process);
            proc_close($process);
        }
    }

    /**
     * @dataProvider reusableChallengeProtocols
     */
    public function testChallengeCanBeReplaced($class, array $challenges, array $expected)
    {
        $protocol = new $class();
        foreach ($challenges as $index => $response) {
            $protocol->challengeParseAndApply(new Buffer($response));
            $this->assertSame($expected[$index], $protocol->getPacket());
        }
    }

    public function reusableChallengeProtocols()
    {
        $tokens = ["%\xffAB", "\x01%s\x04", 'NEW!'];
        $sourceHeader = "\xff\xff\xff\xff";
        $source = new \GameQ\Protocols\Rust();
        $ffow = new \GameQ\Protocols\Ffow();
        $gamespy = new \GameQ\Protocols\Gamespy3();
        $sourceExpected = [];
        $ffowExpected = [];
        $gamespyExpected = [];
        $gamespyChallenges = [];
        foreach ($tokens as $token) {
            $sourcePackets = $source->getPacket();
            $sourcePackets[Protocol::PACKET_PLAYERS] = $sourceHeader . 'U' . $token;
            $sourcePackets[Protocol::PACKET_RULES] = $sourceHeader . 'V' . $token;
            $sourceExpected[] = $sourcePackets;

            $ffowPackets = $ffow->getPacket();
            $ffowPackets[Protocol::PACKET_PLAYERS] = $sourceHeader . 'U' . $token;
            $ffowPackets[Protocol::PACKET_RULES] = $sourceHeader . 'V' . $token;
            $ffowExpected[] = $ffowPackets;

            $gamespyPackets = $gamespy->getPacket();
            $gamespyPackets[Protocol::PACKET_ALL] = "\xfe\xfd\x00\x10\x20\x30\x40" . $token . "\xff\xff\xff\x01";
            $gamespyExpected[] = $gamespyPackets;
            $number = unpack('N', $token);
            $gamespyChallenges[] = "\x09\x10\x20\x30\x40" . $number[1] . "\x00";
        }

        return [
            'Rust' => [\GameQ\Protocols\Rust::class, array_map(function ($token) use ($sourceHeader) {
                return $sourceHeader . 'A' . $token;
            }, $tokens), $sourceExpected],
            'Frontlines' => [\GameQ\Protocols\Ffow::class, array_map(function ($token) use ($sourceHeader) {
                return $sourceHeader . "\xff" . $token;
            }, $tokens), $ffowExpected],
            'GameSpy 3' => [\GameQ\Protocols\Gamespy3::class, $gamespyChallenges, $gamespyExpected],
        ];
    }

    public function testOrdinaryChallengeIsRefreshed()
    {
        $protocol = new \GameQ\Protocols\Rust();
        $protocol->challengeParseAndApply(new Buffer("\xff\xff\xff\xff\x41old!"));
        $protocol->challengeParseAndApply(new Buffer("\xff\xff\xff\xff\x41new!"));
        $this->assertSame("\xff\xff\xff\xffUnew!", $protocol->getPacket(Protocol::PACKET_PLAYERS));
        $this->assertSame("\xff\xff\xff\xffVnew!", $protocol->getPacket(Protocol::PACKET_RULES));
    }

    /**
     * @dataProvider reusedQueryCases
     */
    public function testReusedGameQQueries($mode, $firstToken, array $secondRequests, $online, $players)
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            $this->markTestSkipped('The local UDP fixture requires a POSIX shell.');
        }
        $process = proc_open(
            'exec ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/Fixtures/Source/UdpServer.php')
            . ' ' . escapeshellarg($mode) . ' ' . escapeshellarg(base64_encode($firstToken)),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertTrue(is_resource($process), 'Unable to start the local A2S fixture.');

        try {
            fclose($pipes[0]);
            unset($pipes[0]);
            $address = $this->readFixtureLine($pipes[1]);
            $gameq = new \GameQ\GameQ();
            $gameq->setOption('timeout', 1);
            $gameq->setOption('stream_timeout', 100000);
            $gameq->addServer(['id' => 'fixture', 'type' => 'rust', 'host' => $address]);

            $first = $gameq->process()['fixture'];
            $this->assertTrue($first['gq_online']);
            $this->assertCount(1, $first['players']);
            $second = $gameq->process()['fixture'];

            $header = "\xff\xff\xff\xff";
            $requests = array_merge([
                $header . "V\x00\x00\x00\x00",
                SourceProtocol::A2S_INFO_REQUEST,
                $header . 'U' . $firstToken,
                $header . 'V' . $firstToken,
            ], $secondRequests);
            foreach ($requests as $expected) {
                $this->assertSame($expected, base64_decode($this->readFixtureLine($pipes[1]), true));
            }
            stream_set_blocking($pipes[1], false);
            $this->assertSame('', stream_get_contents($pipes[1]), 'Unexpected additional A2S request.');
            $this->assertSame($online, $second['gq_online']);
            $this->assertSame($players, !empty($second['players']));
            if ($online) {
                $this->assertSame('A2S fixture', $second['gq_hostname']);
            } else {
                $this->assertArrayNotHasKey('hostname', $second);
            }
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_terminate($process);
            proc_close($process);
        }
    }

    public function reusedQueryCases()
    {
        $header = "\xff\xff\xff\xff";
        $initial = [$header . "V\x00\x00\x00\x00", SourceProtocol::A2S_INFO_REQUEST];
        return [
            'rotating binary challenges' => [
                'reuse-rotating', "%\xffAB", array_merge($initial, [$header . "U\x05%s\x08", $header . "V\x05%s\x08"]),
                true, true,
            ],
            'second challenge times out' => ['reuse-no-challenge', 'old!', $initial, true, false],
            'second query is silent' => ['reuse-silent', 'old!', $initial, false, false],
        ];
    }

    private function readFixtureLine($pipe)
    {
        $read = [$pipe];
        $write = $except = null;
        $this->assertSame(1, stream_select($read, $write, $except, 5), 'Timed out waiting for the local A2S fixture.');
        $line = fgets($pipe);
        $this->assertNotSame(false, $line, 'The local A2S fixture closed its output unexpectedly.');
        return trim($line);
    }

    /**
     * @dataProvider challengeReplies
     */
    public function testFollowUpOnlyUnansweredRequests($protocol_class, array $responses, array $expected)
    {
        $protocol = new $protocol_class();
        $protocol->challengeParseAndApply(new Buffer("\xFF\xFF\xFF\xFF\x41old!"));
        $packets = $protocol->getPacket();

        $this->assertSame($expected, $protocol->getFollowUpPackets($responses));
        $this->assertSame($packets, $protocol->getPacket(), 'Follow-ups must not rewrite the initial request templates.');
    }

    public function challengeReplies()
    {
        $compressed = require __DIR__ . '/Fixtures/Source/CompressedRules.php';
        $header = "\xFF\xFF\xFF\xFF";
        $token = "\x05%s\x08";
        $replies = [
            $header . "I\x11A2S fixture\x00de_dust2\x00cstrike\x00Counter-Strike\x00"
                . pack('vCCC', 10, 1, 16, 0) . "dw\x00\x01v\x00",
            $header . "D\x00",
            $header . "E\x00\x00",
        ];
        $requests = [
            Protocol::PACKET_DETAILS => SourceProtocol::A2S_INFO_REQUEST . $token,
            Protocol::PACKET_PLAYERS => $header . 'U' . $token,
            Protocol::PACKET_RULES => $header . 'V' . $token,
        ];
        $cases = [];
        for ($mask = 0; $mask < 8; ++$mask) {
            $responses = [$header . 'Aold!', $header . 'A' . $token];
            $expected = $requests;
            foreach (array_keys($requests) as $index => $type) {
                if ($mask & (1 << $index)) {
                    $responses[] = $replies[$index];
                    unset($expected[$type]);
                }
            }
            $cases['completed reply mask ' . $mask] = [SourceProtocol::class, $responses, $expected];
        }
        $cases['silence alone does not resend players or rules'] = [SourceProtocol::class, [$replies[0]], []];
        $cases['compressed rules already answered'] = [
            SourceProtocol::class,
            array_merge([$header . 'A' . $token, $replies[0]], array_reverse($compressed['packets'])),
            [Protocol::PACKET_PLAYERS => $requests[Protocol::PACKET_PLAYERS]],
        ];
        $cases['legacy WON requests are not A2S requests'] = [
            \GameQ\Protocols\Won::class, [$header . 'A' . $token], [],
        ];

        return $cases;
    }
}
