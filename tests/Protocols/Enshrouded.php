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

class Enshrouded extends Base
{
    public function loadData()
    {
        $providers = parent::loadData();
        foreach ($providers as &$provider) {
            if (count($provider[0]) === 1) {
                $provider[0] = preg_split('/\r?\n\|\|\r?\n/', $provider[0][0]);
            }
        }

        return $providers;
    }

    /**
     * @dataProvider loadData
     */
    public function testCapturedResponse($responses, $result)
    {
        $server = key($result);
        $actual = $this->queryTest(
            $server,
            'enshrouded',
            $responses,
            false,
            ['query_port' => $result[$server]['gq_port_query']]
        );
        $this->assertEqualsDelta($result[$server], $actual, 0.0000001);

        $server = new \GameQ\Server(['type' => 'enshrouded', 'host' => $server]);
        $normalized = (new \GameQ\Filters\Normalize())->apply($actual, $server);
        $this->assertSame($actual['hostname'], $normalized['gq_hostname']);
        $this->assertSame($actual['num_players'], $normalized['gq_numplayers']);
        $this->assertSame($actual['max_players'], $normalized['gq_maxplayers']);
    }

    public function testPopulatedCapturedPlayers()
    {
        $server = new \GameQ\Server(['type' => 'enshrouded', 'host' => '127.0.0.1:15100']);
        $packets = file_get_contents(__DIR__ . '/Providers/Enshrouded/2_response.txt');
        $server->protocol()->packetResponse(preg_split('/\r?\n\|\|\r?\n/', $packets));
        $result = $server->protocol()->processResponse();
        $result = (new \GameQ\Filters\Normalize())->apply($result, $server);

        $this->assertSame(4, $result['gq_numplayers']);
        $this->assertCount(4, $result['players']);
        foreach ($result['players'] as $player) {
            $this->assertSame('', $player['gq_name']);
            $this->assertSame(0, $player['id']);
            $this->assertGreaterThan(0, $player['time']);
        }
    }

    public function testQueryPorts()
    {
        $server = new \GameQ\Server(['type' => 'enshrouded', 'host' => '127.0.0.1:15636']);
        $this->assertSame(15636, $server->portClient());
        $this->assertSame(15637, $server->portQuery());

        $server = new \GameQ\Server([
            'type' => 'enshrouded',
            'host' => '127.0.0.1:20000',
            'options' => ['query_port' => 30000],
        ]);
        $this->assertSame(20000, $server->portClient());
        $this->assertSame(30000, $server->portQuery());
    }
}
