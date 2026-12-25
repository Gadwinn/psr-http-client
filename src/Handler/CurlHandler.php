<?php

declare(strict_types=1);

namespace G\Http\Client\Handler;

use Psr\Http\Message\{RequestInterface, ResponseInterface};
use G\Http\Client\Exception\{ClientException, NetworkException, RequestException};
use CurlHandle;
use Throwable;

/**
 * Sends requests with ext-curl. The cURL handle is kept between requests so
 * that connections are reused.
 */
class CurlHandler implements HandlerInterface
{
    protected const DEFAULT_CONNECT_TIMEOUT = 10;
    /** Without a single byte during this many seconds, the transfer is given up. */
    protected const DEFAULT_STALL_TIMEOUT = 60;
    protected const STATUS_LINE_PARTS = 3;
    protected const HEADER_PARTS = 2;
    protected const METHOD_HEAD = 'HEAD';
    protected const METHODS_WITH_BODY = ['POST', 'PUT', 'PATCH'];
    /** RFC 9110 §5.6.2 */
    protected const REGEX_TOKEN = '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/D';
    protected const REGEX_TARGET = '/^[^\x00-\x20\x7F]+$/D';
    /** Without it, cURL announces any body as "application/x-www-form-urlencoded". */
    protected const NO_DEFAULT_CONTENT_TYPE = 'Content-Type:';
    protected const REGEX_LINE_BREAK = '/[\r\n\x00]/';
    /** cURL errors caused by the request itself rather than by the network. */
    protected const REQUEST_ERRORS = [CURLE_URL_MALFORMAT, CURLE_UNSUPPORTED_PROTOCOL];

    protected ?CurlHandle $ch = null;
    protected ResponseInterface $emptyResponse;
    protected ResponseInterface $response;
    protected string $lastHeaderName = '';
    protected bool $headersComplete = false;
    protected bool $bodyStarted = false;

    /**
     * @param array<int,mixed> $curlOptions Extra cURL options (timeouts, proxy, CA bundle...). The options the
     *                                      handler needs to build the response cannot be overridden.
     */
    public function __construct(protected array $curlOptions = [])
    {
    }

    public function handle(RequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $this->emptyResponse = $response;
        $this->response = $response;
        $this->lastHeaderName = '';
        $this->headersComplete = false;
        $this->bodyStarted = false;

        if ($this->ch !== null) {
            curl_reset($this->ch);
        } else {
            $this->ch = curl_init() ?: null;
        }

        if ($this->ch === null) {
            throw new NetworkException($request, 'Unable to initialise cURL.');
        }

        $options = $this->getCurlOptions($request);

        try {
            $accepted = curl_setopt_array($this->ch, $options);
        } catch (Throwable $exception) {
            throw new RequestException($request, 'Invalid cURL option: ' . $exception->getMessage(), 0, $exception);
        }

        // cURL stops at the first option it refuses: the request would go without the next ones.
        if (!$accepted) {
            $errno = curl_errno($this->ch);

            throw new RequestException($request, 'cURL refused an option: ' . curl_strerror($errno), $errno);
        }

        try {
            curl_exec($this->ch);
        } catch (Throwable $exception) {
            throw new ClientException($request, 'Invalid HTTP response: ' . $exception->getMessage(), 0, $exception);
        }
        $errno = curl_errno($this->ch);
        if ($errno !== CURLE_OK) {
            $error = curl_error($this->ch);

            throw in_array($errno, self::REQUEST_ERRORS, true)
                ? new RequestException($request, $error, $errno)
                : new NetworkException($request, $error, $errno);
        }

        if ($this->response->getBody()->isSeekable()) {
            $this->response->getBody()->rewind();
        }

        // PSR-18: a client that decodes the body must not keep the headers of the encoded one.
        $decoded = isset($options[CURLOPT_ENCODING]) && ($options[CURLOPT_HTTP_CONTENT_DECODING] ?? true);
        if ($decoded && $this->response->hasHeader('Content-Encoding')) {
            return $this->response->withoutHeader('Content-Encoding')->withoutHeader('Content-Length');
        }

        return $this->response;
    }

    /* --- */
    /**
     * @param RequestInterface $request
     *
     * @return array<int,mixed> The cURL options
     * @throws RequestException If the request cannot be written as an HTTP message.
     */
    protected function getCurlOptions(RequestInterface $request): array
    {
        $method = strtoupper($request->getMethod());
        $target = $request->getRequestTarget();

        if (preg_match(self::REGEX_TOKEN, $method) !== 1) {
            throw new RequestException($request, 'Invalid HTTP method.');
        }

        if (preg_match(self::REGEX_TARGET, $target) !== 1) {
            throw new RequestException($request, 'Invalid request target.');
        }

        $options = [
            CURLOPT_PROTOCOLS => $this->getProtocols(),
            // "/a/../b" is sent as it is: a signed URL would not match otherwise.
            CURLOPT_PATH_AS_IS => true,
            CURLOPT_CUSTOMREQUEST => $request->getMethod(),
            CURLOPT_URL => $this->getRequestUrl($request),
            CURLOPT_HTTP_VERSION => $this->getHttpVersion($request),
            CURLOPT_HTTPHEADER => $this->getHeaders($request),
            CURLOPT_HEADER => false,
            CURLOPT_HEADERFUNCTION => [$this, 'curlHeaderFunction'],
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_WRITEFUNCTION => [$this, 'curlWriteFunction'],
            // Redirects are returned to the caller, never followed.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_NOBODY => $method === self::METHOD_HEAD,
        ];

        $body = (string) $request->getBody();
        if ($body !== '' || in_array($method, self::METHODS_WITH_BODY, true)) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }

