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
use GameQ\Server;

/**
 * Factorio's public matchmaking directory, not a direct game-server query.
 * Unlisted servers cannot be found through this endpoint.
 */
class Factorio extends Http
{
    protected $transport = self::TRANSPORT_SSL;
    protected $protocol = 'factorio';
    protected $name = 'factorio';
    protected $name_long = 'Factorio';

    protected $normalize = [
        'general' => [
            'hostname' => 'name',
            'numplayers' => 'numplayers',
            'maxplayers' => 'max_players',
            'password' => 'has_password',
        ],
        'player' => [
            'name' => 'name',
        ],
    ];

    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function getQueryTarget(Server $server)
    {
        return ['multiplayer.factorio.com', 443];
    }

    public function beforeSend(Server $server)
    {
        $this->packets[self::PACKET_STATUS] = sprintf(
            "GET /get-game-details/%s:%d HTTP/1.0\r\nHost: multiplayer.factorio.com\r\n"
            . "Accept: application/json\r\nConnection: close\r\n\r\n",
            $server->ip,
            $server->port_query
        );
    }

    public function hasPendingResponse(array $responses)
    {
        $http = explode("\r\n\r\n", implode('', $responses), 2);
        if (!isset($http[1])) {
            return true;
        }
        if (preg_match('/^Content-Length:\s*(\d+)\s*$/mi', $http[0], $length)) {
            return strlen($http[1]) < (int)$length[1];
        }

        return true;
    }

    /**
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     * @SuppressWarnings(PHPMD.NPathComplexity)
     */
    public function processResponse()
    {
        if (empty($this->packets_response)) {
            return [];
        }

        $http = explode("\r\n\r\n", implode('', $this->packets_response), 2);
        if (!isset($http[1]) || !preg_match('/^HTTP\/1\.[01] (\d{3})(?:\s|$)/', $http[0], $status)
            || preg_match('/^Transfer-Encoding:/mi', $http[0])
            || (preg_match('/^Content-Length:\s*(\d+)\s*$/mi', $http[0], $length)
                && strlen($http[1]) !== (int)$length[1])
        ) {
            throw new Exception('Invalid or incomplete Factorio HTTP response.');
        }
        $data = json_decode($http[1], true);
        if ($status[1] === '404' && is_array($data)
            && isset($data['message']) && $data['message'] === 'no game for given host_address'
        ) {
            return [];
        }
        if ($status[1] !== '200') {
            throw new Exception('Factorio matchmaking returned HTTP status ' . $status[1] . '.');
        }

        if (!is_array($data) || !isset($data['name'], $data['max_players'], $data['has_password'])
            || !is_string($data['name']) || !is_int($data['max_players']) || !is_bool($data['has_password'])
            || (isset($data['players']) && !is_array($data['players']))
            || (isset($data['application_version']) && !is_array($data['application_version']))
            || (isset($data['application_version']['game_version'])
                && !is_string($data['application_version']['game_version']))
            || (isset($data['application_version']['build_version'])
                && !is_int($data['application_version']['build_version']))
        ) {
            throw new Exception('Invalid Factorio matchmaking response.');
        }

        $players = isset($data['players']) ? $data['players'] : [];
        $data['numplayers'] = count($players);
        $data['players'] = [];
        foreach ($players as $player) {
            if (!is_string($player)) {
                throw new Exception('Invalid Factorio player name.');
            }
            $data['players'][] = ['name' => $player];
        }
        if (isset($data['application_version']['game_version'], $data['application_version']['build_version'])) {
            $data['version'] = $data['application_version']['game_version']
                . '.' . $data['application_version']['build_version'];
        }

        return $data;
    }
}
