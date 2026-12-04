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
    public function testCompletedReadDoesNotStopPeers()
    {
        $pairs = [];
        try {
            for ($index = 0; $index < 2; $index++) {
                $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                if ($pair === false) {
                    $this->markTestSkipped('Socket pairs are not available.');
                }
                $pairs[] = $pair;
                stream_set_blocking($pair[0], false);
            }
            fwrite($pairs[0][1], 'complete');
            $protocol = $this->getMockBuilder('\GameQ\Protocols\Css')
                ->setMethods(['isResponseComplete'])->getMock();
            $protocol->method('isResponseComplete')->willReturnCallback(function (array $responses) use ($pairs) {
                fwrite($pairs[0][1], 'ignored');
                fwrite($pairs[1][1], 'peer');

                return $responses === ['complete'];
            });
            $complete = new \GameQ\Query\Native();
            $complete->socket = $pairs[0][0];
            $ordinary = new \GameQ\Query\Native();
            $ordinary->socket = $pairs[1][0];
            $responses = $complete->getResponses([
                (int)$complete->socket => ['socket' => $complete, 'protocol' => $protocol],
                (int)$ordinary->socket => ['socket' => $ordinary, 'protocol' => new \GameQ\Protocols\Css()],
            ], 1, 10000);

            $this->assertSame(['complete'], $responses[(int)$complete->socket]);
            $this->assertSame(['peer'], $responses[(int)$ordinary->socket]);
        } finally {
            foreach ($pairs as $pair) {
                foreach ($pair as $socket) {
                    fclose($socket);
                }
            }
        }
    }

    public function testPendingReadDoesNotExtendPeers()
    {
        $pairs = [];
        try {
            for ($index = 0; $index < 2; $index++) {
                $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                if ($pair === false) {
                    $this->markTestSkipped('Socket pairs are not available.');
                }
                $pairs[] = $pair;
                stream_set_blocking($pair[0], false);
                fwrite($pair[1], 'first');
            }
            $protocol = $this->getMockBuilder('\GameQ\Protocols\Tshock')
                ->setMethods(['hasPendingResponse'])->getMock();
            $protocol->method('hasPendingResponse')->willReturnCallback(function (array $responses) use ($pairs) {
                if ($responses === ['first']) {
                    fwrite($pairs[0][1], 'late');
                    fwrite($pairs[1][1], 'late');

                    return true;
                }

                return false;
            });
            $pending = new \GameQ\Query\Native();
            $pending->socket = $pairs[0][0];
            $ordinary = new \GameQ\Query\Native();
            $ordinary->socket = $pairs[1][0];
            $responses = $pending->getResponses([
                (int)$pending->socket => ['socket' => $pending, 'protocol' => $protocol],
                (int)$ordinary->socket => ['socket' => $ordinary, 'protocol' => new \GameQ\Protocols\Css()],
            ], 1, 10000);

            $this->assertSame(['first', 'late'], $responses[(int)$pending->socket]);
            $this->assertSame(['first'], $responses[(int)$ordinary->socket]);
        } finally {
            foreach ($pairs as $pair) {
                foreach ($pair as $socket) {
                    fclose($socket);
                }
            }
        }
    }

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
     * Test that a failed write does not report any bytes written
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

        $this->assertTrue($result === false || $result === 0);
    }

    /**
     * Test that a closed socket does not cause a TypeError
     */
    public function testWriteToClosedSocket()
    {
        $query = new \GameQ\Query\Native();
        $query->socket = fopen('php://temp', 'r+');
        fclose($query->socket);

        $this->assertFalse($query->write('data'));
    }

    /**
     * Test that non-stream resources are not passed to fwrite
     */
    public function testWriteToNonStreamResource()
    {
        $query = new \GameQ\Query\Native();
        $query->socket = stream_context_create();

        $this->assertFalse($query->write('data'));
    }

    /**
     * Test that a disconnected socket does not write data or emit an unsuppressed warning
     */
    public function testWriteToDisconnectedSocket()
    {
        $sockets = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($sockets === false) {
            $this->markTestSkipped('Socket pairs are not available.');
        }

        $query = new \GameQ\Query\Native();
        $query->socket = $sockets[0];
        fclose($sockets[1]);

        $warnings = [];
        set_error_handler(function ($severity, $message) use (&$warnings) {
            if (error_reporting() & $severity) {
                $warnings[] = $message;
            }
            return true;
        });
        try {
            $result = $query->write('data');
        } finally {
            restore_error_handler();
            fclose($query->socket);
        }

        $this->assertTrue($result === false || $result === 0);
        $this->assertSame([], $warnings);
    }
}
