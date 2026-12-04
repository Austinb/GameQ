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
use GameQ\Result;

/**
 * Valve Source Engine Protocol Class (A2S)
 *
 * This class is used as the basis for all other source based servers
 * that rely on the source protocol for game querying.
 *
 * @SuppressWarnings(PHPMD.NumberOfChildren)
 *
 * @author Austin Bischoff <austin@codebeard.com>
 */
class Source extends Protocol
{
    // Source engine type constants
    const SOURCE_ENGINE = 0,
        GOLDSOURCE_ENGINE = 1;

    const A2S_INFO_REQUEST = "\xFF\xFF\xFF\xFF\x54Source Engine Query\x00";

    /**
     * Array of packets we want to look up.
     * Each key should correspond to a defined method in this or a parent class
     *
     * @var array
     */
    protected $packets = [
        self::PACKET_CHALLENGE => "\xFF\xFF\xFF\xFF\x56\x00\x00\x00\x00",
        self::PACKET_DETAILS   => self::A2S_INFO_REQUEST,
        self::PACKET_PLAYERS   => "\xFF\xFF\xFF\xFF\x55%s",
        self::PACKET_RULES     => "\xFF\xFF\xFF\xFF\x56%s",
    ];

    /**
     * Use the response flag to figure out what method to run
     *
     * @var array
     */
    protected $responses = [
        "\x49" => "processDetails", // I
        "\x6d" => "processDetailsGoldSource", // m, goldsource
        "\x44" => "processPlayers", // D
        "\x45" => "processRules", // E
    ];

    /**
     * The query protocol used to make the call
     *
     * @var string
     */
    protected $protocol = 'source';

    /**
     * String name of this protocol class
     *
     * @var string
     */
    protected $name = 'source';

    /**
     * Longer string name of this protocol class
     *
     * @var string
     */
    protected $name_long = "Source Server";

    /**
     * Define the Source engine type.  By default it is assumed to be Source
     *
     * @var int
     */
    protected $source_engine = self::SOURCE_ENGINE;

    /**
     * The client join link
     *
     * @var string
     */
    protected $join_link = "steam://connect/%s:%d/";

    /**
     * Normalize settings for this protocol
     *
     * @var array
     */
    protected $normalize = [
        // General
        'general' => [
            // target       => source
            'dedicated'  => 'dedicated',
            'gametype'   => 'game_descr',
            'hostname'   => 'hostname',
            'mapname'    => 'map',
            'maxplayers' => 'max_players',
            'mod'        => 'game_dir',
            'numplayers' => 'num_players',
            'password'   => 'password',
        ],
        // Individual
        'player'  => [
            'name'  => 'name',
            'score' => 'score',
            'time'  => 'time',
        ],
    ];

    /**
     * Wait for the first reply up to the query timeout.
     *
     * @param array $responses
     * @return bool
     */
    public function hasPendingResponse(array $responses)
    {
        return empty($responses);
    }

    /**
     * Skip unresolved player/rule requests without changing the stored templates.
     * INFO negotiates its own challenge independently.
     *
     * @param array|string $type
     * @return array|string
     */
    public function getPacket($type = [])
    {
        $packets = parent::getPacket($type);
        if ($type === '!' . self::PACKET_CHALLENGE) {
            foreach ([self::PACKET_PLAYERS, self::PACKET_RULES] as $packet_type) {
                // A valid binary token may itself contain "%s"; match only an unresolved placeholder.
                if (isset($packets[$packet_type]) && substr($packets[$packet_type], 5) === '%s') {
                    unset($packets[$packet_type]);
                }
            }
        }

        return $packets;
    }

    /**
     * Apply the preliminary challenge to player and rule requests, leaving INFO unchanged.
     *
     * @param \GameQ\Buffer $challenge_buffer
     * @return bool
     * @throws \GameQ\Exception\Protocol
     */
    public function challengeParseAndApply(Buffer $challenge_buffer)
    {
        // Skip the header
        $challenge_buffer->skip(4);

        if ($challenge_buffer->read() !== "\x41") {
            return true;
        }

        // Apply the challenge and return
        return $this->challengeApply($challenge_buffer->read(4));
    }

