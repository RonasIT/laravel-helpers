<?php

namespace RonasIT\Support\Tests\Support\Traits;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RonasIT\Support\Traits\MockTrait;
use Throwable;

trait HttpRequestServiceMockTrait
{
    use MockTrait;

    protected array $guzzleHistory = [];

    /**
     * Mocks the Client methods themselves, so expected calls and their arguments are asserted
     */
    protected function mockGuzzleClient($method, $arguments, $response = null): void
    {
        $this->mockClass(Client::class, [
            $this->functionCall($method, $arguments, $response ?? new GuzzleResponse(200, [])),
        ]);
    }

    /**
     * Binds a real Client that returns the given responses (or throws the given exceptions) in order
     * and records the sent requests, see getSentRequest()
     */
    protected function mockGuzzleResponses(ResponseInterface|Throwable ...$queue): void
    {
        $handler = HandlerStack::create(new MockHandler($queue));
        $handler->push(Middleware::history($this->guzzleHistory));

        $this->app->instance(Client::class, new Client(['handler' => $handler]));
    }

    protected function getSentRequest(int $index = 0): RequestInterface
    {
        return $this->guzzleHistory[$index]['request'];
    }
}
