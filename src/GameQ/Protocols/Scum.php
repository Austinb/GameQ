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

namespace GameQ\Protocols;

use GameQ\Buffer;
use GameQ\Exception\Protocol as Exception;
use GameQ\Protocol;
use GameQ\Server;

/**
 * SCUM master-server protocol.
 *
 * Record layouts follow the SCUM implementation in KrymoSoftware/GameQ.
 * The master_server option overrides the default proxy hostname (TCP port 405).
 *
 * @author HellBz <coding@hellbz.de>
 * @author Sascha Greuel <sascha@softcreatr.de>
 */
class Scum extends Protocol
{
    protected $packets = [
        self::PACKET_STATUS => "LST\x00\x00",
    ];

    protected $transport = self::TRANSPORT_TCP;

    protected $protocol = 'scum';

    protected $name = 'scum';

    protected $name_long = 'SCUM';

    protected $join_link = 'steam://connect/%s:%d/';

    protected $normalize = [
        'general' => [
            'dedicated' => 'dedicated',
            'hostname' => 'hostname',
            'mod' => 'mod',
            'maxplayers' => 'maxplayers',
            'numplayers' => 'numplayers',
        ],
    ];

    protected $server;

    protected $realIp;

    protected $realPortQuery;

    protected $realPortClient;

    public function beforeSend(Server $server)
    {
        $this->server = $server;
        $this->realIp = $server->ip();
        $this->realPortQuery = $server->portQuery();
        $this->realPortClient = $server->portClient();

        if (filter_var($this->realIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new Exception('SCUM master queries require an IPv4 server address.');
        }

        $master = isset($this->options['master_server']) ?
            $this->options['master_server'] : 'proxy-2.scum.masterserver.info';
        $masterIp = gethostbyname($master);
        if (filter_var($masterIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new Exception('Unable to resolve SCUM master server: ' . $master);
        }

        $server->ip = $masterIp;
        $server->port_query = 405;
    }

    /**
     * @return array
     * @throws Exception
     */
    public function processResponse()
    {
        // Restore the game address before GameQ builds metadata and the join link.
        if ($this->server !== null) {
            $this->server->ip = $this->realIp;
            $this->server->port_query = $this->realPortQuery;
        }

        if (empty($this->packets_response)) {
            return [];
        }

        $response = implode('', $this->packets_response);
        $length = strlen($response);
        if ($length < 4 || $length > 16 * 1024 * 1024) {
            throw new Exception('Invalid SCUM master response length.');
        }

        $header = unpack('Vlength', substr($response, 0, 4));
        if ($header['length'] !== $length - 4) {
            throw new Exception('Incomplete SCUM master response.');
        }

        $address = strrev(inet_pton($this->realIp)) . pack('v', $this->realPortClient);
        $result = [];
        $position = 4;
        while ($position < $length) {
            $record = $this->getRecordLayout($response, $position);
            if (empty($result) && substr($response, $position, 6) === $address) {
                $result = $this->parseServer($response, $position, $record['long']);
            }
            $position = $record['end'];
        }

        // An absent server must return an empty result so GameQ marks it offline.
        return $result;
    }

    protected function getRecordLayout($response, $position)
    {
        if (strlen($response) < $position + 30 || substr($response, $position + 7, 2) !== "\xAD\xDE") {
            throw new Exception('Invalid SCUM master record.');
        }

        $shortEnd = $this->getRecordEnd($response, $position, 30);
        $longEnd = $this->getRecordEnd($response, $position, 34);
        if ($shortEnd === null && $longEnd === null) {
            throw new Exception('Invalid SCUM master record terminator.');
        }

        // Extension bytes disambiguate records where both name offsets appear valid.
        $hasExtension = substr($response, $position + 10, 2) === "\x53\x01" && $response[$position + 15] === "\x00";
        if ($longEnd !== null && ($shortEnd === null || $hasExtension)) {
            return ['long' => true, 'end' => $longEnd];
        }

        return ['long' => false, 'end' => $shortEnd];
    }

    protected function getRecordEnd($response, $position, $nameOffset)
    {
        $length = strlen($response);
        if ($length < $position + $nameOffset) {
            return null;
        }

        $nameLength = ord($response[$position + $nameOffset - 1]);
        $end = $position + $nameOffset + $nameLength;
        // Current records may carry a nonzero byte between the name and the end marker.
        if ($length >= $end + 3 && substr($response, $end + 1, 2) === "\xEF\xBE") {
            return $end + 3;
        }
        if ($length >= $end + 2 && substr($response, $end, 2) === "\xEF\xBE") {
            return $end + 2;
        }

        return null;
    }

    protected function parseServer($response, $position, $long)
    {
        $fieldShift = $long ? 4 : 0;
        $playerShift = $long ? 3 : 0;
        $nameLength = ord($response[$position + 29 + $fieldShift]);
        $buffer = new Buffer(substr($response, $position + 13 + $fieldShift, 8), Buffer::NUMBER_TYPE_LITTLEENDIAN);
        $time = $buffer->readFloat32();
        $tps = $buffer->readFloat32();
        if (!is_finite($time) || !is_finite($tps)) {
            throw new Exception('Invalid SCUM server time or tick rate.');
        }

        $versionOffset = $position + 23 + $fieldShift;
        $build = ord($response[$versionOffset]) |
            (ord($response[$versionOffset + 1]) << 8) |
            (ord($response[$versionOffset + 2]) << 16);

        return [
            'dedicated' => 1,
            'mod' => 'scum',
            'hostname' => trim(substr($response, $position + 30 + $fieldShift, $nameLength)),
            'numplayers' => ord($response[$position + 9 + $playerShift]),
            'maxplayers' => ord($response[$position + 10 + $playerShift]),
            'flags' => ord($response[$position + 11 + $playerShift]),
            'playstyle' => unpack('cvalue', $response[$position + 12 + $fieldShift])['value'],
            'server_class' => ord($response[$position + 6]),
            'record_format' => $long ? 'long' : 'short',
            'time' => sprintf('%02d:%02d', (int)floor($time), (int)floor(($time - floor($time)) * 60)),
            'tps' => $tps,
            'version' => sprintf(
                '1.%d.%d.%d.%d',
                ord($response[$versionOffset + 5]),
                ord($response[$versionOffset + 4]),
                ord($response[$versionOffset + 3]),
                $build >> 4
            ),
        ];
    }
}