    /**
     * Process the response
     *
     * @return array
     * @throws \GameQ\Exception\Protocol
     */
    public function processResponse()
    {
        // Will hold the results when complete
        $results = [];

        $packets = $this->groupResponsePackets($this->packets_response);

        // Now that we have the packets sorted we need to iterate and process them
        foreach ($packets as $packet_id => $packet) {
            // We first need to off load split packets to combine them
            if (is_array($packet)) {
                $buffer = new Buffer($this->processPackets($packet_id, $packet));
            } else {
                $buffer = new Buffer($packet);
            }

            // Figure out what packet response this is for
            $response_type = $buffer->read(1);

            // Figure out which packet response this is
            if (!array_key_exists($response_type, $this->responses)) {
                throw new Exception(__METHOD__ . " response type '{$response_type}' is not valid");
            }

            // Now we need to call the proper method
            $results = array_merge(
                $results,
                call_user_func_array([$this, $this->responses[$response_type]], [$buffer])
            );

            unset($buffer);
        }

        // Free up memory
        unset($packets, $packet, $packet_id, $response_type);

        return $results;
    }

    /**
     * Authenticate unanswered queries only when explicitly challenged.
     *
     * @param array $responses
     * @return array
     */
    public function getFollowUpPackets(array $responses = [])
    {
        if (!isset($this->packets[self::PACKET_DETAILS])
            || $this->packets[self::PACKET_DETAILS] !== self::A2S_INFO_REQUEST
        ) {
            return [];
        }

        // Engine detection during inspection must not change the normal parser's state.
        $protocol = clone $this;
        try {
            return $protocol->getChallengeFollowUps($responses);
        } catch (Exception $exception) {
            // Normal parsing still reports malformed responses using the existing debug/offline handling.
            return [];
        }
    }

    /**
     * Remove the challenge control replies consumed by the query follow-up.
     *
     * @param array $responses
     * @return array
     */
    public function filterConsumedResponses(array $responses)
    {
        foreach ($responses as $key => $response) {
            if (strlen($response) === 9 && substr($response, 0, 5) === "\xFF\xFF\xFF\xFF\x41") {
                unset($responses[$key]);
            }
        }

        return array_values($responses);
    }

    // Internal methods

    /**
     * Use the most recently received challenge for requests without a data reply.
     *
     * @param array $responses
     * @return array
     * @throws \GameQ\Exception\Protocol
     */
    protected function getChallengeFollowUps(array $responses)
    {
        $header_lengths = [
            self::PACKET_DETAILS => strlen(self::A2S_INFO_REQUEST),
            self::PACKET_PLAYERS => 5,
            self::PACKET_RULES => 5,
        ];
        $follow_up_packets = array_intersect_key($this->getPacket('!' . self::PACKET_CHALLENGE), $header_lengths);
        $response_types = [
            "\x49" => self::PACKET_DETAILS,
            "\x6d" => self::PACKET_DETAILS,
            "\x44" => self::PACKET_PLAYERS,
            "\x45" => self::PACKET_RULES,
        ];
        $challenge = null;
        foreach ($this->groupResponsePackets($responses) as $packet_id => $packet) {
            if (is_array($packet)) {
                $packet = $this->processPackets($packet_id, $packet);
            }
            $response_type = substr($packet, 0, 1);
            if (isset($response_types[$response_type])) {
                unset($follow_up_packets[$response_types[$response_type]]);
            }
            if (strlen($packet) === 5 && $response_type === "\x41") {
                // A challenge carries no request type; cache the latest token for pending queries.
                $challenge = substr($packet, 1);
            }
        }
        if ($challenge === null) {
            return [];
        }
        foreach ($follow_up_packets as $packet_type => $packet) {
            $follow_up_packets[$packet_type] = substr($packet, 0, $header_lengths[$packet_type]) . $challenge;
        }

        return $follow_up_packets;
    }

    /**
     * Group single and split replies for parsing and query handshake inspection.
     *
     * @param array $responses
     * @return array
     * @throws \GameQ\Exception\Protocol
     */
    protected function groupResponsePackets(array $responses)
    {
        $packets = [];
        foreach ($responses as $response) {
            $buffer = new Buffer($response);
            $header = $buffer->readInt32Signed();
            if ($header == -1) {
                if ($buffer->lookAhead(1) == "\x6d") {
                    $this->source_engine = self::GOLDSOURCE_ENGINE;
                }
                $packets[] = $buffer->getBuffer();
                continue;
            }
            $packet_id = $buffer->readInt32Signed() + 10;
            $packets[$packet_id][] = $buffer->getBuffer();
        }

        return $packets;
    }

