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

use GameQ\Buffer;
use GameQ\Exception\Protocol as ProtocolException;
use GameQ\Protocol;
use GameQ\Protocols\Cryofall as CryofallProtocol;
use GameQ\Server;

class Cryofall extends Base
{
    /**
     * @dataProvider loadData
     */
    public function testCapturedResponse($responses, $result)
    {
        $server = key($result);
        $this->assertEquals($result[$server], $this->queryTest($server, 'cryofall', $responses));
    }

    public function testConnectionResponseValidation()
    {
        $protocol = new CryofallProtocol();
        $server = new Server(['type' => 'cryofall', 'host' => '127.0.0.1:6000']);
        $this->assertSame(['127.0.0.1', 6000], $protocol->getQueryTarget($server));
        $request = $protocol->getPacket(Protocol::PACKET_CHALLENGE);
        $this->assertSame("\x02\x00" . pack('n', 6000) . "\x7f\x00\x00\x01", substr($request, 14, 8));
        $this->assertTrue($protocol->challengeParseAndApply(new Buffer("\x06" . substr($request, 5, 8) . "\x00\x00")));
        $this->expectException(ProtocolException::class);
        $protocol->challengeParseAndApply(new Buffer("\x06" . str_repeat("\xff", 8) . "\x00\x00"));
    }

    public function testMetadataWithPlayersAndMods()
    {
        $encode = function ($value) {
            return pack('v', strlen($value)) . $value;
        };
        $packet = "\x01\x00\x00\x02\x00\xaa\x01\x00\x00\xe9\x03"
            . $encode('Test server') . "\x02\x00" . $encode('1.33.1') . pack('vv', 3, 20)
            . "\x00\x28\x14" . $encode('Description') . $encode('public key')
            . hex2bin('0807060504030201100f0e0d0c0b0a09')
            . "\x01" . $encode('example') . $encode('1.2') . $encode('A mod') . "\x00\x00"
            . "\x02" . $encode('PvP') . $encode('tag=value') . "\x01\x00";
        $protocol = new CryofallProtocol();
        $protocol->packetResponse(["\x03\x00\x00", $packet]);
        $this->assertFalse($protocol->isResponseComplete(["\x03\x00\x00"]));
        $this->assertTrue($protocol->isResponseComplete(["\x03\x00\x00", $packet]));
        $this->assertSame(["\x02\x00\x00\x02\x00\x01\x00\x00\x00\x00\x00\x00\x00\x00"], $protocol->getFollowUpPackets([$packet]));
        $result = $protocol->processResponse();
        $this->assertSame(3, $result['numplayers']);
        $this->assertSame(20, $result['maxplayers']);
        $this->assertSame('0102030405060708090A0B0C0D0E0F10', $result['guid']);
        $this->assertSame([['name' => 'example', 'version' => '1.2', 'description' => 'A mod']], $result['mods']);
        $this->assertSame(['PvP', 'tag=value'], $result['options']);
        $this->assertSame(1, $result['community_server']);
        $this->assertArrayNotHasKey('players', $result);
        $server = new Server(['type' => 'cryofall', 'host' => '127.0.0.1:6000']);
        $normalized = (new \GameQ\Filters\Normalize())->apply($result, $server);
        $this->assertSame(3, $normalized['gq_numplayers']);
        $this->assertSame([], $normalized['players']);
    }

    public function testTruncatedStatusIsRejected()
    {
        $protocol = new CryofallProtocol();
        $protocol->packetResponse(["\x01\x00\x00\x02\x00\xaa\x01\x00\x00\xe9\x03\x05\x00ab"]);
        $this->expectException(ProtocolException::class);
        $protocol->processResponse();
    }

    public function testControlPacketsAreNotServerStatus()
    {
        $protocol = new CryofallProtocol();
        $protocol->packetResponse(["\x02\x00\x00\x02\x00\x01\x00\x00\x00\x00\x00\x00\x00\x00"]);
        $this->expectException(ProtocolException::class);
        $protocol->processResponse();
    }
}
