<?php

declare(strict_types=1);

namespace G\Http\Client\Tests\Handler;

use CurlHandle;
use G\Http\Client\Exception\RequestException;
use G\Http\Client\Handler\CurlHandler;
use G\Http\Client\Tests\Fixtures\Request;
use G\Http\Client\Tests\Fixtures\Response;
use G\Http\Client\Tests\Fixtures\Uri;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Unit tests of the response parsing and of the cURL options, without any network access.
 */
final class CurlHandlerTest extends TestCase
{
    /**
     * Handler exposing its protected parts.
     */
    private function handler(array $curlOptions = []): CurlHandler
    {
        return new class ($curlOptions) extends CurlHandler {
            /**
             * @param string[] $lines
             * @param int|null $bodyAt Line before which the body is received
             */
            public function parse(array $lines, ?int $bodyAt = null): ResponseInterface
            {
                $this->emptyResponse = $this->response = new Response();
                $this->lastHeaderName = '';
                $ch = curl_init();
                assert($ch instanceof CurlHandle);

                foreach ($lines as $index => $line) {
                    if ($index === $bodyAt) {
                        $this->curlWriteFunction($ch, 'body');
                    }
                    $this->curlHeaderFunction($ch, $line . "\r\n");
                }

                return $this->response;
            }

            /**
             * @return array<int, mixed>
             */
            public function options(RequestInterface $request): array
            {
                return $this->getCurlOptions($request);
            }
        };
    }

