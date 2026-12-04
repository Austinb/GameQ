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
use GameQ\Query\AdditionalHttp;
use GameQ\Server;

/**
 * Satisfactory's lightweight UDP query and optional authenticated HTTPS API.
 *
 * Set api_token to a server-generated application token to request player counts.
 * HTTPS uses the query port and verifies the certificate. For a self-signed
 * certificate, set https_ca_file to its trusted PEM file and https_peer_name to
 * its certificate name. Because GameQ resolves hostnames to IP addresses, set
 * https_peer_name for a trusted hostname certificate as well.
 * The HTTP Host header uses the configured hostname or IP address.
 * HTTPS failures are returned in api_error; UDP status remains available.
 * HTTPS requests run concurrently with a shared GameQ timeout after UDP queries.
 *
 * @see https://satisfactory.wiki.gg/wiki/Dedicated_servers/Lightweight_Query_API
 * @see https://satisfactory.wiki.gg/wiki/Dedicated_servers/HTTPS_API
 */
class Satisfactory extends Protocol implements AdditionalHttp
{
    protected $protocol = 'satisfactory';
    protected $name = 'satisfactory';
    protected $name_long = 'Satisfactory';

    protected $normalize = [
        'general' => [
            'hostname' => 'hostname',
            'numplayers' => 'numplayers',
            'maxplayers' => 'maxplayers',
        ],
    ];

    private $cookie;
    private $server;

    public function beforeSend(Server $server)
    {
        $this->server = $server;
        $this->cookie = pack('V2', mt_rand(0, 2147483647), mt_rand(0, 2147483647));
        $this->packets[self::PACKET_STATUS] = "\xd5\xf6\x00\x01" . $this->cookie . "\x01";
    }

    public function processResponse()
    {
        if (empty($this->packets_response)) {
            return [];
        }
        if (count($this->packets_response) !== 1) {
            throw new Exception('Invalid Satisfactory response count.');
        }

        return $this->parseStatus($this->packets_response[0]);
    }

    /**
     * @param string $response
     * @return array
     * @throws Exception
     */
    private function parseStatus($response)
    {
        $buffer = new Buffer($response);
        if ($buffer->read(4) !== "\xd5\xf6\x01\x01") {
            throw new Exception('Invalid Satisfactory response header.');
        }
        $cookie = $buffer->read(8);
        if ($this->cookie !== null && $cookie !== $this->cookie) {
            throw new Exception('Satisfactory response cookie does not match the request.');
        }
        $state = $buffer->readInt8();
        $version = $buffer->readInt32();
        $flags = $buffer->read(8);
        $count = $buffer->readInt8();
        $substates = [];
        for ($i = 0; $i < $count; ++$i) {
            $id = $buffer->readInt8();
            $substates[$id] = $buffer->readInt16();
        }
        $name = $buffer->read($buffer->readInt16());
        if ($buffer->read(1) !== "\x01" || $buffer->getLength() !== 0) {
            throw new Exception('Invalid Satisfactory response terminator.');
        }

        return [
            'hostname' => $name,
            'server_state' => $state,
            'version' => $version,
            'server_flags' => bin2hex(strrev($flags)),
            'modded' => (bool)(ord($flags[0]) & 1),
            'substates' => $substates,
        ];
    }

    public function additionalHttpRequest(array &$result)
    {
        if (empty($result['gq_online']) || !array_key_exists('api_token', $this->options)) {
            return null;
        }
        $token = $this->options['api_token'];
        if (!is_string($token) || !preg_match('/\A[\x21-\x7e]+\z/D', $token)) {
            $result['api_error'] = 'Invalid Satisfactory API token.';
            return null;
        }
        if ($this->server === null) {
            $result['api_error'] = 'Satisfactory HTTPS target is not initialized.';
            return null;
        }
        try {
            $ssl = $this->httpsOptions();
        } catch (Exception $exception) {
            $result['api_error'] = $exception->getMessage();
            return null;
        }

        $host = $this->server->ip;
        $body = '{"function":"QueryServerState"}';
        return [
            'host' => $host,
            'port' => $this->server->port_query,
            'ssl' => $ssl,
            'request' => "POST /api/v1 HTTP/1.1\r\nHost: " . $this->server->host() . ':' . $this->server->port_query
                . "\r\nContent-Type: application/json\r\nAuthorization: Bearer " . $token
                . "\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body,
        ];
    }

    public function applyAdditionalHttpResponse(array &$result, array $response)
    {
        if (isset($response['error'])) {
            $result['api_error'] = 'Satisfactory HTTPS state query failed: ' . $response['error'];
            return;
        }
        if ($response['status'] !== 200) {
            $result['api_error'] = 'Satisfactory HTTPS state query returned HTTP ' . $response['status'] . '.';
            return;
        }
        try {
            $gameState = $this->decodeGameState($response['body']);
            $result['numplayers'] = $gameState['numConnectedPlayers'];
            $result['maxplayers'] = $gameState['playerLimit'];
            $result['game_state'] = $gameState;
        } catch (Exception $exception) {
            $result['api_error'] = $exception->getMessage();
        }
    }

    private function httpsOptions()
    {
        $ssl = ['verify_peer' => true, 'verify_peer_name' => true];
        foreach (['https_ca_file' => 'cafile', 'https_peer_name' => 'peer_name'] as $option => $key) {
            if (isset($this->options[$option])) {
                if (!is_string($this->options[$option]) || $this->options[$option] === '') {
                    throw new Exception('Invalid Satisfactory HTTPS option: ' . $option . '.');
                }
                $ssl[$key] = $this->options[$option];
            }
        }

        return $ssl;
    }

    /**
     * @param string $response
     * @return array
     * @throws Exception
     */
    protected function decodeGameState($response)
    {
        $data = json_decode($response, true);
        if (!isset($data['data']['serverGameState']) || !is_array($data['data']['serverGameState'])) {
            throw new Exception('Invalid Satisfactory HTTPS state response.');
        }
        $state = $data['data']['serverGameState'];
        if (!isset($state['numConnectedPlayers'], $state['playerLimit'])
            || !is_int($state['numConnectedPlayers']) || !is_int($state['playerLimit'])
            || $state['numConnectedPlayers'] < 0 || $state['playerLimit'] < 0
        ) {
            throw new Exception('Invalid Satisfactory HTTPS player counts.');
        }

        return $state;
    }
}
