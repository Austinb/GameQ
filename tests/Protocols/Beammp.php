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
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Lesser General Public License for more details.
 *
 * You should have received a copy of the GNU Lesser General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

namespace GameQ\Tests\Protocols;

class Beammp extends Base
{
    /**
     * @after
     */
    public function clearBackendCache()
    {
        \GameQ\Protocols\Beammp::$backendResult = [];
    }

    /**
     * @dataProvider loadData
     */
    public function testResponses($responses, $result)
    {
        $record = json_decode(implode('', $responses), true);
        \GameQ\Protocols\Beammp::$backendResult = [$record];
        $server = key($result);
        $actual = $this->queryTest($server, 'beammp', $responses, true);

        $this->assertEqualsDelta($result[$server], $actual, 0.000000001);
        $this->assertGreaterThan(0, $actual['players_count']);
        $this->assertSame($actual['players_count'], count($actual['players_list']));
        $this->assertSame($record['players'], $actual['players_count']);
    }

    /**
     * @dataProvider loadData
     */
    public function testResponseCapture($responses, $result)
    {
        \GameQ\Protocols\Beammp::$backendResult = [json_decode(implode('', $responses), true)];
        $server = new \GameQ\Server(['type' => 'beammp', 'host' => key($result)]);
        $protocol = $server->protocol();
        $protocol->beforeSend($server);

        $this->assertSame($responses, $protocol->packetResponse());
    }

    public function testAbsentServerIsOffline()
    {
        $response = file_get_contents(__DIR__ . '/Providers/Beammp/1_response.txt');
        \GameQ\Protocols\Beammp::$backendResult = [json_decode($response, true)];
        $result = $this->queryTest('203.0.113.1:30814', 'beammp', [], true);

        $this->assertFalse($result['gq_online']);
        $this->assertSame('203.0.113.1', $result['gq_address']);
    }

    public function testInvalidServerResponse()
    {
        $protocol = new \GameQ\Protocols\Beammp();
        $protocol->packetResponse(['not JSON']);

        $this->expectException(\GameQ\Exception\Protocol::class);
        $this->expectExceptionMessage('Invalid BeamMP server response.');
        $protocol->processResponse();
    }
}