    /**
     * Reassemble split packets in fragment order, decompressing if necessary, then remove the response header.
     *
     * @SuppressWarnings(PHPMD.UnusedLocalVariable)
     *
     * @param       $packet_id
     * @param array $packets
     * @return string
     * @throws \GameQ\Exception\Protocol
     */
    protected function processPackets($packet_id, array $packets = [])
    {
        // Init array so we can order
        $packs = [];

        // We have multiple packets so we need to get them and order them
        foreach ($packets as $packet) {
            // Make a buffer so we can read this info
            $buffer = new Buffer($packet);

            // Gold source
            if ($this->source_engine == self::GOLDSOURCE_ENGINE) {
                // Grab the packet number (byte)
                $packet_number = $buffer->readInt8();
            } else {
                // Number of packets in this set (byte)
                $buffer->readInt8();

                // The current packet number (byte)
                $packet_number = $buffer->readInt8();
            }

            $packs[$packet_number] = $buffer->getBuffer();
            unset($buffer);
        }

        // Free some memory
        unset($packets, $packet);

        // Sort the packets by packet number
        ksort($packs);

        if ($this->source_engine == self::SOURCE_ENGINE) {
            if ($packet_id & 0x80000000) {
                $packs = [$this->decompressPackets($packs)];
            } elseif (substr(reset($packs), 0, 4) !== "\xFF\xFF\xFF\xFF") {
                // Legacy Source omits the size field. Inspect fragment zero, not arrival order.
                foreach ($packs as $packet_number => $packet) {
                    $buffer = new Buffer($packet);
                    $buffer->readInt16Signed();
                    $packs[$packet_number] = $buffer->getBuffer();
                }
            }
        }

        // The response header belongs to fragment zero, not the first datagram received.
        $buffer = new Buffer(implode("", $packs));
        $buffer->read(4);

        return $buffer->getBuffer();
    }

    /**
     * Decompress an ordered Source 2006 response and validate its length and CRC32.
     *
     * @param array $packets
     * @return string
     * @throws \GameQ\Exception\Protocol
     */
    protected function decompressPackets(array $packets)
    {
        if (!function_exists('bzdecompress')) {
            // @codeCoverageIgnoreStart
            throw new Exception('Bzip2 is not installed. See http://www.php.net/manual/en/book.bzip2.php for more info.');
            // @codeCoverageIgnoreEnd
        }
        if (!isset($packets[0])) {
            throw new Exception('Missing first compressed Source fragment.');
        }

        // Compression metadata belongs only to fragment zero; the stream spans all fragments.
        $buffer = new Buffer($packets[0]);
        $packet_length = $buffer->readInt32();
        $checksum = $buffer->read(4);
        $packets[0] = $buffer->getBuffer();
        $result = bzdecompress(implode('', $packets));
        if (!is_string($result)) {
            throw new Exception('Unable to decompress Source response: bzip2 returned ' . var_export($result, true));
        }
        if (strlen($result) != $packet_length) {
            throw new Exception(
                "Decompressed response length mismatch: expected {$packet_length}, received " . strlen($result)
            );
        }
        if (pack('V', crc32($result)) !== $checksum) {
            throw new Exception('CRC32 checksum mismatch for compressed Source response.');
        }

        return $result;
    }

