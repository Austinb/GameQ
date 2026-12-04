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
use GameQ\Helpers\Str;
use GameQ\Protocol;
use GameQ\Result;

/**
 * GameSpy3 Protocol class
 *
 * Given the ability for non utf-8 characters to be used as hostnames, player names, etc... this
 * version returns all strings utf-8 encoded.  To access the proper version of a
 * string response you must use Str::utf8ToIso() on the specific response.
 *
 * @author Austin Bischoff <austin@codebeard.com>
 */
class Gamespy3 extends Protocol
{
    /**
     * Array of packets we want to look up.
     * Each key should correspond to a defined method in this or a parent class
     *
     * @var array
     */
    protected $packets = [
        self::PACKET_CHALLENGE => "\xFE\xFD\x09\x10\x20\x30\x40",
        self::PACKET_ALL       => "\xFE\xFD\x00\x10\x20\x30\x40%s\xFF\xFF\xFF\x01",
    ];

    /**
     * The query protocol used to make the call
     *
     * @var string
     */
    protected $protocol = 'gamespy3';

    /**
     * String name of this protocol class
     *
     * @var string
     */
    protected $name = 'gamespy3';

    /**
     * Longer string name of this protocol class
     *
     * @var string
     */
    protected $name_long = "GameSpy3 Server";

    /**
     * This defines the split between the server info and player/team info.
     * This value can vary by game. This value is the default split.
     *
     * @var string
     */
    protected $packetSplit = "/\\x00\\x00\\x01/m";

    /**
     * Whether valid UTF-8 detail strings should bypass ISO-8859-1 conversion.
     *
     * @var bool
     */
    protected $preserveUtf8 = false;

    /**
     * Parse the challenge response and apply it to all the packet types
     *
     * @param \GameQ\Buffer $challenge_buffer
     *
     * @return bool
     * @throws \GameQ\Exception\Protocol
     */
    public function challengeParseAndApply(Buffer $challenge_buffer)
    {
        // Pull out the challenge
        $challenge = substr(preg_replace("/[^0-9\-]/si", "", $challenge_buffer->getBuffer()), 1);

        // By default, no challenge result (see #197)
        $challenge_result = '';

        // Check for valid challenge (see #197)
        if ($challenge) {
            // Encode chellenge result
            $challenge_result = sprintf(
                "%c%c%c%c",
                ($challenge >> 24),
                ($challenge >> 16),
                ($challenge >> 8),
                ($challenge >> 0)
            );
        }

        // Apply the challenge and return
        return $this->challengeApply($challenge_result);
    }

    /**
     * Process the response
     *
     * @return array
     * @throws \GameQ\Exception\Protocol
     */
    public function processResponse()
    {
        // Holds the processed packets
        $processed = [];

        // Iterate over the packets
        foreach ($this->packets_response as $response) {
            // Make a buffer
            $buffer = new Buffer($response, Buffer::NUMBER_TYPE_BIGENDIAN);

            // Packet type = 0
            $buffer->readInt8();

            // Session Id
            $buffer->readInt32();

            // We need to burn the splitnum\0 because it is not used
            $buffer->skip(9);

            // Get the id
            $id = $buffer->readInt8();

            // Burn next byte not sure what it is used for
            $buffer->skip(1);

            // Add this packet to the processed
            $processed[$id] = $buffer->getBuffer();

            unset($buffer, $id);
        }

        // Sort packets, reset index
        ksort($processed);

        // Offload cleaning up the packets if they happen to be split
        $packets = $this->cleanPackets(array_values($processed));

        // Split the packets by type general and the rest (i.e. players & teams)
        $split = preg_split($this->packetSplit, implode('', $packets));

        // Create a new result
        $result = new Result();

        // Assign variable due to pass by reference in PHP 7+
        $buffer = new Buffer($split[0], Buffer::NUMBER_TYPE_BIGENDIAN);

        // First key should be server details and rules
        $this->processDetails($buffer, $result);

        // The rest should be the player and team information, if it exists
        if (array_key_exists(1, $split)) {
            $buffer = new Buffer($split[1], Buffer::NUMBER_TYPE_BIGENDIAN);
            $this->processPlayersAndTeams($buffer, $result);
        }

        unset($buffer);

        return $result->fetch();
    }

    // Internal methods

