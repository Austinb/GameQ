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

class Cs2 extends Base
{
    /**
     * @dataProvider loadData
     */
    public function testResponses($responses, $result)
    {
        $server = key($result);
        $actual = $this->queryTest($server, 'cs2', $responses, true);

        $this->assertEqualsDelta($result[$server], $actual, 0.000000001);
        $this->assertGreaterThan(0, $actual['num_players']);
    }

    /**
     * @dataProvider loadData
     */
    public function testCsgoRemainsCompatible($responses, $result)
    {
        $server = key($result);
        $expected = $result[$server];
        $expected['gq_type'] = 'csgo';
        $expected['gq_name'] = 'Counter-Strike: Global Offensive';

        $this->assertEqualsDelta(
            $expected,
            $this->queryTest($server, 'csgo', $responses, true),
            0.000000001
        );
    }
}
