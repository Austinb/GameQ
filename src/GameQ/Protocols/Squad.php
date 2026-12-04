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
 * Squad EOS protocol.
 * Use the game port and set eos_client_id and eos_client_secret in server options.
 * Requires authorized Squad EOS credentials and the PHP cURL extension.
 *
 * @package GameQ\Protocols
 * @author  Austin Bischoff <austin@codebeard.com>
 */
class Squad extends Eos
{
    /**
     * String name of this protocol class
     *
     * @var string
     */
    protected $name = 'squad';

    /**
     * Longer string name of this protocol class
     *
     * @var string
     */
    protected $name_long = "Squad";

    protected $grant_type = 'external_auth';

    protected $deployment_id = '5dee4062a90b42cd98fcad618b6636c2';

    /**
     * Authenticate and retrieve EOS sessions for the server address.
     *
     * @param Server $server
     * @throws Exception
     */
    public function beforeSend(Server $server)
    {
        foreach (['eos_client_id', 'eos_client_secret'] as $option) {
            if (!isset($this->options[$option]) || !is_string($this->options[$option])
                || $this->options[$option] === ''
            ) {
                throw new Exception("Squad requires the {$option} server option.");
            }
        }

        $this->user_id = $this->options['eos_client_id'];
        $this->user_secret = $this->options['eos_client_secret'];
        $this->serverIp = $server->ip();
        $this->serverPortQuery = $server->portQuery();
        $this->packets_response = [];

        if ($server->portQuery() !== $server->portClient()) {
            throw new Exception('Squad EOS requires the game port, not a separate query port.');
        }

        try {
            $token = $this->authenticate();
        } finally {
            // Authentication responses contain tokens and must not reach packet captures.
            $this->packets_response = [];
        }

        if (!is_string($token) || $token === '') {
            throw new Exception('Squad EOS authentication failed.');
        }

        if ($this->queryServers($token) === null) {
            throw new Exception('Squad EOS matchmaking request failed.');
        }
    }

    /**
     * @return array
     * @throws Exception
     */
    protected function deviceAuthentication()
    {
        $response = parent::deviceAuthentication();
        if (!isset($response['access_token']) || !is_string($response['access_token'])
            || $response['access_token'] === ''
        ) {
            throw new Exception('Squad EOS device authentication failed.');
        }

        return $response;
    }

    /**
     * Select the requested game port and normalize Squad-specific attributes.
     *
     * @return array
     * @throws Exception
     */
    public function processResponse()
    {
        $data = isset($this->packets_response[0]) ? json_decode($this->packets_response[0], true) : null;
        if (!isset($data['sessions']) || !is_array($data['sessions'])) {
            throw new Exception('Invalid Squad EOS matchmaking response.');
        }

        return $this->formatSession($this->findSession($data['sessions']));
    }

    /**
     * @param array $sessions
     * @return array
     * @throws Exception
     */
    private function findSession(array $sessions)
    {
        foreach ($sessions as $session) {
            if (!isset($session['attributes']) || !is_array($session['attributes'])) {
                continue;
            }

            if ($this->matchesSession($session['attributes'])) {
                return $session;
            }
        }

        throw new Exception('No Squad EOS session found for the specified game port.');
    }

    /**
     * @param array $attributes
     * @return bool
     */
    private function matchesSession(array $attributes)
    {
        if (isset($attributes['ADDRESS_s']) && $attributes['ADDRESS_s'] !== $this->serverIp) {
            return false;
        }

        $bound = isset($attributes['ADDRESSBOUND_s']) ? $attributes['ADDRESSBOUND_s'] : null;
        $port = isset($attributes['GAMESERVER_PORT_l']) && is_scalar($attributes['GAMESERVER_PORT_l'])
            ? (string)$attributes['GAMESERVER_PORT_l'] : null;
        return $bound === $this->serverIp . ':' . $this->serverPortQuery
            || $bound === '0.0.0.0:' . $this->serverPortQuery
            || $port === (string)$this->serverPortQuery;
    }

    /**
     * @param array $session
     * @return array
     */
    private function formatSession(array $session)
    {
        $attributes = $session['attributes'];
        $result = ['rules' => $attributes];
        foreach (['SERVERNAME_s' => 'hostname', 'MAPNAME_s' => 'mapname',
            'PASSWORD_b' => 'password', 'GAMEVERSION_s' => 'version'] as $source => $target) {
            if (isset($attributes[$source])) {
                $result[$target] = $attributes[$source];
            }
        }
        if (isset($session['totalPlayers'])) {
            $result['numplayers'] = $session['totalPlayers'];
        }
        if (isset($session['settings']['maxPublicPlayers'])) {
            $result['maxplayers'] = $session['settings']['maxPublicPlayers'];
        }

        return $result;
    }
}
