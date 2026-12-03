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

namespace GameQ\Tests\Protocols;

class Cfx extends Base
{
    /**
     * @dataProvider playerLists
     */
    public function testPlayersJsonResponse($players)
    {
        $body = json_encode($players);
        $response = "HTTP/1.0 200 OK\r\nContent-Type: application/json\r\n"
            . 'Content-Length: ' . strlen($body) . "\r\n\r\n" . $body;
        $protocol = new \GameQ\Protocols\Cfxplayers();
        $protocol->packetResponse(str_split($response, 32));

        $this->assertSame(['players' => $players], $protocol->processResponse());
    }

    public function testPlayerSubQueryIsIncludedInStatus()
    {
        $data = $this->playerLists();
        $players = $data['multiple players'][0];
        $process = proc_open(
            escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/Fixtures/Cfx/HttpServer.php'),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertTrue(is_resource($process), 'Unable to start the local HTTP fixture.');

        try {
            $body = json_encode($players) . "\n";
            $this->assertSame(strlen($body), fwrite($pipes[0], $body));
            fclose($pipes[0]);
            unset($pipes[0]);

            stream_set_timeout($pipes[1], 5);
            $address = trim((string)fgets($pipes[1]));
            $this->assertNotSame('', $address, 'Local HTTP fixture did not become ready.');

            $response = "\xFF\xFF\xFF\xFFinfoResponse\n"
                . "\\hostname\\Local Cfx Fixture\\clients\\2\\sv_maxclients\\32";
            $result = $this->queryTest($address, 'cfx', [$response], true);

            $this->assertTrue($result['gq_online']);
            $this->assertCount(count($players), $result['players']);
            foreach ($players as $index => $player) {
                $this->assertSame($player, array_intersect_key($result['players'][$index], $player));
            }
            $this->assertSame('2', $result['clients']);
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_terminate($process);
            proc_close($process);
        }
    }

    public function playerLists()
    {
        $first = ['id' => 1, 'name' => 'Player One', 'ping' => 42, 'identifiers' => ['license:test-one']];
        $second = ['id' => 2, 'name' => 'Player Two', 'ping' => 80, 'identifiers' => []];

        return [
            'single player' => [[$first]],
            'multiple players' => [[$first, $second]],
        ];
    }
}
