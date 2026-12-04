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

class Ets2 extends Base
{
    /**
     * @dataProvider loadData
     */
    public function testCapturedResponse($responses, $result)
    {
        $server = key($result);
        $actual = $this->queryTest($server, 'ets2', $responses);

        // The generator serializes non-UTF-8 rule values as null.
        $actual = json_decode(json_encode($actual, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR), true);
        $this->assertEqualsDelta($result[$server], $actual, 0.0000001);
    }
}
