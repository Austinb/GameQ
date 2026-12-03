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

class Scum extends Base
{
    /**
     * @dataProvider loadData
     */
    public function testResponses($responses, $result)
    {
        $server = key($result);
        $actual = $this->queryTest($server, 'scum', $responses, true, ['master_server' => '127.0.0.1']);

        $this->assertEqualsDelta($result[$server], $actual, 0.000000001);
        $this->assertGreaterThan(0, $actual['numplayers']);
        $this->assertSame('steam://connect/' . $server . '/', $actual['gq_joinlink']);
    }

    public function testShortRecord()
    {
        $result = $this->queryTest(
            '51.222.108.174:7002',
            'scum',
            $this->masterResponse(),
            true,
            ['master_server' => '127.0.0.1']
        );

        $this->assertSame('short', $result['record_format']);
        $this->assertSame('3rd life scum server', $result['hostname']);
        $this->assertSame(0, $result['numplayers']);
        $this->assertSame(10, $result['maxplayers']);
        $this->assertSame('1.3.2.2.137892', $result['version']);
        $this->assertTrue($result['gq_online']);
    }

    public function testAbsentServerIsOffline()
    {
        $result = $this->queryTest(
            '203.0.113.1:7002',
            'scum',
            $this->masterResponse(),
            true,
            ['master_server' => '127.0.0.1']
        );

        $this->assertFalse($result['gq_online']);
        $this->assertSame('203.0.113.1', $result['gq_address']);
        $this->assertSame('steam://connect/203.0.113.1:7002/', $result['gq_joinlink']);
        $this->assertSame(7002, $result['gq_port_query']);
    }

    public function testTruncatedMasterResponse()
    {
        $server = new \GameQ\Server([
            'type' => 'scum',
            'host' => '139.28.17.146:7002',
            'options' => ['master_server' => '127.0.0.1'],
        ]);
        $protocol = $server->protocol();
        $protocol->beforeSend($server);
        $protocol->packetResponse([substr(implode('', $this->masterResponse()), 0, -1)]);

        $this->expectException(\GameQ\Exception\Protocol::class);
        $this->expectExceptionMessage('Incomplete SCUM master response.');
        $protocol->processResponse();
    }

    public function testInvalidRecordBoundary()
    {
        $server = new \GameQ\Server([
            'type' => 'scum',
            'host' => '139.28.17.146:7002',
            'options' => ['master_server' => '127.0.0.1'],
        ]);
        $protocol = $server->protocol();
        $protocol->beforeSend($server);
        $protocol->packetResponse([pack('V', 30) . str_repeat("\x00", 30)]);

        $this->expectException(\GameQ\Exception\Protocol::class);
        $this->expectExceptionMessage('Invalid SCUM master record.');
        $protocol->processResponse();
    }

    protected function masterResponse()
    {
        return explode(
            PHP_EOL . '||' . PHP_EOL,
            file_get_contents(__DIR__ . '/Providers/Scum/1_response.txt')
        );
    }
}
