<?php

namespace GameQ\Tests\Protocols\Fixtures\Eos;

class SquadProtocol extends \GameQ\Protocols\Squad
{
    public $requests = [];
    private $fixtureResponses;

    public function __construct(array $options, array $responses)
    {
        parent::__construct($options);
        $this->fixtureResponses = $responses;
    }

    protected function httpRequest($url, $headers, $postfields)
    {
        $this->requests[] = ['url' => $url, 'headers' => $headers, 'body' => $postfields];
        $response = array_shift($this->fixtureResponses);
        $this->packets_response[] = json_encode($response);
        return $response;
    }
}
