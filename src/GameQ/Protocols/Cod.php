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

/**
 * Call of Duty Protocol Class
 *
 * Shared normalization for Quake3-based Call of Duty games.
 *
 * @package GameQ\Protocols
 *
 * @author  Wilson Jesus <>
 */
class Cod extends Quake3
{
    /**
     * String name of this protocol class
     *
     * @var string
     */
    protected $name = 'cod';

    /**
     * Longer string name of this protocol class
     *
     * @var string
     */
    protected $name_long = "Call of Duty";

    /**
     * @return array
     */
    public function getNormalize()
    {
        $normalize = parent::getNormalize();
        $normalize['general']['gametype'] = 'g_gametype';
        $normalize['general']['mod'] = ['_Mod', 'fs_game'];

        return $normalize;
    }
}
