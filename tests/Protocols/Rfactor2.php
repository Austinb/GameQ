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

/**
 * Test Class for rFactor2
 *
 * @package GameQ\Tests\Protocols
 */
class Rfactor2 extends Base
{
    /**
     * Test responses for rFactor2
     *
     * @dataProvider loadData
     *
     * @param $responses
     * @param $result
     */
    public function testResponses($responses, $result)
    {
        // Pull the first key off the array this is the server ip:port
        $server = key($result);

        $testResult = $this->queryTest(
            $server,
            'rfactor2',
            $responses,
            false,
            ['query_port' => $result[$server]['gq_port_query']]
        );

        $this->assertEquals($result[$server], $testResult);
    }

    /**
     * @dataProvider protocolNames
     */
    public function testClientAndExplicitQueryPorts($type, $name)
    {
        $server = new \GameQ\Server(['type' => $type, 'host' => '127.0.0.1:64297']);
        $this->assertSame(64299, $server->portQuery());
        $this->assertSame($type, (string)$server->protocol());
        $this->assertSame($name, $server->protocol()->nameLong());

        $server = new \GameQ\Server([
            'type' => $type,
            'host' => '127.0.0.1:64297',
            'options' => ['query_port' => 27015],
        ]);
        $this->assertSame(27015, $server->portQuery());

        $server = new \GameQ\Server([
            'type' => $type,
            'host' => '127.0.0.1:64299',
            'options' => ['query_port' => 64299],
        ]);
        $this->assertSame(64299, $server->portQuery());
    }

    /**
     * @dataProvider protocolNames
     */
    public function testNormalizedResponse($type, $name)
    {
        $host = '85.93.88.202:20010';
        $responses = explode(
            PHP_EOL . '||' . PHP_EOL,
            file_get_contents(__DIR__ . '/Providers/Rf2/1_response.txt')
        );
        $raw = $this->queryTest($host, $type, $responses);
        $server = new \GameQ\Server(['type' => $type, 'host' => $host]);
        $result = (new \GameQ\Filters\Normalize())->apply($raw, $server);

        $this->assertTrue($result['gq_online']);
        $this->assertSame(20012, $result['gq_port_query']);
        $this->assertSame($type, $result['gq_type']);
        $this->assertSame($name, $result['gq_name']);
        $this->assertSame($result['hostname'], $result['gq_hostname']);
        $this->assertSame($result['map'], $result['gq_mapname']);
        $this->assertSame($result['num_players'], $result['gq_numplayers']);
        $this->assertSame($result['max_players'], $result['gq_maxplayers']);
        $this->assertSame($result['players'][0]['name'], $result['players'][0]['gq_name']);
    }

    public function protocolNames()
    {
        return [
            ['rf2', 'rFactor 2'],
            ['rfactor2', 'rFactor2'],
        ];
    }
}
