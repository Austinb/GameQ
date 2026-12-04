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
 * Palworld's optional administrator REST API.
 *
 * Enable RESTAPIEnabled on the server and set options.admin_password.
 * The REST port defaults to 8212; override it with options.query_port.
 * The API uses plaintext HTTP Basic authentication and should only be used
 * over a trusted network or a secure tunnel. It must not be exposed publicly.
 * Settings fields whose names contain password, secret or token are omitted
 * from results. Raw packet captures are not filtered and, like player records,
 * can contain sensitive data.
 *
 * https://docs.palworldgame.com/api/rest-api/palwold-rest-api/
 */
class Palworld extends Http
{
    protected $protocol = 'palworld';
    protected $name = 'palworld';
    protected $name_long = 'Palworld';

    protected $normalize = [
        'general' => [
            'hostname' => 'servername',
            'numplayers' => 'currentplayernum',
            'maxplayers' => 'maxplayernum',
        ],
        'player' => [
            'name' => 'name',
            'ping' => 'ping',
        ],
    ];

    protected $requests = [];

    /**
     * The REST port is independently configured from the game port.
     *
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     * @param int $clientPort
     * @return int
     */
    public function findQueryPort($clientPort)
    {
        return 8212;
    }

    public function beforeSend(Server $server)
    {
        if (!isset($this->options['admin_password']) || !is_string($this->options['admin_password'])
            || $this->options['admin_password'] === ''
        ) {
            throw new Exception('Palworld requires the admin_password server option.');
        }

        $authorization = base64_encode('admin:' . $this->options['admin_password']);
        $this->requests = [];
        foreach (['info', 'metrics', 'players', 'settings'] as $endpoint) {
            $this->requests[] = sprintf(
                "GET /v1/api/%s HTTP/1.1\r\nHost: %s:%d\r\nAuthorization: Basic %s\r\n"
                . "Accept: application/json\r\nConnection: keep-alive\r\n\r\n",
                $endpoint,
                $server->ip,
                $server->port_query,
                $authorization
            );
        }
        $this->packets[self::PACKET_STATUS] = $this->requests[0];
    }

    public function maxFollowUpRounds()
    {
        return 3;
    }

    public function hasPendingResponse(array $responses)
    {
        $http = explode("\r\n\r\n", implode('', $responses), 2);
        if (!isset($http[1])) {
            return true;
        }
        if (!preg_match('/^content-length:\s*(\d+)\s*$/mi', $http[0], $length)) {
            return true;
        }

        return strlen($http[1]) < (int)$length[1];
    }

    public function getFollowUpPackets(array $responses = [])
    {
        try {
            $received = count($this->readResponses($responses));
        } catch (Exception $exception) {
            return [];
        }
        if ($received > 0 && $received < count($this->requests)) {
            return [$this->requests[$received]];
        }

        return [];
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

        $responses = $this->readResponses($this->packets_response);
        if (count($responses) !== 4) {
            throw new Exception('Incomplete Palworld REST response.');
        }
        $info = json_decode($responses[0], true);
        $metrics = json_decode($responses[1], true);
        $players = json_decode($responses[2], true);
        $settings = json_decode($responses[3], true);
        if (!is_array($info) || !isset($info['servername'], $info['version'])
            || !is_string($info['servername']) || !is_string($info['version'])
            || !is_array($metrics) || !isset($metrics['currentplayernum'], $metrics['maxplayernum'])
            || !is_int($metrics['currentplayernum']) || !is_int($metrics['maxplayernum'])
            || !is_array($players) || !isset($players['players']) || !is_array($players['players'])
            || !is_array($settings) || !is_object(json_decode($responses[3]))
        ) {
            throw new Exception('Invalid Palworld REST response.');
        }
        foreach ($players['players'] as $player) {
            if (!is_array($player) || !isset($player['name']) || !is_string($player['name'])) {
                throw new Exception('Invalid Palworld player record.');
            }
        }

        return array_merge($info, $metrics, [
            'players' => $players['players'],
            'settings' => $this->filterSettings($settings),
        ]);
    }

    private function filterSettings(array $settings)
    {
        foreach (array_keys($settings) as $key) {
            if (preg_match('/password|secret|token/i', $key)) {
                unset($settings[$key]);
            } elseif (is_array($settings[$key])) {
                $settings[$key] = $this->filterSettings($settings[$key]);
            }
        }

        return $settings;
    }

    /**
     * @param array $responses
     * @return array
     * @throws Exception
     */
    protected function readResponses(array $responses)
    {
        $remaining = implode('', $responses);
        $bodies = [];
        while ($remaining !== '') {
            $http = explode("\r\n\r\n", $remaining, 2);
            if (!isset($http[1]) || !preg_match('/^HTTP\/1\.[01] (\d{3})(?:\s|$)/', $http[0], $status)
                || preg_match('/^transfer-encoding:/mi', $http[0])
                || !preg_match('/^content-length:\s*(\d+)\s*$/mi', $http[0], $length)
                || strlen($http[1]) < (int)$length[1]
            ) {
                throw new Exception('Invalid or incomplete Palworld HTTP response.');
            }
            if ($status[1] !== '200') {
                throw new Exception('Palworld REST API returned HTTP status ' . $status[1] . '.');
            }
            $bodies[] = substr($http[1], 0, (int)$length[1]);
            $remaining = (string)substr($http[1], (int)$length[1]);
        }

        return $bodies;
    }
}
