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

class Armareforger extends Base
{
    public function testJoinLink()
    {
        $server = new \GameQ\Server(['type' => 'armareforger', 'host' => '127.0.0.1:2001']);
        $this->assertNull($server->getJoinLink());
    }

    /**
     * @dataProvider loadData
     */
    public function testResponses($responses, $result)
    {
        $server = key($result);
        $testResult = $this->queryTest(
            $server,
            'armareforger',
            $responses,
            false,
            ['query_port' => $result[$server]['gq_port_query']]
        );

        $this->assertEqualsDelta($result[$server], $testResult, 0.0000001);
    }

    public function testQueryPorts()
    {
        $server = new \GameQ\Server(['type' => 'armareforger', 'host' => '127.0.0.1:2001']);
        $this->assertSame(2001, $server->portClient());
        $this->assertSame(17777, $server->portQuery());

        $server = new \GameQ\Server(['type' => 'armareforger', 'host' => '127.0.0.1:3000']);
        $this->assertSame(17777, $server->portQuery());

        $server = new \GameQ\Server([
            'type' => 'armareforger',
            'host' => '127.0.0.1:2001',
            'options' => ['query_port' => 3023],
        ]);
        $this->assertSame(3023, $server->portQuery());
    }

    public function testDirectRulesResponseEnablesQueries()
    {
        $protocol = new \GameQ\Protocols\Armareforger();
        $protocol->challengeParseAndApply(new \GameQ\Buffer("\xFF\xFF\xFF\xFFE\x00\x00"));
        $packets = $protocol->getPacket('!' . \GameQ\Protocol::PACKET_CHALLENGE);

        $this->assertArrayNotHasKey('players', $packets);
        $this->assertSame("\xFF\xFF\xFF\xFFV\x00\x00\x00\x00", $packets['rules']);
    }

    public function testChallengeResponseIsStillApplied()
    {
        $protocol = new \GameQ\Protocols\Armareforger();
        $protocol->challengeParseAndApply(new \GameQ\Buffer("\xFF\xFF\xFF\xFFAabcd"));
        $packets = $protocol->getPacket('!' . \GameQ\Protocol::PACKET_CHALLENGE);

        $this->assertArrayNotHasKey('players', $packets);
        $this->assertSame("\xFF\xFF\xFF\xFFVabcd", $packets['rules']);
    }

    public function testInfoWithoutAdvertisedPort()
    {
        $protocol = new \GameQ\Protocols\Armareforger();
        $protocol->packetResponse([
            "\xFF\xFF\xFF\xFFI\x11Fixture\x00Everon\x00\x00Reforger\x00"
            . pack('vCCC', 0, 0, 16, 0) . "dl\x00\x01v\x00",
        ]);
        $this->assertArrayNotHasKey('port', $protocol->processResponse());
    }

    /**
     * @dataProvider responseOrder
     */
    public function testInfoAndRulesResponses(array $responses)
    {
        $server = new \GameQ\Server(['type' => 'armareforger', 'host' => '127.0.0.1:2001']);
        $server->protocol()->packetResponse($responses);
        $result = $server->protocol()->processResponse();
        $result = (new \GameQ\Filters\Normalize())->apply($result, $server);

        $this->assertSame('Fixture Reforger', $result['gq_hostname']);
        $this->assertSame('Everon', $result['gq_mapname']);
        $this->assertSame(120, $result['gq_numplayers']);
        $this->assertSame(128, $result['gq_maxplayers']);
        $this->assertSame(17777, $result['port']);
        $this->assertSame([], $result['players']);
        if (count($responses) === 2) {
            $this->assertSame(0, $result['num_rules']);
        }
    }

    public function responseOrder()
    {
        $info = "\xFF\xFF\xFF\xFFI\x11Fixture Reforger\x00Everon\x00\x00Reforger\x00"
            . pack('vCCC', 0, 120, 128, 0) . "dl\x00\x01v\x00\x80" . pack('n', 17777);
        $rules = "\xFF\xFF\xFF\xFFE\x00\x00";

        return [
            'info only' => [[$info]],
            'info first' => [[$info, $rules]],
            'info last' => [[$rules, $info]],
        ];
    }
}