    /**
     * Handles processing the details data into a usable format
     *
     * @param \GameQ\Buffer $buffer
     * @return mixed
     * @throws \GameQ\Exception\Protocol
     */
    protected function processDetails(Buffer $buffer)
    {
        // Set the result to a new result instance
        $result = new Result();

        $result->add('protocol', $buffer->readInt8());
        $result->add('hostname', $buffer->readString());
        $result->add('map', $buffer->readString());
        $result->add('game_dir', $buffer->readString());
        $result->add('game_descr', $buffer->readString());
        $result->add('steamappid', $buffer->readInt16());
        $result->add('num_players', $buffer->readInt8());
        $result->add('max_players', $buffer->readInt8());
        $result->add('num_bots', $buffer->readInt8());
        $result->add('dedicated', $buffer->read());
        $result->add('os', $buffer->read());
        $result->add('password', $buffer->readInt8());
        $result->add('secure', $buffer->readInt8());

        // Special result for The Ship only (appid=2400)
        if ($result->get('steamappid') == 2400) {
            $result->add('game_mode', $buffer->readInt8());
            $result->add('witness_count', $buffer->readInt8());
            $result->add('witness_time', $buffer->readInt8());
        }

        $result->add('version', $buffer->readString());

        // Because of php 5.4...
        $edfCheck = $buffer->lookAhead(1);

        // Extra data flag
        if (!empty($edfCheck)) {
            $edf = $buffer->readInt8();

            if ($edf & 0x80) {
                $result->add('port', $buffer->readInt16());
            }

            if ($edf & 0x10) {
                $result->add('steam_id', $buffer->readInt64());
            }

            if ($edf & 0x40) {
                $result->add('sourcetv_port', $buffer->readInt16());
                $result->add('sourcetv_name', $buffer->readString());
            }

            if ($edf & 0x20) {
                $result->add('keywords', $buffer->readString());
            }

            if ($edf & 0x01) {
                $result->add('game_id', $buffer->readInt64());
            }

            unset($edf);
        }

        unset($buffer);

        return $result->fetch();
    }

    /**
     * Handles processing the server details from goldsource response
     *
     * @param \GameQ\Buffer $buffer
     * @return array
     * @throws \GameQ\Exception\Protocol
     */
    protected function processDetailsGoldSource(Buffer $buffer)
    {
        // Set the result to a new result instance
        $result = new Result();

        $result->add('address', $buffer->readString());
        $result->add('hostname', $buffer->readString());
        $result->add('map', $buffer->readString());
        $result->add('game_dir', $buffer->readString());
        $result->add('game_descr', $buffer->readString());
        $result->add('num_players', $buffer->readInt8());
        $result->add('max_players', $buffer->readInt8());
        $result->add('version', $buffer->readInt8());
        $result->add('dedicated', $buffer->read());
        $result->add('os', $buffer->read());
        $result->add('password', $buffer->readInt8());

        // Mod section
        $result->add('ismod', $buffer->readInt8());

        // We only run these if ismod is 1 (true)
        if ($result->get('ismod') == 1) {
            $result->add('mod_urlinfo', $buffer->readString());
            $result->add('mod_urldl', $buffer->readString());
            $buffer->skip();
            $result->add('mod_version', $buffer->readInt32Signed());
            $result->add('mod_size', $buffer->readInt32Signed());
            $result->add('mod_type', $buffer->readInt8());
            $result->add('mod_cldll', $buffer->readInt8());
        }

        $result->add('secure', $buffer->readInt8());
        $result->add('num_bots', $buffer->readInt8());

        unset($buffer);

        return $result->fetch();
    }

    /**
     * Handles processing the player data into a usable format
     *
     * @param \GameQ\Buffer $buffer
     * @return mixed
     * @throws \GameQ\Exception\Protocol
     */
    protected function processPlayers(Buffer $buffer)
    {
        // Set the result to a new result instance
        $result = new Result();

        // Pull out the number of players
        $num_players = $buffer->readInt8();

        // Player count
        $result->add('num_players', $num_players);

        // No players so no need to look any further
        if ($num_players == 0) {
            return $result->fetch();
        }

        // Players list
        while ($buffer->getLength()) {
            $result->addPlayer('id', $buffer->readInt8());
            $result->addPlayer('name', $buffer->readString());
            $result->addPlayer('score', $buffer->readInt32Signed());
            $result->addPlayer('time', $buffer->readFloat32());
        }

        unset($buffer);

        return $result->fetch();
    }

    /**
     * Handles processing the rules data into a usable format
     *
     * @param \GameQ\Buffer $buffer
     * @return mixed
     * @throws \GameQ\Exception\Protocol
     */
    protected function processRules(Buffer $buffer)
    {
        // Set the result to a new result instance
        $result = new Result();

        // Count the number of rules
        $num_rules = $buffer->readInt16Signed();

        // Add the count of the number of rules this server has
        $result->add('num_rules', $num_rules);

        // Rules
        while ($buffer->getLength()) {
            $result->add($buffer->readString(), $buffer->readString());
        }

        unset($buffer);

        return $result->fetch();
    }
}