    /**
     * Handles cleaning up packets since the responses can be a bit "dirty"
     *
     * @param array $packets
     *
     * @return array
     * @throws \GameQ\Exception\Protocol
     */
    protected function cleanPackets(array $packets = [])
    {
        $packets = $this->cleanSplitFields($packets);
        $count = count($packets);
        for ($i = 1; $i < $count; $i++) {
            $this->cleanContinuation($packets, $i);
        }

        return $packets;
    }

    /**
     * Remove identifiable partial detail keys and player/team headers.
     *
     * @param array $packets
     * @return array
     */
    private function cleanSplitFields(array $packets)
    {
        $oddDetails = $this->hasOddDetailTokens($packets);
        $detailCandidates = [];
        $previous = '';
        $count = count($packets);

        for ($i = 0; $i < $count - 1; $i++) {
            $previous .= $packets[$i];
            $fragment = $this->splitFieldFragment($previous, $packets[$i], $packets[$i + 1]);
            if ($fragment === false) {
                continue;
            }

            $sections = preg_split($this->packetSplit, $previous, 2);
            if (count($sections) === 1) {
                $beforeFragment = substr($previous, 0, -strlen($fragment) - 1);
                if (substr_count($beforeFragment, "\x00") % 2 === 0) {
                    $detailCandidates[] = [$i, strlen($fragment) + 1];
                }
            } elseif ($this->isSplitGroupHeader($sections[1], $fragment, $packets[$i + 1])) {
                $packets[$i] = substr($packets[$i], 0, -strlen($fragment) - 1);
                $previous = substr($previous, 0, -strlen($fragment) - 1);
            }
        }

        // An odd number of detail tokens identifies one extra fragment, but not which
        // one when multiple boundaries could equally be ordinary key/value pairs.
        if ($oddDetails && count($detailCandidates) === 1) {
            $candidate = $detailCandidates[0];
            $packets[$candidate[0]] = substr($packets[$candidate[0]], 0, -$candidate[1]);
        }

        return $packets;
    }

    /**
     * @param array $packets
     * @return bool
     */
    private function hasOddDetailTokens(array $packets)
    {
        $details = preg_split($this->packetSplit, implode('', $packets), 2);
        $data = $details[0];
        if (count($details) === 1 && substr($data, -1) === "\x00") {
            $data = substr($data, 0, -1);
        }

        return $data !== '' && (substr_count($data, "\x00") + 1) % 2 !== 0;
    }

    /**
     * @param string $previous
     * @param string $packet
     * @param string $nextPacket
     * @return string|bool
     */
    private function splitFieldFragment($previous, $packet, $nextPacket)
    {
        if (substr($packet, -1) !== "\x00" || strpos($nextPacket, "\x00") === false) {
            return false;
        }
        $withoutTerminator = substr($previous, 0, -1);
        $lastNull = strrpos($withoutTerminator, "\x00");
        $fragment = substr($withoutTerminator, $lastNull === false ? 0 : $lastNull + 1);
        $next = strstr($nextPacket, "\x00", true);
        $name = $fragment;
        if (count(preg_split($this->packetSplit, $previous, 2)) > 1) {
            $name = ltrim($fragment, "\x01\x02");
        }
        if ($name === '' || strlen($name) >= strlen($next)
            || strpos($next, $name) !== 0 || strlen($packet) < strlen($fragment) + 1
        ) {
            return false;
        }

        return $fragment;
    }

    /**
     * Remove repeated column headers and partial values from continuation packets.
     *
     * @param array $packets
     * @param int $index
     * @return void
     */
    private function cleanContinuation(array &$packets, $index)
    {
        $buffer = new Buffer($packets[$index], Buffer::NUMBER_TYPE_BIGENDIAN);
        $prefix = $buffer->readString();
        $previous = implode('', array_slice($packets, 0, $index));
        $sections = preg_split($this->packetSplit, $previous, 2);
        if (count($sections) < 2 || $prefix == null
            || $this->lastGroupHeader($sections[1]) !== $prefix
            || !strstr($packets[$index - 1], $prefix)
        ) {
            return;
        }

        $prior = substr($packets[$index - 1], 0, -1);
        $lastNull = strrpos($prior, "\x00");
        $fragment = substr($prior, $lastNull === false ? 0 : $lastNull + 1);
        $continuation = substr($packets[$index], strlen($prefix) + 2);
        $nextValue = strstr($continuation, "\x00", true);
        if ($fragment !== '' && $nextValue !== false && strpos($nextValue, $fragment) !== false) {
            $packets[$index - 1] = preg_replace("#(\\x00[^\\x00]+\\x00)$#", "\x00", $packets[$index - 1]);
        }
        $packets[$index] = $continuation;
    }

