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

/**
 * Class Rust
 *
 * @package GameQ\Protocols
 * @author  Austin Bischoff <austin@codebeard.com>
 * @author  Nikolay Ipanyuk <rostov114@gmail.com>
 */
class Rust extends Source
{
    /**
     * Server keywords and accepted value patterns. Empty patterns represent flags.
     *
     * mp - Max players
     * cp - Current players
     * qp - Queue players
     * born - Time to create a new save / Wipe time (unixtime)
     * pt - Protocol type (rak - RakNet, sw - SteamNetworking)
     * h - Hash Assembly-CSharp.dll
     * v - Protocol version
     * cs - Build version
     * ts - Team size
     * st - Status server (ok - Normal work, rst - Server restarting)
     * $r - Ping region
     * gm - Game mode
     * oxide - Oxide/uMod (https://umod.org/)
     * carbon - Carbon (https://carbonmod.gg/)
     * modded - Modded flag
     *
     * @var array
     */
    private $server_keywords = [
        'mp' => '[0-9]+',
        'cp' => '[0-9]+',
        'qp' => '[0-9]+',
        'born' => '[0-9]+',
        'pt' => 'rak|sw',
        'h' => '[0-9a-f]+',
        'v' => '[0-9]+',
        'cs' => '.+',
        'ts' => '[0-9]+',
        'st' => 'ok|rst',
        '$r' => '.+',
        'gm' => '.+',
        'oxide' => '',
        'carbon' => '',
        'modded' => ''
    ];

    /**
     * Server tags (https://wiki.facepunch.com/rust/server-browser-tags)
     *
     * @type array
     */
    private $server_tags = [
        'monthly',
        'biweekly',
        'weekly',
        'vanilla',
        'hardcore',
        'softcore',
        'pve',
        'roleplay',
        'creative',
        'minigame',
        'training',
        'battlefield',
        'broyale',
        'builds',
        'tut',
        'premium',
        'primitive',
        'gamemode',
        'nexuszone'
    ];

    /**
     * Region tags (https://wiki.facepunch.com/rust/server-browser-tags)
     *
     * @type array
     */
    private $region_tags = [
        'na',
        'sa',
        'eu',
        'wa',
        'ea',
        'oc',
        'af'
    ];

    /**
     * Server tags compressed (https://wiki.facepunch.com/rust/server-browser-tags)
     *
     * @type array
     */
    private $compressed_tags = [
        'b' => 'biweekly',
        'c' => 'creative',
        'd' => 'training',
        'e' => 'minigame',
        'g' => 'gamemode',
        'h' => 'hardcore',
        'i' => 'battlefield',
        'j' => 'broyale',
        'k' => 'builds',
        'm' => 'monthly',
        'o' => 'oxide',
        'p' => 'pve',
        'q' => 'premium',
        'r' => 'roleplay',
        's' => 'softcore',
        't' => 'tut',
        'u' => 'primitive',
        'v' => 'vanilla',
        'w' => 'weekly',
        'x' => 'nexuszone',
        'y' => 'carbon',
        'z' => 'modded',
    ];

    /**
     * String name of this protocol class
     *
     * @var string
     */
    protected $name = 'rust';

    /**
     * Longer string name of this protocol class
     *
     * @var string
     */
    protected $name_long = "Rust";

    public function processResponse()
    {
        $results = parent::processResponse();
        if (isset($results['server.keywords']) && is_array($results['server.keywords'])) {
            foreach (['cp' => 'num_players', 'mp' => 'max_players'] as $keyword => $key) {
                if (isset($results['server.keywords'][$keyword])) {
                    $results[$key] = intval($results['server.keywords'][$keyword]);
                }
            }
        }

        return $results;
    }

    /**
     * Processing of server tags and more correct indication of the current number of players and the maximum number of players
     *
     * @param Buffer $buffer
     * @return mixed
     * @throws \GameQ\Exception\Protocol
     */
    protected function processDetails(Buffer $buffer)
    {
        $results = parent::processDetails($buffer);

        if (isset($results['keywords']) and strlen($results['keywords']) > 0) {
            $keywords = $this->expandCompressedTags(explode(',', $results['keywords']));

            if (sizeof($keywords) > 0) {
                $results = array_merge($results, $this->parseKeywords($keywords));
            }
        }

        return $results;
    }

    /**
     * Processing of compressed server tags
     *
     * @param array $keywords
     * @return array
     */
    private function expandCompressedTags(array $keywords)
    {
        $expanded = [];

        foreach ($keywords as $token) {
            $token = trim($token);

            if (!preg_match('/^(?:\^[a-z])+$/', $token)) {
                $expanded[] = $token;
                continue;
            }

            preg_match_all('/\^([a-z])/', $token, $matches);

            foreach ($matches[1] as $char) {
                if (isset($this->compressed_tags[$char])) {
                    $expanded[] = $this->compressed_tags[$char];
                } else {
                    $expanded[] = '^' . $char;
                }
            }
        }

        return $expanded;
    }


    /**
     * Parse ASCII Rust keywords, browser tags and regions.
     * Invalid values remain unhandled; player counts must fit a nonnegative PHP integer.
     *
     * @param array $keywords
     */
    protected function parseKeywords(array $keywords = [])
    {
        $result = [
            'server.keywords' => [],
            'unhandled.tags' => [],
            'server.tags' => []
        ];

        foreach ($keywords as $gametag) {
            $gametag = trim(strtolower($gametag));
            if ($gametag === '') {
                continue;
            }
            if (in_array($gametag, $this->server_tags)) {
                $result['server.tags'][] = $gametag;
                continue;
            }
            if (in_array($gametag, $this->region_tags)) {
                $result['region'] = strtoupper($gametag);
                continue;
            }

            $keyword = $this->parseServerKeyword($gametag);
            if (empty($keyword)) {
                $result['unhandled.tags'][] = $gametag;
            } else {
                $result['server.keywords'] = array_merge($result['server.keywords'], $keyword);
            }
        }

        return $result;
    }

    /**
     * Parse and validate one normalized server keyword.
     *
     * @param string $gametag
     * @return array
     */
    protected function parseServerKeyword($gametag)
    {
        foreach ($this->server_keywords as $server_keyword => $pattern) {
            if (!preg_match('/^' . preg_quote($server_keyword) . '(' . $pattern . ')$/D', $gametag, $matches)) {
                continue;
            }
            $value = $matches[1];
            if (in_array($server_keyword, ['cp', 'mp'], true)) {
                $number = ltrim($value, '0');
                $maximum = (string)PHP_INT_MAX;
                // Compare decimal strings to avoid overflow during validation.
                if (strlen($number) > strlen($maximum)
                    || (strlen($number) === strlen($maximum) && strcmp($number, $maximum) > 0)
                ) {
                    return [];
                }
            }

            return [$server_keyword => $value === '' ? true : $value];
        }

        return [];
    }
}
