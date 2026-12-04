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
use GameQ\Protocol;
use GameQ\Server;

class Satisfactory extends Base
{
    /**
     * @dataProvider loadData
     */
    public function testCapturedResponse($responses, $result)
    {
        $server = new Server(['type' => 'satisfactory', 'host' => key($result)]);
        $server->protocol()->packetResponse($responses);
        $actual = $server->protocol()->processResponse();
        $expected = current($result);
        foreach (array_keys($expected) as $key) {
            if (strpos($key, 'gq_') === 0) {
                unset($expected[$key]);
            }
        }
        $this->assertEquals($expected, $actual);
        $normalized = (new \GameQ\Filters\Normalize())->apply($actual, $server);
        $this->assertSame($actual['hostname'], $normalized['gq_hostname']);
    }

    public function testCookieAndVariableLengthName()
    {
        $server = new Server(['type' => 'satisfactory', 'host' => '127.0.0.1:7777']);
        $protocol = $server->protocol();
        $protocol->beforeSend($server);
        $cookie = substr($protocol->getPacket(Protocol::PACKET_STATUS), 4, 8);
        $name = "Factory \xc3\xa9";
        $response = "\xd5\xf6\x01\x01" . $cookie . "\x03" . pack('V', 12345)
            . "\x01\x00\x00\x00\x00\x00\x00\x80" . "\x01\x09" . pack('v', 42)
            . pack('v', strlen($name)) . $name . "\x01";
        $protocol->packetResponse([$response]);
        $result = $protocol->processResponse();
        $this->assertSame($name, $result['hostname']);
        $this->assertSame('8000000000000001', $result['server_flags']);
        $this->assertTrue($result['modded']);
        $this->assertSame([9 => 42], $result['substates']);

        $protocol->packetResponse([substr_replace($response, str_repeat("\0", 8), 4, 8)]);
        $this->expectException(ProtocolException::class);
        $protocol->processResponse();
    }

    /**
     * @dataProvider invalidPackets
     */
    public function testInvalidPackets($response)
    {
        $protocol = new \GameQ\Protocols\Satisfactory();
        $protocol->packetResponse([$response]);
        $this->expectException(ProtocolException::class);
        $protocol->processResponse();
    }

    public function invalidPackets()
    {
        $valid = file_get_contents(__DIR__ . '/Providers/Satisfactory/1_response.txt');

        return [
            'bad header' => [substr_replace($valid, "\0", 0, 1)],
            'truncated substate' => [substr($valid, 0, 32)],
            'truncated name' => [substr_replace($valid, "\x40\x00", -3, 2)],
            'missing terminator' => [substr($valid, 0, -1)],
            'invalid terminator' => [substr($valid, 0, -1) . "\x00"],
            'trailing data' => [$valid . "\x01"],
        ];
    }

    public function testHttpsStateAndErrors()
    {
        $protocol = new \GameQ\Protocols\Satisfactory();
        $decode = new \ReflectionMethod($protocol, 'decodeGameState');
        $decode->setAccessible(true);
        $state = $decode->invoke($protocol, '{"data":{"serverGameState":'
            . '{"numConnectedPlayers":3,"playerLimit":8,"activeSessionName":"Factory"}}}');
        $this->assertSame(3, $state['numConnectedPlayers']);
        $this->assertSame(8, $state['playerLimit']);
    }

    /**
     * @dataProvider invalidHttpsResponses
     */
    public function testInvalidHttpsState($response)
    {
        $protocol = new \GameQ\Protocols\Satisfactory();
        $decode = new \ReflectionMethod($protocol, 'decodeGameState');
        $decode->setAccessible(true);
        $this->expectException(ProtocolException::class);
        $decode->invoke($protocol, $response);
    }

    public function invalidHttpsResponses()
    {
        return [
            ['{'],
            ['{"errorCode":"insufficient_scope"}'],
            ['{"data":{"serverGameState":{"numConnectedPlayers":"3","playerLimit":8}}}'],
            ['{"data":{"serverGameState":{"numConnectedPlayers":-1,"playerLimit":8}}}'],
            ['{"data":{"serverGameState":{"numConnectedPlayers":3}}}'],
        ];
    }

    public function testHttpsPlayerCountsAreNormalized()
    {
        $server = new Server(['type' => 'satisfactory', 'host' => '127.0.0.1:7777']);
        $protocol = $this->getMockBuilder(\GameQ\Protocols\Satisfactory::class)
            ->setConstructorArgs([['api_token' => 'token']])
            ->setMethods(['queryGameState'])
            ->getMock();
        $protocol->expects($this->once())->method('queryGameState')
            ->willReturn(['numConnectedPlayers' => 3, 'playerLimit' => 8]);
        $protocol->beforeSend($server);
        $response = file_get_contents(__DIR__ . '/Providers/Satisfactory/1_response.txt');
        $response = substr_replace($response, substr($protocol->getPacket(Protocol::PACKET_STATUS), 4, 8), 4, 8);
        $protocol->packetResponse([$response]);
        $result = (new \GameQ\Filters\Normalize())->apply($protocol->processResponse(), $server);
        $this->assertSame(3, $result['gq_numplayers']);
        $this->assertSame(8, $result['gq_maxplayers']);
    }

    public function testHttpsFailureKeepsUdpStatus()
    {
        $server = new Server([
            'type' => 'satisfactory',
            'host' => '127.0.0.1:7777',
            'options' => ['api_token' => "invalid\r\ntoken"],
        ]);
        $protocol = $server->protocol();
        $protocol->beforeSend($server);
        $response = file_get_contents(__DIR__ . '/Providers/Satisfactory/1_response.txt');
        $response = substr_replace($response, substr($protocol->getPacket(Protocol::PACKET_STATUS), 4, 8), 4, 8);
        $protocol->packetResponse([$response]);
        $result = $protocol->processResponse();
        $this->assertSame('Invalid Satisfactory API token.', $result['api_error']);
        $this->assertArrayNotHasKey('numplayers', $result);
    }
}