    /**
     * @param string $section
     * @return string
     */
    private function lastGroupHeader($section)
    {
        $header = '';
        foreach (explode("\x00\x00", $section) as $group) {
            if (strpos($group, "\x00") === false
                && (substr($group, -1) === '_' || substr($group, -2) === '_t')
            ) {
                $header = ltrim($group, "\x01\x02");
            }
        }

        return $header;
    }

    /**
     * Determine whether a truncated token occupies a player/team column header.
     *
     * @param string $section
     * @param string $fragment
     * @param string $nextPacket
     * @return bool
     */
    private function isSplitGroupHeader($section, $fragment, $nextPacket)
    {
        $next = strstr($nextPacket, "\x00", true);
        if (substr($next, -1) !== '_' && substr($next, -2) !== '_t') {
            return false;
        }
        $before = substr($section, 0, -strlen($fragment) - 1);
        if ($before === '') {
            return true;
        }
        if (substr($before, -2) !== "\x00\x00") {
            return false;
        }
        $groups = explode("\x00\x00", substr($before, 0, -2));
        $last = end($groups);

        return substr($last, -1) !== '_' && substr($last, -2) !== '_t';
    }

    /**
     * Handles processing the details data into a usable format
     *
     * @param \GameQ\Buffer $buffer
     * @param \GameQ\Result $result
     * @return void
     * @throws \GameQ\Exception\Protocol
     */
    protected function processDetails(Buffer &$buffer, Result &$result)
    {
        // We go until we hit an empty key
        while ($buffer->getLength()) {
            $key = $buffer->readString();
            if (strlen($key) == 0) {
                break;
            }
            $value = $buffer->readString();
            $result->add(
                $key,
                ($this->preserveUtf8 && preg_match('//u', $value) === 1) ? $value : Str::isoToUtf8($value)
            );
        }
    }

    /**
     * Handles processing the player and team data into a usable format
     *
     * @param \GameQ\Buffer $buffer
     * @param \GameQ\Result $result
     */
    protected function processPlayersAndTeams(Buffer &$buffer, Result &$result)
    {
        /*
         * Explode the data into groups. First is player, next is team (item_t)
         * Each group should be as follows:
         *
         * [0] => item_
         * [1] => information for item_
         * ...
         */
        $data = explode("\x00\x00", $buffer->getBuffer());

        // By default item_group is blank, this will be set for each loop thru the data
        $item_group = '';

        // By default the item_type is blank, this will be set on each loop
        $item_type = '';

        // Save count as variable
        $count = count($data);

        // Loop through all of the $data for information and pull it out into the result
        for ($x = 0; $x < $count - 1; $x++) {
            // Pull out the item
            $item = $data[$x];
            // If this is an empty item, move on
            if ($item == '' || $item == "\x00") {
                continue;
            }
            /*
            * Left as reference:
            *
            * Each block of player_ and team_t have preceding junk chars
            *
            * player_ is actually \x01player_
            * team_t is actually \x00\x02team_t
            *
            * Probably a by-product of the change to exploding the data from the original.
            *
            * For now we just strip out these characters
            */
            // Check to see if $item has a _ at the end, this is player info
            if (substr($item, -1) == '_') {
                // Set the item group
                $item_group = 'players';
                // Set the item type, rip off any trailing stuff and bad chars
                $item_type = rtrim(str_replace("\x01", '', $item), '_');
            } elseif (substr($item, -2) == '_t') {
                // Check to see if $item has a _t at the end, this is team info
                // Set the item group
                $item_group = 'teams';
                // Set the item type, rip off any trailing stuff and bad chars
                $item_type = rtrim(str_replace(["\x00", "\x02"], '', $item), '_t');
            } else {
                // We can assume it is data belonging to a previously defined item

                // Make a temp buffer so we have easier access to the data
                $buf_temp = new Buffer($item, Buffer::NUMBER_TYPE_BIGENDIAN);
                // Get the values
                while ($buf_temp->getLength()) {
                    // No value so break the loop, end of string
                    if (($val = $buf_temp->readString()) === '') {
                        break;
                    }
                    // Add the value to the proper item in the correct group
                    $result->addSub($item_group, $item_type, Str::isoToUtf8(trim($val)));
                }
                // Unset our buffer
                unset($buf_temp);
            }
        }
        // Free up some memory
        unset($count, $data, $item, $item_group, $item_type, $val);
    }
}
