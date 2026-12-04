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

use GameQ\Exception\Protocol as Exception;
use GameQ\Protocol;

/**
 * UOX3 UOGateway status poll. Requires UOGENABLED on the shard.
 *
 * @see https://github.com/UOX3DevTeam/UOX3/blob/develop/data/js/server/network/0x7f_uogatewayServerPoll.js
 */
class Uox3 extends Protocol
{
    protected $packets = [
        self::PACKET_STATUS => "\x7f\x00\x08\x00\x00\x00\x00\x00",
    ];

    protected $transport = self::TRANSPORT_TCP;
    protected $protocol = 'uox3';
    protected $name = 'uox3';
    protected $name_long = 'Ultima Online (UOX3)';

    protected $normalize = [
        'general' => [
            'hostname' => 'hostname',
            'maxplayers' => 'maxplayers',
            'numplayers' => 'clients',
        ],
    ];

    /**
     * @param array $responses
     * @return bool
     */
    public function hasPendingResponse(array $responses)
    {
        return strpos(implode('', $responses), "\x00") === false;
    }

    /**
     * @return array
     * @throws Exception
     */
    public function processResponse()
    {
        $response = implode('', $this->packets_response);
        if ($response === '') {
            return [];
        }
        $end = strpos($response, "\x00");
        if ($end === false || strncmp($response, 'UOX3, ', 6) !== 0) {
            throw new Exception('Invalid or incomplete UOX3 status response.');
        }

        $result = $this->parseFields(substr($response, 6, $end - 6));
        if (!isset($result['hostname']) || $result['hostname'] === ''
            || !isset($result['clients']) || !ctype_digit($result['clients'])
        ) {
            throw new Exception('UOX3 status response is missing a valid name or player count.');
        }

        return $result;
    }

    /**
     * @param string $response
     * @return array
     * @throws Exception
     */
    private function parseFields($response)
    {
        $fields = preg_split('/,\s*(?=[a-zA-Z][a-zA-Z0-9_]*=)/', $response);
        $result = ['software' => 'UOX3'];
        if (stripos($fields[0], 'name=') !== 0) {
            $result['hostname'] = trim(array_shift($fields));
        }

        foreach ($fields as $field) {
            $pair = explode('=', $field, 2);
            if (count($pair) !== 2) {
                throw new Exception('Invalid UOX3 status field.');
            }
            $key = strtolower(trim($pair[0]));
            $result[$key === 'name' ? 'hostname' : $key] = trim($pair[1]);
        }

        return $result;
    }
}
