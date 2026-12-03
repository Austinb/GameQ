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
        \GameQ\Protocol::PACKET_DETAILS   => "\xFF\xFF\xFF\xFFTSource Engine Query\x00%s",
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
        $packets[\GameQ\Protocol::PACKET_DETAILS] = "\xFF\xFF\xFF\xFFTSource Engine Query\x00test";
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
        $packets[\GameQ\Protocol::PACKET_DETAILS] = "\xFF\xFF\xFF\xFFTSource Engine Query\x00%s";
        $packets[\GameQ\Protocol::PACKET_PLAYERS] = "\xFF\xFF\xFF\xFF\x55%s";
        $packets[\GameQ\Protocol::PACKET_RULES] = "\xFF\xFF\xFF\xFF\x56%s";

        // Create a fake buffer
        $challenge_buffer = new \GameQ\Buffer("\xFF\xFF\xFF\xFF\xFFtest");

        $this->stub->challengeParseAndApply($challenge_buffer);
        $this->assertEquals($packets, $this->stub->getPacket());
    }

    public function testInfoFallbackPreservesTemplates()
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
                \GameQ\Protocol::PACKET_DETAILS => $info . $challenge,
                \GameQ\Protocol::PACKET_PLAYERS => "\xFF\xFF\xFF\xFF\x55" . $challenge,
                \GameQ\Protocol::PACKET_RULES => "\xFF\xFF\xFF\xFF\x56" . $challenge,
            ],
            $this->stub->getPacket('!' . \GameQ\Protocol::PACKET_CHALLENGE)
        );
    }

    /**
     * @dataProvider infoChallengeModes
     */
    public function testInfoQueryChallengeHandling($mode)
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            $this->markTestSkipped('The local UDP fixture requires a POSIX shell.');
        }
        $challenge = "\x01%s\x04";
        $process = proc_open(
            'exec ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/Fixtures/Source/UdpServer.php')
            . ' ' . escapeshellarg($mode) . ' ' . escapeshellarg(base64_encode($challenge)),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertTrue(is_resource($process), 'Unable to start the local A2S fixture.');

        try {
            fclose($pipes[0]);
            unset($pipes[0]);
            stream_set_timeout($pipes[1], 5);
            $address = trim((string)fgets($pipes[1]));
            $this->assertNotSame('', $address, 'Local A2S fixture did not become ready.');

            $gameq = new \GameQ\GameQ();
            $gameq->setOption('debug', true);
            $gameq->setOption('timeout', 1);
            $gameq->setOption('stream_timeout', 100000);
            $gameq->removeFilter('normalize');
            $gameq->addServer(['id' => 'fixture', 'type' => 'cs16', 'host' => $address]);
            $results = $gameq->process();

            $expected = "\xFF\xFF\xFF\xFF\x54Source Engine Query\x00";
            if ($mode !== 'no-challenge') {
                $expected .= $challenge;
            }
            $request = base64_decode(trim((string)fgets($pipes[1])), true);
            $this->assertSame($expected, $request);
            if (in_array($mode, ['reunion', 'no-info', 'retry-challenge'], true)) {
                $read = [$pipes[1]];
                $write = $except = null;
                $this->assertSame(1, stream_select($read, $write, $except, 1), 'Expected a plain INFO retry.');
                $retry = base64_decode(trim((string)fgets($pipes[1])), true);
                $this->assertSame("\xFF\xFF\xFF\xFF\x54Source Engine Query\x00", $retry);
            }
            stream_set_blocking($pipes[1], false);
            $this->assertSame('', stream_get_contents($pipes[1]), 'INFO must not be retried more than once.');
            $this->assertTrue($results['fixture']['gq_online']);
            if (in_array($mode, ['no-info', 'retry-challenge'], true)) {
                $this->assertArrayNotHasKey('hostname', $results['fixture']);
            } else {
                $this->assertSame('A2S fixture', $results['fixture']['hostname']);
            }
            $this->assertSame(1, $results['fixture']['num_players']);

            if ($mode !== 'no-challenge') {
                $this->assertCount(1, $results['fixture']['players']);
                $this->assertSame(0, $results['fixture']['num_rules']);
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
        return [
            'preliminary challenge unanswered' => ['no-challenge'],
            'authenticated INFO required' => ['challenge'],
            'Reunion rejects challenged INFO' => ['reunion'],
            'INFO retries are bounded' => ['no-info'],
            'authenticated server rechallenges the plain retry' => ['retry-challenge'],
        ];
    }

    /**
     * @dataProvider infoResponseFraming
     */
    public function testInfoRetryRespectsResponseFraming($protocol_class, array $responses)
    {
        $protocol = new $protocol_class();
        $protocol->challengeParseAndApply(new \GameQ\Buffer("\xFF\xFF\xFF\xFF\x41\x01%s\x04"));
        $packets = $protocol->getPacket();
        $this->assertSame([], $protocol->getRetryPackets($responses));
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
            'split GoldSource INFO' => [\GameQ\Protocols\Cs16::class, [
                $split . "\x02" . substr($gold, 0, 30),
                $split . "\x12" . substr($gold, 30),
            ]],
        ];
    }

    public function testMalformedRepliesKeepParseErrors()
    {
        $this->stub->challengeParseAndApply(new \GameQ\Buffer("\xFF\xFF\xFF\xFF\x41\x01%s\x04"));
        $responses = ["\xFF\xFF"];
        $this->assertSame([], $this->stub->getRetryPackets($responses));
        $this->stub->packetResponse($responses);
        $this->expectException(\GameQ\Exception\Protocol::class);
        $this->stub->processResponse();
    }

    public function testRetryChallengeFilteringKeepsErrors()
    {
        $player = "\xFF\xFF\xFF\xFF\x44\x00";
        $challenge = "\xFF\xFF\xFF\xFF\x41\x01\x02\x03\x04";
        $malformed = "\xFF\xFF\xFF\xFF\x41\x01";
        $responses = $this->stub->filterRetryResponses([$player, $challenge, $malformed]);
        $this->assertSame([$player, $malformed], $responses);
        $this->stub->packetResponse($responses);
        $this->expectException(\GameQ\Exception\Protocol::class);
        $this->stub->processResponse();
    }

    public function testInitialChallengesKeepParseErrors()
    {
        $challenge = "\xFF\xFF\xFF\xFF\x41\x01\x02\x03\x04";
        $this->stub->challengeParseAndApply(new \GameQ\Buffer($challenge));
        $this->assertSame([], $this->stub->getRetryPackets([$challenge]));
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