    public function testStatusLineAndHeadersAreParsed(): void
    {
        $response = $this->handler()->parse([
            'HTTP/1.1 404 Not Found',
            'Content-Type: text/html; charset=utf-8',
            'X-Time: 12:30:00',
            '',
        ]);

        $this->assertSame('1.1', $response->getProtocolVersion());
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('Not Found', $response->getReasonPhrase());
        $this->assertSame('text/html; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame('12:30:00', $response->getHeaderLine('X-Time'));
    }

    public function testStatusLineWithoutReasonPhrase(): void
    {
        $response = $this->handler()->parse(['HTTP/2 200', '']);

        $this->assertSame('2', $response->getProtocolVersion());
        $this->assertSame(200, $response->getStatusCode());
    }

    public function testInterimResponsesAreDropped(): void
    {
        // PSR-18: the client must reassemble a multi-step 1xx response itself.
        $response = $this->handler()->parse([
            'HTTP/1.1 100 Continue',
            'X-Interim: yes',
            '',
            'HTTP/1.1 200 OK',
            'X-Final: yes',
            '',
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertFalse($response->hasHeader('X-Interim'));
        $this->assertSame('yes', $response->getHeaderLine('X-Final'));
    }

    public function testRepeatedAndFoldedHeaders(): void
    {
        $response = $this->handler()->parse([
            'HTTP/1.1 200 OK',
            'Set-Cookie: a=1',
            'Set-Cookie: b=2',
            'X-Folded: first',
            ' second',
            '',
        ]);

        $this->assertSame(['a=1', 'b=2'], $response->getHeader('Set-Cookie'));
        $this->assertSame(['first', 'second'], $response->getHeader('X-Folded'));
    }

    public function testRequiredOptionsCannotBeOverridden(): void
    {
        $request = new Request('GET', new Uri('http://example.test/path?q=1'));
        $options = $this->handler([
            CURLOPT_URL => 'http://other.test/',
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_PROTOCOLS => CURLPROTO_FILE,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 2,
        ])->options($request);

        $this->assertSame('http://example.test/path?q=1', $options[CURLOPT_URL]);
        $this->assertFalse($options[CURLOPT_FOLLOWLOCATION]);
        $this->assertSame(CURLPROTO_HTTP | CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
        $this->assertSame(5, $options[CURLOPT_TIMEOUT]);
        $this->assertSame(2, $options[CURLOPT_CONNECTTIMEOUT]);
        $this->assertSame(['Host: example.test', 'Content-Type:'], $options[CURLOPT_HTTPHEADER]);
        $this->assertArrayNotHasKey(CURLOPT_POSTFIELDS, $options);
    }

    public function testDefaultOptions(): void
    {
        $options = $this->handler()->options(new Request('GET', new Uri('http://example.test/')));

        $this->assertSame(10, $options[CURLOPT_CONNECTTIMEOUT]);
        $this->assertSame(60, $options[CURLOPT_LOW_SPEED_TIME]);
        $this->assertSame(1, $options[CURLOPT_LOW_SPEED_LIMIT]);
        $this->assertSame(CURLPROTO_HTTP | CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
    }

    public function testProtocolsCanOnlyBeRestricted(): void
    {
        $request = new Request('GET', new Uri('https://example.test/'));
        $both = CURLPROTO_HTTP | CURLPROTO_HTTPS;
        $cases = [[CURLOPT_PROTOCOLS, CURLPROTO_HTTPS, CURLPROTO_HTTPS], [CURLOPT_PROTOCOLS, CURLPROTO_ALL, $both]];
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $cases[] = [CURLOPT_PROTOCOLS_STR, 'HTTPS, file', CURLPROTO_HTTPS];
            $cases[] = [CURLOPT_PROTOCOLS_STR, 'all', $both];
        }

        foreach ($cases as [$option, $value, $expected]) {
            $options = $this->handler([$option => $value])->options($request);
            $this->assertSame($expected, $options[CURLOPT_PROTOCOLS]);
            $this->assertCount(1, array_intersect_key($options, array_flip(array_column($cases, 0))));
        }
    }

    public function testNonOriginFormTargetIsSentAsItIs(): void
    {
        $request = (new Request('OPTIONS', new Uri('http://example.test/path')))->withRequestTarget('*');

        $options = $this->handler()->options($request);

        $this->assertSame('http://example.test/path', $options[CURLOPT_URL]);
        $this->assertSame('*', $options[CURLOPT_REQUEST_TARGET]);
    }

    public function testTrailersAreIgnored(): void
    {
        $response = $this->handler()->parse(['HTTP/1.1 200 OK', 'X-Role: user', '', 'X-Role: admin', '']);

        $this->assertSame(['user'], $response->getHeader('X-Role'));
    }

    public function testStatusLineAmongTheTrailersIsIgnored(): void
    {
        $response = $this->handler()->parse(['HTTP/1.1 200 OK', 'X-A: 1', '', 'HTTP/1.1 500 Error', 'X-B: 2', ''], 3);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('1', $response->getHeaderLine('X-A'));
        $this->assertFalse($response->hasHeader('X-B'));
    }

    public function testFoldedLineCannotStartAResponse(): void
    {
        $response = $this->handler()->parse(['HTTP/1.1 200 OK', 'X-Folded: first', ' HTTP/1.1 500 Error', '']);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['first', 'HTTP/1.1 500 Error'], $response->getHeader('X-Folded'));
    }

    public function testFoldedLineCannotStartAHeader(): void
    {
        $response = $this->handler()->parse(['HTTP/1.1 200 OK', 'X-Folded: first', ' X-Role: admin', '']);

        $this->assertFalse($response->hasHeader('X-Role'));
        $this->assertSame(['first', 'X-Role: admin'], $response->getHeader('X-Folded'));
    }

    /**
     * The fixtures accept anything, as a lax PSR-7 implementation would.
     */
    public function testRequestSmugglingIsRefused(): void
    {
        $uri = new Uri('http://example.test/');
        $requests = [
            new Request("GET / HTTP/1.1\r\nX-A: 1\r\n\r\nGET", $uri),
            (new Request('GET', $uri))->withRequestTarget("/ HTTP/1.1\r\nX-A: 1"),
            (new Request('GET', $uri))->withHeader('X-B', "1\r\nX-A: 1"),
        ];

        foreach ($requests as $request) {
            try {
                $this->handler()->options($request);
                $this->fail('The request was accepted.');
            } catch (RequestException $exception) {
                $this->assertSame($request, $exception->getRequest());
            }
        }
    }

    public function testProtocolVersions(): void
    {
        $request = new Request('GET', new Uri('http://example.test/'));
        $handler = $this->handler();

        $this->assertSame(
            CURL_HTTP_VERSION_1_0,
            $handler->options($request->withProtocolVersion('1.0'))[CURLOPT_HTTP_VERSION]
        );
        $this->assertSame(
            CURL_HTTP_VERSION_2_0,
            $handler->options($request->withProtocolVersion('2'))[CURLOPT_HTTP_VERSION]
        );
        $this->assertSame(
            CURL_HTTP_VERSION_2_0,
            $handler->options($request->withProtocolVersion('2.0'))[CURLOPT_HTTP_VERSION]
        );
        $this->assertSame(
            CURL_HTTP_VERSION_NONE,
            $handler->options($request->withProtocolVersion('9.9'))[CURLOPT_HTTP_VERSION]
        );
    }
}
