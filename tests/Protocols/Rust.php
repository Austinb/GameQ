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
    /**
     * @dataProvider keywordCases
     */
    public function testKeywordParsingWithoutMbstring($keywords, $expected)
    {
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
        foreach ($expected as $key => $value) {
            $this->assertSame($value, $result[$key], $key);
        }
    }

    public function keywordCases()
    {
        $maximum = (string)PHP_INT_MAX;
        $overflow = substr($maximum, 0, -1) . ((int)substr($maximum, -1) + 1);
        $oversized = str_repeat('9', strlen($maximum) + 1);
        $invalid = [
            'cpbogus', 'mp12x', 'cp-1', 'mp1.5', 'cp', 'mp', 'hello', 'vanished',
            'modded-extra', 'oxideextra', 'carboncopy', 'ptrubbish', 'stbroken',
        ];

        return [
            'mixed case, reversed counts, and empty tokens' => [
                ' CP42, MP200, QP3, Weekly, EU, MODDED, custom-tag, ',
                [
                    'server.keywords' => ['cp' => '42', 'mp' => '200', 'qp' => '3', 'modded' => true],
                    'server.tags' => ['weekly'],
                    'region' => 'EU',
                    'unhandled.tags' => ['custom-tag'],
                    'num_players' => 42,
                    'max_players' => 200,
                ],
            ],
            'known metadata, flags, and browser tags' => [
                'mp575,cp547,ptrak,qp17,v2336,training,h994ea700,stok,born1653213379,gmrust,cs123,oxide,carbon,modded,tut,premium',
                [
                    'server.keywords' => [
                        'mp' => '575', 'cp' => '547', 'pt' => 'rak', 'qp' => '17', 'v' => '2336',
                        'h' => '994ea700', 'st' => 'ok', 'born' => '1653213379', 'gm' => 'rust', 'cs' => '123',
                        'oxide' => true, 'carbon' => true, 'modded' => true,
                    ],
                    'server.tags' => ['training', 'tut', 'premium'],
                    'unhandled.tags' => [],
                    'num_players' => 547,
                    'max_players' => 575,
                ],
            ],
            'compressed tags and current metadata' => [
                'mp150,cp42,$ruk1,cs131632-26688e,ts6,^u^g,^o^z,EU',
                [
                    'server.keywords' => [
                        'mp' => '150', 'cp' => '42', '$r' => 'uk1', 'cs' => '131632-26688e',
                        'ts' => '6', 'oxide' => true, 'modded' => true,
                    ],
                    'server.tags' => ['primitive', 'gamemode'],
                    'unhandled.tags' => [],
                    'region' => 'EU',
                    'num_players' => 42,
                    'max_players' => 150,
                ],
            ],
            'uncompressed primitive and gamemode tags' => [
                'primitive,gamemode',
                [
                    'server.keywords' => [],
                    'server.tags' => ['primitive', 'gamemode'],
                    'unhandled.tags' => [],
                ],
            ],
            'unknown compressed tags are retained' => [
                '^w^f,^a,custom',
                [
                    'server.keywords' => [],
                    'server.tags' => ['weekly'],
                    'unhandled.tags' => ['^f', '^a', 'custom'],
                ],
            ],
            'only unknown compressed tags' => [
                '^f',
                [
                    'server.keywords' => [],
                    'server.tags' => [],
                    'unhandled.tags' => ['^f'],
                ],
            ],
            'invalid values and unrelated prefixes preserve original counts' => [
                implode(',', $invalid),
                [
                    'server.keywords' => [],
                    'server.tags' => [],
                    'unhandled.tags' => $invalid,
                    'num_players' => 1,
                    'max_players' => 2,
                ],
            ],
            'zero and leading zeros are valid' => [
                'cp0,mp000200',
                [
                    'server.keywords' => ['cp' => '0', 'mp' => '000200'],
                    'unhandled.tags' => [],
                    'num_players' => 0,
                    'max_players' => 200,
                ],
            ],
            'counts outside integer range preserve original counts' => [
                'cp' . $overflow . ',mp' . $oversized,
                [
                    'server.keywords' => [],
                    'unhandled.tags' => ['cp' . $overflow, 'mp' . $oversized],
                    'num_players' => 1,
                    'max_players' => 2,
                ],
            ],
            'largest representable counts are valid' => [
                'cp' . $maximum . ',mp' . $maximum,
                [
                    'server.keywords' => ['cp' => $maximum, 'mp' => $maximum],
                    'unhandled.tags' => [],
                    'num_players' => PHP_INT_MAX,
                    'max_players' => PHP_INT_MAX,
                ],
            ],
        ];
    }

    /**
     * @dataProvider playerCountCases
     */
    public function testPlayerCountResponseOrder($keywords, $playersFirst, $expected)
    {
        $info = "\xFF\xFF\xFF\xFFI\x11Rust Fixture\x00Procedural Map\x00rust\x00Rust\x00"
            . pack('vCCC', 0, 1, 2, 0) . "dw\x00\x01" . "1.0\x00\x20" . $keywords . "\x00";
        $player = "\x00Player\x00" . pack('V', 0) . pack('f', 0);
        $players = "\xFF\xFF\xFF\xFFD\x02" . $player . $player;
        $server = new \GameQ\Server(['type' => 'rust', 'host' => '127.0.0.1:28015']);
        $server->protocol()->packetResponse($playersFirst ? [$players, $info] : [$info, $players]);
        $result = $server->protocol()->processResponse();
        $normalized = (new \GameQ\Filters\Normalize())->apply($result, $server);

        $this->assertSame($expected, $result['num_players']);
        $this->assertSame($expected, $normalized['gq_numplayers']);
        $this->assertCount(2, $result['players']);
    }

    public function playerCountCases()
    {
        return [
            'info before player list' => ['mp400,cp300', false, 300],
            'player list before info' => ['mp400,cp300', true, 300],
            'zero players' => ['mp400,cp0', false, 0],
            'invalid keyword falls back to player list' => ['mp400,cp-1', false, 2],
            'missing keyword falls back to player list' => ['mp400', false, 2],
        ];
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
        \GameQ\Tests\MockDNS::mockHosts([
            'rtg.rustoria.uk' => '208.103.169.222'
        ]);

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
