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
use GameQ\Result;
use GameQ\Server;

/**
 * Tshock Protocol Class
 *
 * Result from this call should be a header + JSON response
 * Player and rule lists may be omitted by summary-only REST endpoints.
 * HTTP/1.1 persistence avoids servers closing before the full response is sent.
 *
 * References:
 * - https://tshock.atlassian.net/wiki/display/TSHOCKPLUGINS/REST+API+Endpoints#RESTAPIEndpoints-/status
 * - http://tshock.co/xf/index.php?threads/rest-tshock-server-status-image.430/
 *
 * Special thanks to intradox and Ruok2bu for game & protocol references
 *
 * @author Austin Bischoff <austin@codebeard.com>
 */
class Tshock extends Http
{
    /**
     * The protocol being used
     *
     * @var string
     */
    protected $protocol = 'tshock';

    /**
     * String name of this protocol class
     *
     * @var string
     */
    protected $name = 'tshock';

    /**
     * Longer string name of this protocol class
     *
     * @var string
     */
    protected $name_long = "Tshock";

    /**
     * Normalize some items
     *
     * @var array
     */
    protected $normalize = [
        // General
        'general' => [
            // target       => source
            'dedicated'  => 'dedicated',
            'hostname'   => 'hostname',
            'mapname'    => 'world',
            'maxplayers' => 'maxplayers',
            'numplayers' => 'numplayers',
            'password'   => 'password',
        ],
        // Individual
        'player'  => [
            'name' => 'nickname',
            'team' => 'team',
        ],
    ];

    /**
     * @param Server $server
     * @return void
     */
    public function beforeSend(Server $server)
    {
        $this->packets[self::PACKET_STATUS] = sprintf(
            "GET /v2/server/status?players=true&rules=true HTTP/1.1\r\n"
            . "Host: %s:%d\r\nAccept: */*\r\nConnection: keep-alive\r\n\r\n",
            $server->ip,
            $server->port_query
        );
    }

    /**
     * @param array $responses
     * @return bool
     */
    public function hasPendingResponse(array $responses)
    {
        if (empty($responses)) {
            return false;
        }
        $http = explode("\r\n\r\n", implode('', $responses), 2);
        if (!isset($http[1])) {
            return true;
        }
        if (preg_match('/^Transfer-Encoding:\s*chunked\s*$/mi', $http[0])) {
            try {
                $this->decodeChunks($http[1]);
            } catch (Exception $exception) {
                return true;
            }

            return false;
        }
        if (preg_match('/^Content-Length:\s*(\d+)\s*$/mi', $http[0], $length)) {
            return strlen($http[1]) < (int)$length[1];
        }

        return false;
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
        
        $response = implode('', $this->packets_response);
        $http = explode("\r\n\r\n", $response, 2);
        if (isset($http[1]) && preg_match('/^Transfer-Encoding:\s*chunked\s*$/mi', $http[0])) {
            $response = $this->decodeChunks($http[1]);
        }
        preg_match('/\{(.*)\}/ms', $response, $matches);

        // Return should be JSON, let's validate
        if (!isset($matches[0]) || ($json = json_decode($matches[0])) === null) {
            throw new Exception("JSON response from Tshock protocol is invalid.");
        }

        // Check the status response
        if ($json->status != 200) {
            throw new Exception("JSON status from Tshock protocol response was '{$json->status}', expected '200'.");
        }

        $result = new Result();

        // Server is always dedicated
        $result->add('dedicated', 1);

        // Add server items
        $result->add('hostname', $json->name);
        $result->add('game_port', $json->port);
        $result->add('serverversion', $json->serverversion);
        $result->add('world', $json->world);
        $result->add('uptime', $json->uptime);
        $result->add('password', (int)$json->serverpassword);
        $result->add('numplayers', $json->playercount);
        $result->add('maxplayers', $json->maxplayers);

        // Parse players
        if (isset($json->players)) {
            foreach ($json->players as $player) {
                $result->addPlayer('nickname', $player->nickname);
                $result->addPlayer('username', $player->username);
                $result->addPlayer('group', $player->group);
                $result->addPlayer('active', (int)$player->active);
                $result->addPlayer('state', $player->state);
                $result->addPlayer('team', $player->team);
            }
        }

        $result->add('rules', $this->processRules($json));

        return $result->fetch();
    }

    /**
     * @param string $response
     * @return string
     * @throws Exception
     */
    protected function decodeChunks($response)
    {
        $buffer = new Buffer($response);
        $body = '';
        while ($buffer->getLength() > 0) {
            if (!preg_match('/\A([0-9a-f]+)(?:;[^\r\n]*)?\r\z/i', $buffer->readString("\n"), $size)) {
                throw new Exception('Invalid TShock HTTP chunk size.');
            }
            $length = filter_var('0x' . $size[1], FILTER_VALIDATE_INT, [
                'flags' => FILTER_FLAG_ALLOW_HEX,
                'options' => ['min_range' => 0, 'max_range' => $buffer->getLength()],
            ]);
            if ($length === false) {
                throw new Exception('Incomplete TShock HTTP chunk.');
            }
            if ($length === 0) {
                while ($buffer->readString("\n") !== "\r") {
                    if ($buffer->getLength() === 0) {
                        throw new Exception('Incomplete TShock HTTP trailers.');
                    }
                }
                if ($buffer->getLength() !== 0) {
                    throw new Exception('Unexpected data after TShock HTTP chunks.');
                }

                return $body;
            }
            $body .= $buffer->read($length);
            if ($buffer->read(2) !== "\r\n") {
                throw new Exception('Invalid TShock HTTP chunk terminator.');
            }
        }

        throw new Exception('Missing final TShock HTTP chunk.');
    }

    /**
     * @param \stdClass $json
     * @return array
     */
    protected function processRules(\stdClass $json)
    {
        $rules = [];

        if (isset($json->rules)) {
            foreach ($json->rules as $rule => $value) {
                // Add rule but convert boolean into int (0|1)
                $rules[$rule] = (is_bool($value)) ? (int)$value : $value;
            }
        }

        return $rules;
    }
}
