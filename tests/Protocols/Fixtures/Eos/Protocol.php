<?php

namespace GameQ\Tests\Protocols\Fixtures\Eos;

/**
 * Routes EOS authentication through the real HTTP implementation to a local fixture.
 */
class Protocol extends \GameQ\Protocols\Eos
{
    protected $baseUrl;

    public function __construct($baseUrl, $grantType)
    {
        parent::__construct();
        $this->baseUrl = $baseUrl;
        $this->grant_type = $grantType;
    }

    public function authenticate()
    {
        return parent::authenticate();
    }

    protected function httpRequest($url, $headers, $postfields)
    {
        return parent::httpRequest($this->baseUrl . parse_url($url, PHP_URL_PATH), $headers, $postfields);
    }
}
