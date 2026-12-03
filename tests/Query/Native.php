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

namespace GameQ\Tests\Query;

use GameQ\Tests\TestBase;

/**
 * Class Native testing
 *
 * @package GameQ\Tests\Query
 */
class Native extends TestBase
{
    /**
     * Test writing data to a valid socket
     */
    public function testWrite()
    {
        $socket = fopen('php://temp', 'r+');
        $query = new \GameQ\Query\Native();
        $query->socket = $socket;

        $this->assertSame(4, $query->write('data'));

        fclose($socket);
    }

    /**
     * Test that a failed write returns false when warnings are handled
     */
    public function testWriteFailure()
    {
        $query = new \GameQ\Query\Native();
        $query->socket = fopen('php://temp', 'r');

        set_error_handler(function () {
            return true;
        });
        try {
            $result = $query->write('data');
        } finally {
            restore_error_handler();
            fclose($query->socket);
        }

        $this->assertFalse($result);
    }
}
