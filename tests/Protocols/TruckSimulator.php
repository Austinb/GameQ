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

class TruckSimulator extends Base
{
    /**
     * @dataProvider games
     */
    public function testServerQuery($type, $name)
    {
        $server = new \GameQ\Server(['type' => $type, 'host' => '127.0.0.1:27015']);
        $this->assertSame(27016, $server->portQuery());
        $shifted = new \GameQ\Server(['type' => $type, 'host' => '127.0.0.1:3000']);
        $this->assertSame(3001, $shifted->portQuery());

        $response = "\xFF\xFF\xFF\xFFI\x11Convoy\x00/map/test.mbd\x00game\x00"
            . $name . "\x00" . pack('vCCC', 0, 3, 8, 0) . "dl\x00\x01v\x00";
        $result = $this->queryTest('127.0.0.1:27015', $type, [$response], true);
        $result = (new \GameQ\Filters\Normalize())->apply($result, $server);

        $this->assertTrue($result['gq_online']);
        $this->assertSame($type, $result['gq_type']);
        $this->assertSame($name, $result['gq_name']);
        $this->assertSame('source', $result['gq_protocol']);
        $this->assertSame('Convoy', $result['gq_hostname']);
        $this->assertSame('/map/test.mbd', $result['gq_mapname']);
        $this->assertSame(3, $result['gq_numplayers']);
        $this->assertSame(8, $result['gq_maxplayers']);
        $this->assertSame(27016, $result['gq_port_query']);

        $custom = new \GameQ\Server([
            'type' => $type,
            'host' => '127.0.0.1:3000',
            'options' => ['query_port' => 4000],
        ]);
        $this->assertSame(4000, $custom->portQuery());
    }

    public function games()
    {
        return [
            ['ets2', 'Euro Truck Simulator 2'],
            ['ats', 'American Truck Simulator'],
        ];
    }
}