        // The other forms of target: "*", "host:port" and absolute.
        if (!str_starts_with($target, '/')) {
            $options[CURLOPT_REQUEST_TARGET] = $target;
        }

        $curlOptions = $this->curlOptions;
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            unset($curlOptions[CURLOPT_PROTOCOLS_STR]);
        }

        return $options + $curlOptions + [
            CURLOPT_CONNECTTIMEOUT => self::DEFAULT_CONNECT_TIMEOUT,
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => self::DEFAULT_STALL_TIMEOUT,
        ];
    }

    /**
     * The options of the user can restrict the protocols to one of the two, never add another.
     */
    protected function getProtocols(): int
    {
        $wanted = $this->curlOptions[CURLOPT_PROTOCOLS] ?? null;
        $names = defined('CURLOPT_PROTOCOLS_STR') ? $this->curlOptions[CURLOPT_PROTOCOLS_STR] ?? null : null;

        if (is_string($names)) {
            $names = array_map(trim(...), explode(',', strtolower($names)));
            $wanted = (in_array('http', $names, true) ? CURLPROTO_HTTP : 0)
                | (in_array('https', $names, true) ? CURLPROTO_HTTPS : 0);
        }

        $both = CURLPROTO_HTTP | CURLPROTO_HTTPS;

        return is_int($wanted) && ($wanted & $both) !== 0 ? $wanted & $both : $both;
    }

    protected function getHttpVersion(RequestInterface $request): int
    {
        return match ($request->getProtocolVersion()) {
            '1.0' => CURL_HTTP_VERSION_1_0,
            '1.1' => CURL_HTTP_VERSION_1_1,
            '2', '2.0' => CURL_HTTP_VERSION_2_0,
            '3', '3.0' => $this->supportsHttp3() ? CURL_HTTP_VERSION_3 : CURL_HTTP_VERSION_NONE,
            default => CURL_HTTP_VERSION_NONE,
        };
    }

    /**
     * The constants exist even when libcurl was built without HTTP/3.
     */
    protected function supportsHttp3(): bool
    {
        $features = (curl_version() ?: [])['features'] ?? null;

        return defined('CURL_HTTP_VERSION_3')
            && defined('CURL_VERSION_HTTP3')
            && is_int($features)
            && ($features & CURL_VERSION_HTTP3) !== 0;
    }

    protected function getRequestUrl(RequestInterface $request): string
    {
        $uri = $request->getUri();
        $target = $request->getRequestTarget();

        // Only an origin-form target ("/path?query") can replace the path of the URI.
        if (!str_starts_with($target, '/')) {
            return (string) $uri;
        }

        $url = '';
        if ($uri->getScheme() !== '') {
            $url .= $uri->getScheme() . ':';
        }
        if ($uri->getAuthority() !== '') {
            $url .= '//' . $uri->getAuthority();
        }

        return $url . $target;
    }

    /**
     * CURLOPT_HEADERFUNCTION
     *
     * @param CurlHandle $ch
     * @param string $data
     *
     * @return int
     * @throws \InvalidArgumentException If the response has an invalid status or header.
     */
    protected function curlHeaderFunction(CurlHandle $ch, string $data): int
    {
        $header = trim($data);
        if ($header === '') {
            $this->headersComplete = true;
            return strlen($data);
        }

        $folded = ltrim($data) !== $data;
        // Once the body has started, this is a trailer: a status line cannot come any more.
        if (stripos($header, 'HTTP/') === 0 && !$folded && !$this->bodyStarted) {
            // A new status line starts a new response: the headers of the
            // previous ones (1xx interim responses) are dropped (PSR-18).
            $parts = explode(' ', $header, self::STATUS_LINE_PARTS);
            $this->lastHeaderName = '';
            $this->headersComplete = false;
            $this->response = $this->emptyResponse
                ->withProtocolVersion(explode('/', $parts[0], self::HEADER_PARTS)[1])
                ->withStatus((int) ($parts[1] ?? 0), $parts[2] ?? '');
            return strlen($data);
        }

        // RFC 9110 §6.5.1: a trailer field must not be merged into the headers.
        if ($this->headersComplete) {
            return strlen($data);
        }

        $parts = explode(':', $header, self::HEADER_PARTS);
        if (isset($parts[1]) && !$folded) {
            $this->lastHeaderName = trim($parts[0]);
            $this->response = $this->response->withAddedHeader($this->lastHeaderName, trim($parts[1]));
        } elseif ($this->lastHeaderName !== '') {
            $this->response = $this->response->withAddedHeader($this->lastHeaderName, $header);
        }
        return strlen($data);
    }

    /**
     * CURLOPT_WRITEFUNCTION
     *
     * @param CurlHandle $ch
     * @param string $data
     *
     * @return int
     */
    protected function curlWriteFunction(CurlHandle $ch, string $data): int
    {
        $this->bodyStarted = true;

        return $this->response->getBody()->write($data);
    }

    /**
     * @param RequestInterface $request
     *
     * @return string[]
     * @throws RequestException If a header would add a line to the request.
     */
    protected function getHeaders(RequestInterface $request): array
    {
        $headers = [];

        foreach ($request->getHeaders() as $name => $values) {
            foreach ($values as $value) {
                if (preg_match(self::REGEX_LINE_BREAK, $name . $value) === 1) {
                    throw new RequestException($request, 'Invalid HTTP header.');
                }

                // "Name;" is the cURL syntax to send a header without value.
                $headers[] = $name . ($value !== '' ? ': ' . $value : ';');
            }
        }

        if (!$request->hasHeader('Content-Type')) {
            $headers[] = self::NO_DEFAULT_CONTENT_TYPE;
        }

        return $headers;
    }
}
