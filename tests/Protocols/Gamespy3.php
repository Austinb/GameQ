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

class Gamespy3 extends Base
{
    /**
     * Holds stub on setup
     *
     * @var \GameQ\Protocols\Gamespy3
     */
    protected $stub;

    /**
     * Holds the expected packets for this protocol class
     *
     * @var array
     */
    protected $packets = [
        \GameQ\Protocol::PACKET_CHALLENGE => "\xFE\xFD\x09\x10\x20\x30\x40",
        \GameQ\Protocol::PACKET_ALL       => "\xFE\xFD\x00\x10\x20\x30\x40%s\xFF\xFF\xFF\x01",
    ];

    /**
     * Setup
     *
     * @before
     */
    public function customSetUp()
    {
        // Create the stub class
        $this->stub = new \GameQ\Protocols\Gamespy3();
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

        //09102030403000

        // Set what the packets should look like
        $packets[\GameQ\Protocol::PACKET_ALL] = "\xfe\xfd\x00\x10\x20\x30\x40\xd7\x13\xb1\x5f\xff\xff\xff\x01";

        // Create a fake buffer
        $challenge_buffer = new \GameQ\Buffer("\x09\x10\x20\x30\x40\x2d\x36\x38\x36\x35\x37\x35\x32\x36\x35\x00");

        // Apply the challenge
        $this->stub->challengeParseAndApply($challenge_buffer);

        $this->assertEquals($packets, $this->stub->getPacket());
    }

    /**
     * @dataProvider splitDetails
     */
    public function testSplitDetails(array $payloads, array $expected)
    {
        $result = $this->queryTest('127.0.0.1:16567', 'bf2', array_reverse($this->splitPackets($payloads)));
        foreach ($expected as $key => $value) {
            $this->assertArrayHasKey($key, $result);
            $this->assertSame($value, $result[$key]);
        }
        $this->assertArrayNotHasKey('bf2_sponsorlo', $result);
        $this->assertArrayNotHasKey('bf2_comm', $result);
    }

    public function splitDetails()
    {
        return [
            'reported empty value' => [
                [
                    "hostname\x00fixture\x00bf2_sponsorlo\x00",
                    "bf2_sponsorlogo_url\x00\x00bf2_communitylogo_url\x00example\x00",
                ],
                ['hostname' => 'fixture', 'bf2_sponsorlogo_url' => '', 'bf2_communitylogo_url' => 'example'],
            ],
            'details followed by players' => [
                [
                    "hostname\x00fixture\x00bf2_sponsorlo\x00",
                    "bf2_sponsorlogo_url\x00example\x00mapname\x00track\x00\x00\x01player_\x00\x00Alice\x00\x00",
                ],
                ['hostname' => 'fixture', 'bf2_sponsorlogo_url' => 'example', 'mapname' => 'track'],
            ],
        ];
    }

    public function testSplitPlayerField()
    {
        $payloads = [
            "hostname\x00fixture\x00mapname\x00track\x00\x00\x01player_\x00\x00Alice\x00Bob\x00\x00AIBot\x00",
            "AIBot_\x00\x000\x001\x00\x00",
        ];
        $raw = $this->queryTest('127.0.0.1:16567', 'bf2', $this->splitPackets($payloads));
        $server = new \GameQ\Server(['type' => 'bf2', 'host' => '127.0.0.1:16567']);
        $result = (new \GameQ\Filters\Normalize())->apply($raw, $server);

        $this->assertSame('fixture', $result['gq_hostname']);
        $this->assertSame('track', $result['gq_mapname']);
        $this->assertSame('Alice', $result['players'][0]['gq_name']);
        $this->assertSame('0', $result['players'][0]['AIBot']);
        $this->assertSame('1', $result['players'][1]['AIBot']);
        $this->assertArrayNotHasKey("AIBot\x00AIBot", $result['players'][0]);
    }

    public function testSplitTeamFieldWithSectionMarker()
    {
        $payloads = [
            "hostname\x00fixture\x00\x00\x01player_\x00\x00Alice\x00\x00\x02team\x00",
            "team_t\x00\x00Blue\x00\x00",
        ];
        $result = $this->queryTest('127.0.0.1:16567', 'bf2', $this->splitPackets($payloads));
        $this->assertSame([['team' => 'Blue']], $result['teams']);
        $this->assertSame([['player' => 'Alice']], $result['players']);
    }

    /**
     * @dataProvider legitimateBoundaries
     */
    public function testLegitimateBoundaryValues(array $payloads, array $expected)
    {
        $result = $this->queryTest('127.0.0.1:16567', 'bf2', $this->splitPackets($payloads));
        foreach ($expected as $key => $value) {
            $this->assertSame($value, $result[$key]);
        }
    }

    public function legitimateBoundaries()
    {
        return [
            'detail value is a prefix of the next key' => [
                ["hostname\x00map\x00", "mapname\x00track\x00"],
                ['hostname' => 'map', 'mapname' => 'track'],
            ],
            'player value is a prefix of the next field' => [
                [
                    "hostname\x00fixture\x00\x00\x01player_\x00\x00score\x00",
                    "score_\x00Bob\x00\x00score_\x00\x007\x008\x009\x00\x00",
                ],
                [
                    'players' => [
                        ['player' => 'score', 'score' => '7'],
                        ['player' => 'score_', 'score' => '8'],
                        ['player' => 'Bob', 'score' => '9'],
                    ],
                ],
            ],
            'detail value begins with its key' => [
                ["hostname\x00fixture\x00map\x00", "mapname\x00next\x00value\x00"],
                ['hostname' => 'fixture', 'map' => 'mapname', 'next' => 'value'],
            ],
            'next detail key appeared in an earlier value' => [
                ["hostname\x00mapname\x00", "mapname\x00track\x00"],
                ['hostname' => 'mapname', 'mapname' => 'track'],
            ],
            'next player header appeared in an earlier value' => [
                [
                    "hostname\x00fixture\x00\x00\x01player_\x00\x00score_\x00Bob\x00\x00",
                    "score_\x00\x007\x008\x00\x00",
                ],
                ['players' => [['player' => 'score_', 'score' => '7'], ['player' => 'Bob', 'score' => '8']]],
            ],
        ];
    }

    public function testContinuationPreservesFieldName()
    {
        $payloads = [
            "hostname\x00fixture\x00\x00\x01player_\x00\x00Alice\x00pa\x00",
            "player_\x00\x01paulplayer_\x00Bob\x00\x00",
        ];
        $result = $this->queryTest('127.0.0.1:16567', 'bf2', $this->splitPackets($payloads));
        $this->assertSame(
            [['player' => 'Alice'], ['player' => 'paulplayer_'], ['player' => 'Bob']],
            $result['players']
        );
    }

    private function splitPackets(array $payloads)
    {
        $packets = [];
        $last = count($payloads) - 1;
        foreach ($payloads as $index => $payload) {
            $packets[] = "\x00\x10\x20\x30\x40splitnum\x00"
                . chr($index | ($index === $last ? 0x80 : 0)) . "\x00" . $payload;
        }

        return $packets;
    }
}
