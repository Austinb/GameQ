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

namespace GameQ\Protocols;

use GameQ\Buffer;
use GameQ\Exception\Protocol as Exception;
use GameQ\Protocol;
use GameQ\Server;

/**
 * CryoFall server information, obtained from its game-port UDP handshake.
 * The server information response contains player counts, not player names.
 * Fragmented status responses and IPv6 targets are not currently supported.
 */
class Cryofall extends Protocol
{
    protected $protocol = 'cryofall';
    protected $name = 'cryofall';
    protected $name_long = 'CryoFall';
    protected $state = self::STATE_TESTING;

    protected $packets = [
        self::PACKET_CHALLENGE => 'connect',
        self::PACKET_STATUS => "\x0c\x0a\x00\x01\x00\x00\x02\x00\x05\x60\x02\xe8\x03"
            . "\x07\x00\x00\x06\x5f\x02\x20\x4e\x01",
    ];

    private $connection_id;

    protected $normalize = [
        'general' => [
            'hostname' => 'hostname',
            'numplayers' => 'numplayers',
            'maxplayers' => 'maxplayers',
        ],
    ];

    public function getQueryTarget(Server $server)
    {
        $address = inet_pton(trim($server->ip, '[]'));
        if ($address === false || strlen($address) !== 4) {
            throw new Exception('CryoFall queries require an IPv4 address.');
        }
        $this->connection_id = pack('V2', mt_rand(0, 0x7fffffff), mt_rand(0, 0x7fffffff));
        $this->packets[self::PACKET_CHALLENGE] = "\x05\x0b\x00\x00\x00" . $this->connection_id
            . "\x10\x02\x00" . pack('n', $server->port_query) . $address . str_repeat("\x00", 8)
            . "\x08\x00\x00\x00CryoFall";

        return [$server->ip, $server->port_query];
    }

    public function challengeParseAndApply(Buffer $challenge_buffer)
    {
        $reply = $challenge_buffer->read(11);
        if ($reply[0] !== "\x06" || substr($reply, 1, 8) !== $this->connection_id
            || ord($reply[9]) !== 0 || ord($reply[10]) > 1
        ) {
            throw new Exception('Invalid CryoFall connection response.');
        }

        return true;
    }

    public function processResponse()
    {
        if (empty($this->packets_response)) {
            return [];
        }

        foreach ($this->packets_response as $packet) {
            if ($this->isStatusPacket($packet)) {
                return $this->parseStatus(new Buffer(substr($packet, 11)));
            }
        }

        throw new Exception('CryoFall server did not return a status response.');
    }

    public function isResponseComplete(array $responses)
    {
        foreach ($responses as $packet) {
            if ($this->isStatusPacket($packet)) {
                return true;
            }
        }

        return false;
    }

    public function getFollowUpPackets(array $responses = [])
    {
        foreach ($responses as $packet) {
            if ($this->isStatusPacket($packet) && substr($packet, 0, 5) === "\x01\x00\x00\x02\x00") {
                return ["\x02\x00\x00\x02\x00\x01\x00\x00\x00\x00\x00\x00\x00\x00"];
            }
        }

        return [];
    }

    private function isStatusPacket($packet)
    {
        return strlen($packet) >= 11 && $packet[0] === "\x01" && substr($packet, 9, 2) === "\xe9\x03";
    }

    private function parseStatus(Buffer $buffer)
    {
        $result = [];
        $result['hostname'] = $this->readString($buffer);
        $buffer->read(2);
        $result['version'] = $this->readString($buffer);
        $result['numplayers'] = $buffer->readInt16();
        $result['maxplayers'] = $buffer->readInt16();
        $buffer->read(3);
        $result['description'] = $this->readString($buffer);
        $this->readString($buffer);
        $guid = $buffer->read(16);
        $result['guid'] = strtoupper(bin2hex(strrev(substr($guid, 0, 8)) . strrev(substr($guid, 8, 8))));
        $result['mods'] = [];
        $count = $buffer->readInt8();
        for ($index = 0; $index < $count; ++$index) {
            $result['mods'][] = [
                'name' => $this->readString($buffer),
                'version' => $this->readString($buffer),
                'description' => $this->readString($buffer),
            ];
            $buffer->read(2);
        }
        $result['options'] = [];
        $count = $buffer->readInt8();
        for ($index = 0; $index < $count; ++$index) {
            $result['options'][] = $this->readString($buffer);
        }
        $result['community_server'] = $buffer->readInt8();
        $result['no_client_mods'] = $buffer->readInt8();

        return $result;
    }

    private function readString(Buffer $buffer)
    {
        return $buffer->read($buffer->readInt16());
    }
}
