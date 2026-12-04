<?php
/**
 * This file is part of GameQ.
 *
 * GameQ is free software; you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

namespace GameQ\Query;

interface AdditionalHttp
{
    /**
     * @param array $result
     * @return array|null
     */
    public function additionalHttpRequest(array &$result);

    /**
     * @param array $result
     * @param array $response
     * @return void
     */
    public function applyAdditionalHttpResponse(array &$result, array $response);
}
