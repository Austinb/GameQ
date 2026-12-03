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

namespace GameQ\Tests\Protocols;

/**
 * Test Class for Rust
 *
 * @package GameQ\Tests\Protocols
 */
class Rust extends Base
{
    public function testKeywordParsingWithoutMbstring()
    {
        $keywords = ' CP42, MP200, QP3, Weekly, EU, MODDED, custom-tag ';
        $response = "\xFF\xFF\xFF\xFFI\x11Rust Fixture\x00Procedural Map\x00rust\x00Rust\x00"
            . pack('vCCC', 0, 1, 2, 0) . "dw\x00\x01" . "1.0\x00\x20" . $keywords . "\x00";
        $code = 'if (extension_loaded("mbstring")) { fwrite(STDERR, "mbstring must be disabled."); exit(1); }'
            . 'require ' . var_export(__DIR__ . '/../../src/GameQ/Autoloader.php', true) . ';'
            . '$protocol = new \GameQ\Protocols\Rust();'
            . '$protocol->packetResponse([base64_decode(' . var_export(base64_encode($response), true) . ')]);'
            . 'echo serialize($protocol->processResponse());';
        $process = proc_open(
            escapeshellarg(PHP_BINARY) . ' -n -r ' . escapeshellarg($code),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertTrue(is_resource($process), 'Unable to start PHP without extensions.');

        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $error . $output);
        $result = unserialize($output);

        $this->assertSame($keywords, $result['keywords']);
        $this->assertSame(['cp' => '42', 'mp' => '200', 'qp' => '3', 'modded' => true], $result['server.keywords']);
        $this->assertSame(['weekly'], $result['server.tags']);
        $this->assertSame('EU', $result['region']);
        $this->assertSame(['custom-tag'], $result['unhandled.tags']);
        $this->assertSame(42, $result['num_players']);
        $this->assertSame(200, $result['max_players']);
    }

    /**
     * Test responses for Rust
     *
     * @dataProvider loadData
     *
     * @param $responses
     * @param $result
     */
    public function testResponses($responses, $result)
    {
        // Pull the first key off the array this is the server ip:port
        $server = key($result);

        $testResult = $this->queryTest(
            $server,
            'rust',
            $responses
        );

        $this->assertEqualsDelta($result[$server], $testResult, 0.000000001);
    }
}
