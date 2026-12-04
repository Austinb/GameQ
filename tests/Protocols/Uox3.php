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

class Uox3 extends Base
{
    /**
     * @dataProvider loadData
     */
    public function testCapturedResponses($responses, $result)
    {
        $server = key($result);
        $this->assertEquals($result[$server], $this->queryTest($server, 'uox3', $responses));
    }

    /**
     * @dataProvider statusResponses
     */
    public function testStatusResponse($response, $hostname, $clients)
    {
        $result = $this->queryTest('127.0.0.1:2593', 'uox3', str_split($response, 7), true);

        $this->assertTrue($result['gq_online']);
        $this->assertSame($hostname, $result['hostname']);
        $this->assertSame($clients, $result['clients']);
        $this->assertSame('tcp', $result['gq_transport']);
        $this->assertSame(2593, $result['gq_port_query']);
    }

    public function statusResponses()
    {
        return [
            ['UOX3, Test Shard, Age=42, Clients=0, Items=0, Chars=0, Mem=0K' . "\x00\x00", 'Test Shard', '0'],
            ['UOX3, Name=Test, Shard, Age=3, Clients=12, Items=2, Chars=3, Mem=4K' . "\x00", 'Test, Shard', '12'],
            ['UOX3, 0, Age=0, Clients=1' . "\x00", '0', '1'],
        ];
    }

    /**
     * @dataProvider invalidResponses
     */
    public function testInvalidStatusResponse($response)
    {
        $protocol = new \GameQ\Protocols\Uox3();
        $protocol->packetResponse([$response]);
        $this->expectException(ProtocolException::class);
        $protocol->processResponse();
    }

    public function invalidResponses()
    {
        return [
            ["UOX3, Test, Age=42, Clients=3"],
            ["Wrong, Test, Age=42, Clients=3\x00"],
            ["UOX3, Test, Age=42, Clients=x\x00"],
            ["UOX3, Test, Age=42\x00"],
        ];
    }

    public function testPendingAndOfflineResponses()
    {
        $protocol = new \GameQ\Protocols\Uox3();
        $this->assertSame([], $protocol->processResponse());
        $this->assertTrue($protocol->hasPendingResponse([]));
        $this->assertTrue($protocol->hasPendingResponse(['UOX3, Test']));
        $this->assertFalse($protocol->hasPendingResponse(["UOX3, Test\x00"]));
    }

    public function testFragmentedTcpQuery()
    {
        $process = proc_open(
            escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/Fixtures/Uox3/TcpServer.php'),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertTrue(is_resource($process), 'Unable to start the UOX3 fixture.');

        try {
            stream_set_timeout($pipes[1], 5);
            $address = trim((string)fgets($pipes[1]));
            $this->assertNotSame('', $address);

            $gameq = new \GameQ\GameQ();
            $gameq->setOption('timeout', 2);
            $gameq->setOption('stream_timeout', 50000);
            $gameq->setOption('debug', true);
            $gameq->addServer(['id' => 'fixture', 'type' => 'uox3', 'host' => $address]);
            $result = $gameq->process()['fixture'];

            $this->assertSame('7f00080000000000', trim((string)fgets($pipes[1])));
            $this->assertTrue($result['gq_online']);
            $this->assertSame('Local shard', $result['gq_hostname']);
            $this->assertSame('7', $result['gq_numplayers']);
            $this->assertNull($result['gq_maxplayers']);
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_terminate($process);
            proc_close($process);
        }
    }
}
