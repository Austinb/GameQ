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

use GameQ\Exception\Protocol as ProtocolException;

class Factorio extends Base
{
    /**
     * @dataProvider loadData
     */
    public function testCapturedResponse($responses, $result)
    {
        $server = key($result);
        $this->assertEqualsDelta($result[$server], $this->queryTest($server, 'factorio', $responses), 0.0000001);
    }

    /**
     * @dataProvider playerLists
     */
    public function testPlayerLists($players, $expected)
    {
        $data = [
            'name' => 'Factory',
            'max_players' => 10,
            'has_password' => true,
            'application_version' => ['game_version' => '2.1.25', 'build_version' => 88022],
        ];
        if ($players !== null) {
            $data['players'] = $players;
        }
        $response = $this->response(200, json_encode($data));
        $server = new \GameQ\Server(['type' => 'factorio', 'host' => '127.0.0.1:34197']);
        $server->protocol()->packetResponse(str_split($response, 13));
        $result = $server->protocol()->processResponse();
        $result = (new \GameQ\Filters\Normalize())->apply($result, $server);

        $this->assertSame('Factory', $result['gq_hostname']);
        $this->assertSame(count($expected), $result['gq_numplayers']);
        $this->assertSame(10, $result['gq_maxplayers']);
        $this->assertTrue($result['gq_password']);
        $this->assertSame('2.1.25.88022', $result['version']);
        $this->assertSame($expected, array_column($result['players'], 'gq_name'));
    }

    public function playerLists()
    {
        return [
            'omitted' => [null, []],
            'empty' => [[], []],
            'populated' => [['Alice', 'Bob'], ['Alice', 'Bob']],
        ];
    }

    public function testRequestRoutingAndPendingResponse()
    {
        $server = new \GameQ\Server([
            'type' => 'factorio', 'host' => '127.0.0.1:34197', 'options' => ['query_port' => 34200],
        ]);
        $protocol = $server->protocol();
        $protocol->beforeSend($server);
        $this->assertSame(['multiplayer.factorio.com', 443], $protocol->getQueryTarget($server));
        $this->assertNotFalse(strpos(
            $protocol->getPacket(\GameQ\Protocol::PACKET_STATUS),
            'GET /get-game-details/127.0.0.1:34200 HTTP/1.0'
        ));
        $this->assertSame('127.0.0.1', $server->ip());
        $this->assertSame(34200, $server->portQuery());
        $response = $this->response(200, '{"name":"Factory","max_players":0,"has_password":false}');
        $this->assertTrue($protocol->hasPendingResponse([]));
        $this->assertTrue($protocol->hasPendingResponse([substr($response, 0, -1)]));
        $this->assertFalse($protocol->hasPendingResponse([$response]));
    }

    public function testUnlistedServerIsOffline()
    {
        $protocol = new \GameQ\Protocols\Factorio();
        $protocol->packetResponse([$this->response(404, '{"message":"no game for given host_address"}')]);
        $this->assertSame([], $protocol->processResponse());
    }

    /**
     * @dataProvider invalidResponses
     */
    public function testInvalidResponses($response)
    {
        $protocol = new \GameQ\Protocols\Factorio();
        $protocol->packetResponse([$response]);
        $this->expectException(ProtocolException::class);
        $protocol->processResponse();
    }

    public function invalidResponses()
    {
        return [
            ['HTTP/1.0 200 OK' . "\r\n\r\n" . '{'],
            [$this->response(503, '{"message":"unavailable"}')],
            [$this->response(404, '{"message":"unexpected"}')],
            [substr($this->response(200, '{"name":"Factory","max_players":0,"has_password":false}'), 0, -1)],
            [$this->response(200, '{"message":"not a server"}')],
            [$this->response(200, '{"name":"Factory","max_players":0,"has_password":false,"players":[1]}')],
            [$this->response(200, '{"name":"Factory","max_players":0,"has_password":false,'
                . '"application_version":{"game_version":[],"build_version":1}}')],
            ["HTTP/1.0 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n0\r\n\r\n"],
        ];
    }

    private function response($status, $body)
    {
        return "HTTP/1.0 $status Response\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body;
    }
}
