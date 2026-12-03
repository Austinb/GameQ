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
use GameQ\Result;
use GameQ\Server;

/**
 * BeamMP (An BeamNG multiplayer client)
 * https://beammp.com/
 *
 * @author iTeeLion <me@iteelion.ru>
 * @author Austin Bischoff <austin@codebeard.com>
 */
class Beammp extends Protocol
{
    /**
     * The protocol being used
     *
     * @var string
     */
    protected $protocol = 'beammp';

    /**
     * String name of this protocol class
     *
     * @var string
     */
    protected $name = 'beammp';

    /**
     * Longer string name of this protocol class
     *
     * @var string
     */
    protected $name_long = "BeamMP";

    /**
     * Normalize some items
     *
     * @var array
     */
    protected $normalize = [
        // General
        'general' => [
            'online'        => 'online',
            'dedicated'     => 'dedicated',
            'hostname'      => 'hostname',
            'mod'           => 'mod',
            'address'       => 'ip',
            'port'          => 'port',
            'maxplayers'    => 'maxplayers',
            'numplayers'    => 'players_count',
            'players'       => 'players_list',
            'dport'         => 'dport',
            'mapname'       => 'map',
            'version'       => 'version',
            'cversion'      => 'cversion',
            'official'      => 'official',
            'featured'      => 'featured',
            'owner'         => 'owner',
            'sdesc'         => 'sdesc',
            'pps'           => 'pps',
            'modlist'       => 'modlist',
            'modstotal'     => 'modstotal',
            'modstotalsize' => 'modstotalsize',
        ],
    ];

    /**
     * Holds the real ip so we can overwrite it back
     *
     * @var string
     */
    protected $realIp = null;

    protected $realPortQuery = null;

    /**
     * Cache beammp backend result
     *
     * @var array
     */
    public static $backendResult = [];

    /**
     * Cache the backend list and record the selected server as JSON.
     *
     * @param Server $server
     * @throws Exception
     */
    public function beforeSend(Server $server)
    {
        if (empty(self::$backendResult)) {
            $response = file_get_contents('https://backend.beammp.com/servers-info');
            if ($response === false) {
                throw new Exception('Unable to retrieve BeamMP server list.');
            }
            self::$backendResult = json_decode($response, true);
            if (!is_array(self::$backendResult)) {
                throw new Exception('Invalid BeamMP backend response.');
            }
        }

        $serverData = current(array_filter(self::$backendResult, function ($entry) use ($server) {
            return ($entry['ip'] == $server->ip && $entry['port'] == $server->port_query);
        }));
        $this->packets_response = $serverData === false ? [] : [json_encode($serverData)];
        $this->realIp = $server->ip;
        $this->realPortQuery = $server->port_query;
    }

    /**
     * Process the response
     *
     * @return array
     * @throws Exception
     */
    public function processResponse()
    {
        if (empty($this->packets_response)) {
            return [];
        }

        $serverData = json_decode(implode('', $this->packets_response), true);
        if (!is_array($serverData)) {
            throw new Exception('Invalid BeamMP server response.');
        }

        $result = new Result();
        $result->add('dedicated', true);
        $result->add('mod', 'beammp');
        $result->add('ip', $this->realIp);
        $result->add('port', $this->realPortQuery);

        $serverData['players_list'] = explode(';', $serverData['playerslist'], -1);
        $serverData['players_count'] = count($serverData['players_list']);
        unset($serverData['players']);

        $result->add('online', true);
        foreach ($serverData as $key => $value) {
            $result->add($key, $value);
        }

        return $result->fetch();
    }
}
