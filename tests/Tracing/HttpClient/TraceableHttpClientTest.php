<?php

declare(strict_types=1);

namespace Sentry\SentryBundle\Tests\Tracing\HttpClient;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\NullLogger;
use Sentry\ClientInterface;
use Sentry\NoOpClient;
use Sentry\Options;
use Sentry\SentryBundle\Sentry;
use Sentry\SentryBundle\Tests\Tracing\HttpClient\Fixtures\BackedEnumFixture;
use Sentry\SentryBundle\Tracing\HttpClient\AbstractTraceableResponse;
use Sentry\SentryBundle\Tracing\HttpClient\TraceableHttpClient;
use Sentry\SentrySdk;
use Sentry\Tracing\PropagationContext;
use Sentry\Tracing\SpanId;
use Sentry\Tracing\SpanStatus;
use Sentry\Tracing\TraceId;
use Sentry\Tracing\Transaction;
use Sentry\Tracing\TransactionContext;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Service\ResetInterface;

final class TraceableHttpClientTest extends TestCase
{
    /**
     * @var MockObject&Sentry
     */
    private $sentry;

    /**
     * @var MockObject&TestableHttpClientInterface
     */
    private $decoratedHttpClient;

    /**
     * @var TraceableHttpClient
     */
    private $httpClient;

    public static function setUpBeforeClass(): void
    {
        if (!class_exists(HttpClient::class)) {
            self::markTestSkipped('This test requires the "symfony/http-client" Composer package to be installed.');
        }
    }

    protected function setUp(): void
    {
        // The spans resolve the client from the SDK state, so a client bound by another test must not be used
        SentrySdk::init(new NoOpClient());

        $this->sentry = $this->createMock(Sentry::class);
        $this->decoratedHttpClient = $this->createMock(TestableHttpClientInterface::class);
        $this->httpClient = new TraceableHttpClient($this->decoratedHttpClient, $this->sentry);
    }

    protected function tearDown(): void
    {
        SentrySdk::init(new NoOpClient());
    }

    public function testRequest(): void
    {
        $options = new Options([
            'dsn' => 'http://public:secret@example.com/sentry/1',
        ]);
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('getOptions')
            ->willReturn($options);

        $transaction = new Transaction(new TransactionContext());
        $transaction->initSpanRecorder();

        $this->sentry->expects($this->once())
            ->method('getSpan')
            ->willReturn($transaction);
        $this->sentry->expects($this->once())
            ->method('getClient')
            ->willReturn($client);

        $mockResponse = new MockResponse();
        $decoratedHttpClient = new MockHttpClient($mockResponse);
        $httpClient = new TraceableHttpClient($decoratedHttpClient, $this->sentry);
        $response = $httpClient->request('GET', 'https://username:password@www.example.com/test-page?foo=bar#baz');

        $this->assertNotNull($transaction->getSpanRecorder());

        $spans = $transaction->getSpanRecorder()->getSpans();

        $this->assertInstanceOf(AbstractTraceableResponse::class, $response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('GET', $response->getInfo('http_method'));
        // Newer symfony/http-client versions move the user info of the URL into an Authorization header
        $expectedUrl = isset($mockResponse->getRequestOptions()['normalized_headers']['authorization'])
            ? 'https://www.example.com/test-page?foo=bar#baz'
            : 'https://username:password@www.example.com/test-page?foo=bar#baz';
        $this->assertSame($expectedUrl, $response->getInfo('url'));
        $this->assertSame([\sprintf('sentry-trace: %s', $spans[1]->toTraceparent())], $mockResponse->getRequestOptions()['normalized_headers']['sentry-trace']);
        $this->assertSame([\sprintf('baggage: %s', $transaction->toBaggage())], $mockResponse->getRequestOptions()['normalized_headers']['baggage']);
        $this->assertArrayNotHasKey('traceparent', $mockResponse->getRequestOptions()['normalized_headers']);
        $this->assertNotNull($transaction->getSpanRecorder());

        $spans = $transaction->getSpanRecorder()->getSpans();
        $expectedData = [
            'http.url' => 'https://www.example.com/test-page',
            'http.request.method' => 'GET',
            'http.query' => 'foo=bar',
            'http.fragment' => 'baz',
            'url.full' => 'https://[Filtered]:[Filtered]@www.example.com/test-page?foo=bar#baz',
            'http.response.status_code' => 200,
        ];

        // Call gc to invoke destructors at the right time.
        unset($response);

        gc_mem_caches();
        gc_collect_cycles();

        $this->assertCount(2, $spans);
        $this->assertNotNull($spans[1]->getEndTimestamp());
        $this->assertSame('http.client', $spans[1]->getOp());
        $this->assertSame('GET https://www.example.com/test-page', $spans[1]->getDescription());
        $this->assertSame(SpanStatus::ok(), $spans[1]->getStatus());
        $this->assertSame($expectedData, $spans[1]->getData());
    }

    /**
     * @param array<string, mixed> $expectedData
     *
     * @dataProvider requestCollectsDataDataProvider
     */
    public function testRequestCollectsData(Options $options, array $expectedData): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('getOptions')
            ->willReturn($options);

        $transactionContext = new TransactionContext();
        $transactionContext->setSampled(true);

        $transaction = new Transaction($transactionContext);
        $transaction->initSpanRecorder();

        $this->sentry->expects($this->once())
            ->method('getSpan')
            ->willReturn($transaction);
        $this->sentry->expects($this->once())
            ->method('getClient')
            ->willReturn($client);

        $mockResponse = new MockResponse('', [
            'response_headers' => [
                'Content-Type' => 'application/json',
                'Set-Cookie' => 'session_id=foo; Path=/',
            ],
        ]);
        $httpClient = new TraceableHttpClient(new MockHttpClient($mockResponse), $this->sentry);
        $response = $httpClient->request('GET', 'https://username:password@www.example.com/test-page?token=secret&page=1#baz', [
            'headers' => [
                'Authorization' => 'Bearer foo',
                'Accept' => 'application/json',
                'Cookie' => 'theme=dark',
            ],
        ]);

        $response->getContent();

        $this->assertNotNull($transaction->getSpanRecorder());

        $spans = $transaction->getSpanRecorder()->getSpans();

        $this->assertCount(2, $spans);
        $this->assertSame($expectedData, $spans[1]->getData());
    }

    /**
     * @return \Generator<mixed>
     */
    public function requestCollectsDataDataProvider(): \Generator
    {
        yield 'The data collection options collect and filter the URL, headers and cookies' => [
            new Options(['data_collection' => []]),
            [
                'http.url' => 'https://www.example.com/test-page',
                'http.request.method' => 'GET',
                'http.query' => 'token=[Filtered]&page=1',
                'http.fragment' => 'baz',
                'url.full' => 'https://[Filtered]:[Filtered]@www.example.com/test-page?token=[Filtered]&page=1#baz',
                'http.request.header.authorization' => '[Filtered]',
                'http.request.header.accept' => 'application/json',
                'http.request.header.cookie' => ['theme=dark'],
                'http.response.status_code' => 200,
                'http.response.header.content-type' => 'application/json',
                'http.response.header.set-cookie' => ['session_id=[Filtered]'],
            ],
        ];

        yield 'The data collection options omit the query string if query parameters are not collected' => [
            new Options(['data_collection' => ['url_query_params' => ['mode' => 'off'], 'http_headers' => ['mode' => 'off'], 'cookies' => ['mode' => 'off']]]),
            [
                'http.url' => 'https://www.example.com/test-page',
                'http.request.method' => 'GET',
                'http.fragment' => 'baz',
                'url.full' => 'https://[Filtered]:[Filtered]@www.example.com/test-page#baz',
                'http.response.status_code' => 200,
            ],
        ];
    }

    /**
     * @param array<array-key, mixed> $headers
     * @param array<string, mixed>    $expectedHeaderData
     *
     * @dataProvider requestCollectsHeadersDataProvider
     */
    public function testRequestCollectsHeaders(array $headers, array $expectedHeaderData): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('getOptions')
            ->willReturn(new Options(['data_collection' => []]));

        $transactionContext = new TransactionContext();
        $transactionContext->setSampled(true);

        $transaction = new Transaction($transactionContext);
        $transaction->initSpanRecorder();

        $this->sentry->expects($this->once())
            ->method('getSpan')
            ->willReturn($transaction);
        $this->sentry->expects($this->once())
            ->method('getClient')
            ->willReturn($client);

        $httpClient = new TraceableHttpClient(new MockHttpClient(new MockResponse()), $this->sentry);
        $httpClient->request('GET', 'https://www.example.com/', ['headers' => $headers])->getContent();

        $this->assertNotNull($transaction->getSpanRecorder());

        $spans = $transaction->getSpanRecorder()->getSpans();

        $this->assertCount(2, $spans);

        $headerData = array_filter($spans[1]->getData(), static function (string $key): bool {
            return 1 === preg_match('/^http\.request\.header\./', $key);
        }, \ARRAY_FILTER_USE_KEY);

        $this->assertSame($expectedHeaderData, $headerData);
    }

    /**
     * @return \Generator<mixed>
     */
    public function requestCollectsHeadersDataProvider(): \Generator
    {
        yield 'Headers given as a map' => [
            [
                'Authorization' => 'Bearer foo',
                'Accept' => ['application/json', 'text/html'],
                'X-Request-Id' => 1234,
            ],
            [
                'http.request.header.authorization' => '[Filtered]',
                'http.request.header.accept' => 'application/json, text/html',
                'http.request.header.x-request-id' => '1234',
            ],
        ];

        yield 'Headers given as a list' => [
            ['Authorization: Bearer foo', 'Accept:application/json'],
            [
                'http.request.header.authorization' => '[Filtered]',
                'http.request.header.accept' => 'application/json',
            ],
        ];

        yield 'Headers given as objects that can be converted to strings' => [
            [
                new class {
                    public function __toString(): string
                    {
                        return 'X-Request-Id: abc';
                    }
                },
                'X-Trace-Id' => new class {
                    public function __toString(): string
                    {
                        return 'def';
                    }
                },
            ],
            [
                'http.request.header.x-request-id' => 'abc',
                'http.request.header.x-trace-id' => 'def',
            ],
        ];

        yield 'Header names are case-insensitive' => [
            ['accept' => 'text/html', 'Accept' => 'application/json'],
            [
                'http.request.header.accept' => 'application/json',
            ],
        ];

        yield 'Cookies are collected separately from the headers' => [
            ['Cookie' => 'session_id=foo; theme=dark'],
            [
                'http.request.header.cookie' => ['session_id=[Filtered]', 'theme=dark'],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $requestOptions
     *
     * @dataProvider requestCollectsBodyDataProvider
     */
    public function testRequestCollectsBody(Options $options, array $requestOptions, ?string $expectedBody): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('getOptions')
            ->willReturn($options);

        $transactionContext = new TransactionContext();
        $transactionContext->setSampled(true);

        $transaction = new Transaction($transactionContext);
        $transaction->initSpanRecorder();

        $this->sentry->expects($this->once())
            ->method('getSpan')
            ->willReturn($transaction);
        $this->sentry->expects($this->once())
            ->method('getClient')
            ->willReturn($client);

        $httpClient = new TraceableHttpClient(new MockHttpClient(new MockResponse()), $this->sentry);
        $httpClient->request('POST', 'https://www.example.com/', $requestOptions)->getContent();

        $this->assertNotNull($transaction->getSpanRecorder());

        $spans = $transaction->getSpanRecorder()->getSpans();

        $this->assertCount(2, $spans);
        $this->assertSame($expectedBody, $spans[1]->getData()['http.request.body.data'] ?? null);
    }

    /**
     * @return \Generator<mixed>
     */
    public function requestCollectsBodyDataProvider(): \Generator
    {
        yield 'The body of the json option is collected and filtered' => [
            new Options(['data_collection' => []]),
            ['json' => ['username' => 'jane', 'password' => 'secret']],
            '{"username":"jane","password":"[Filtered]"}',
        ];

        yield 'The size limit applies before redaction shortens the JSON body' => [
            new Options(['max_request_body_size' => 'small']),
            ['json' => ['password' => str_repeat('a', 1001)]],
            null,
        ];

        yield 'A JSON string is not interpreted as an object' => [
            new Options(),
            ['json' => '{"name":"jane"}'],
            '[Filtered]',
        ];

        yield 'The body of the json option is encoded like the HTTP client does' => [
            new Options(['data_collection' => []]),
            ['json' => new CountingJsonPayload()],
            '{"token":"[Filtered]","page":1}',
        ];

        yield 'A plain DTO object in the json option is collected and filtered' => [
            new Options(['data_collection' => []]),
            [
                'json' => new class {
                    /**
                     * @var string
                     */
                    public $username = 'jane';

                    /**
                     * @var string
                     */
                    public $password = 'secret';
                },
            ],
            '{"username":"jane","password":"[Filtered]"}',
        ];

        yield 'A stdClass containing a JsonSerializable in the json option is collected and filtered' => [
            new Options(['data_collection' => []]),
            ['json' => (object) ['payload' => new CountingJsonPayload(), 'username' => 'jane']],
            '{"payload":{"token":"[Filtered]","page":1},"username":"jane"}',
        ];

        yield 'A JsonSerializable returning null is collected as filtered' => [
            new Options(['data_collection' => []]),
            [
                'json' => new class implements \JsonSerializable {
                    /**
                     * @return mixed
                     */
                    #[\ReturnTypeWillChange]
                    public function jsonSerialize()
                    {
                        return null;
                    }
                },
            ],
            '[Filtered]',
        ];

        yield 'A body given as a string is decoded based on its content type' => [
            new Options(['data_collection' => []]),
            [
                'headers' => ['Content-Type' => 'application/json'],
                'body' => '{"username":"jane","password":"secret"}',
            ],
            '{"username":"jane","password":"[Filtered]"}',
        ];

        yield 'A body given as a string that cannot be parsed is filtered' => [
            new Options(['data_collection' => []]),
            [
                'headers' => ['Content-Type' => 'text/plain'],
                'body' => 'Hello World',
            ],
            '[Filtered]',
        ];

        yield 'A body given as form fields is collected and filtered' => [
            new Options(['data_collection' => []]),
            ['body' => ['username' => 'jane', 'password' => 'secret']],
            '{"username":"jane","password":"[Filtered]"}',
        ];

        yield 'A body given as a closure is not collected to not consume it' => [
            new Options(['data_collection' => []]),
            [
                'body' => static function (): string {
                    return '';
                },
            ],
            null,
        ];

        yield 'The body is not collected if outgoing request bodies are disabled' => [
            new Options(['data_collection' => ['http_bodies' => ['incomingResponse']]]),
            ['json' => ['username' => 'jane']],
            null,
        ];
    }

    /**
     * @dataProvider jsonSerializationDataProvider
     */
    public function testJsonSerializationIsLeftToTheHttpClient(bool $nested, bool $collect): void
    {
        $transaction = new Transaction(TransactionContext::make()->setSampled(true));
        $transaction->initSpanRecorder();
        $this->sentry->method('getSpan')->willReturn($transaction);
        $this->sentry->method('getClient')->willReturn(new NoOpClient($collect ? [] : ['max_request_body_size' => 'never']));

        $value = new CountingJsonPayload();
        $response = new MockResponse();
        $client = new TraceableHttpClient(new MockHttpClient($response), $this->sentry);
        $client->request('POST', 'https://www.example.com/', ['json' => $nested ? [$value] : $value])->getContent();

        $this->assertSame(1, $value->calls);
        $this->assertSame($nested ? '[{"token":"secret","page":1}]' : '{"token":"secret","page":1}', $response->getRequestOptions()['body']);
        $this->assertNotNull($transaction->getSpanRecorder());
        $data = $transaction->getSpanRecorder()->getSpans()[1]->getData();
        $expected = $nested ? '[{"token":"[Filtered]","page":1}]' : '{"token":"[Filtered]","page":1}';
        $this->assertSame($collect ? $expected : null, $data['http.request.body.data'] ?? null);
    }

    /**
     * @return \Generator<mixed>
     */
    public static function jsonSerializationDataProvider(): \Generator
    {
        yield 'top-level serializer' => [false, true];
        yield 'nested serializer' => [true, true];
        yield 'collection disabled' => [false, false];
    }

    public function testJsonSerializerIsNotInvokedIfTheClientIgnoresIt(): void
    {
        $this->sentry->method('getSpan')->willReturn(new Transaction(TransactionContext::make()->setSampled(true)));
        $this->sentry->method('getClient')->willReturn(new NoOpClient());
        $value = new CountingJsonPayload();
        $response = $this->createMock(ResponseInterface::class);
        $response->method('getInfo')->willReturnMap([['http_code', 200]]);
        $this->decoratedHttpClient->expects($this->once())->method('request')->willReturn($response);

        $this->httpClient->request('POST', 'https://www.example.com/', ['json' => $value])->getContent();

        $this->assertSame(0, $value->calls);
    }

    public function testJsonSerializerResultIsObservedOnceForTheSpan(): void
    {
        $transaction = new Transaction(TransactionContext::make()->setSampled(true));
        $transaction->initSpanRecorder();
        $this->sentry->method('getSpan')->willReturn($transaction);
        $this->sentry->method('getClient')->willReturn(new NoOpClient());

        $child = $this->createMock(\JsonSerializable::class);
        $child->expects($this->once())->method('jsonSerialize')->willReturn('secret');
        $parent = $this->createMock(\JsonSerializable::class);
        $parent->expects($this->once())->method('jsonSerialize')->willReturn(['token' => $child, 'page' => 1]);
        $response = new MockResponse();
        $client = new TraceableHttpClient(new MockHttpClient($response), $this->sentry);
        $client->request('POST', 'https://www.example.com/', ['json' => $parent])->getContent();

        $this->assertSame('{"token":"secret","page":1}', $response->getRequestOptions()['body']);
        $this->assertNotNull($transaction->getSpanRecorder());
        $this->assertSame('{"token":"[Filtered]","page":1}', $transaction->getSpanRecorder()->getSpans()[1]->getData()['http.request.body.data'] ?? null);
    }

    public function testJsonSerializerInsidePlainObjectIsNotSerializedAgainForTheSpan(): void
    {
        $transaction = new Transaction(TransactionContext::make()->setSampled(true));
        $transaction->initSpanRecorder();
        $this->sentry->method('getSpan')->willReturn($transaction);
        $this->sentry->method('getClient')->willReturn(new NoOpClient());

        $child = $this->createMock(\JsonSerializable::class);
        $child->expects($this->once())->method('jsonSerialize')->willReturn('value');
        $wrapper = new class($child) {
            /**
             * @var \JsonSerializable
             */
            public $child;

            public function __construct(\JsonSerializable $child)
            {
                $this->child = $child;
            }
        };

        $response = new MockResponse();
        $client = new TraceableHttpClient(new MockHttpClient($response), $this->sentry);
        $client->request('POST', 'https://www.example.com/', ['json' => $wrapper])->getContent();

        $this->assertSame('{"child":"value"}', $response->getRequestOptions()['body']);
        $this->assertNotNull($transaction->getSpanRecorder());
        $this->assertArrayNotHasKey('http.request.body.data', $transaction->getSpanRecorder()->getSpans()[1]->getData());
    }

    public function testSelfReturningUserlandJsonSerializerIsSerializedOnceAndCollected(): void
    {
        $transaction = new Transaction(TransactionContext::make()->setSampled(true));
        $transaction->initSpanRecorder();
        $this->sentry->method('getSpan')->willReturn($transaction);
        $this->sentry->method('getClient')->willReturn(new NoOpClient());

        $payload = new class implements \JsonSerializable {
            /**
             * @var int
             */
            public $calls = 0;

            /**
             * @var string
             */
            public $password = 'secret';

            /**
             * @return $this
             */
            #[\ReturnTypeWillChange]
            public function jsonSerialize()
            {
                ++$this->calls;

                return $this;
            }
        };

        $response = new MockResponse();
        $client = new TraceableHttpClient(new MockHttpClient($response), $this->sentry);
        $client->request('POST', 'https://www.example.com/', ['json' => $payload])->getContent();

        $this->assertSame(1, $payload->calls);
        $this->assertSame('{"calls":1,"password":"secret"}', $response->getRequestOptions()['body']);
        $this->assertNotNull($transaction->getSpanRecorder());
        $this->assertSame('{"calls":1,"password":"[Filtered]"}', $transaction->getSpanRecorder()->getSpans()[1]->getData()['http.request.body.data'] ?? null);
    }

    public function testSelfReturningInternalJsonSerializerDoesNotCorruptRequestBody(): void
    {
        $transaction = new Transaction(TransactionContext::make()->setSampled(true));
        $transaction->initSpanRecorder();
        $this->sentry->method('getSpan')->willReturn($transaction);
        $this->sentry->method('getClient')->willReturn(new NoOpClient());

        $payload = new class(['token' => 'secret']) extends \ArrayObject implements \JsonSerializable {
            /**
             * @return $this
             */
            #[\ReturnTypeWillChange]
            public function jsonSerialize()
            {
                return $this;
            }
        };

        $response = new MockResponse();
        $client = new TraceableHttpClient(new MockHttpClient($response), $this->sentry);
        $client->request('POST', 'https://www.example.com/', ['json' => $payload])->getContent();

        $this->assertSame('{"token":"secret"}', $response->getRequestOptions()['body']);
        $this->assertNotNull($transaction->getSpanRecorder());
        $this->assertArrayNotHasKey('http.request.body.data', $transaction->getSpanRecorder()->getSpans()[1]->getData());
    }

    public function testJsonWithBackedEnumIsCollectedAndFiltered(): void
    {
        if (\PHP_VERSION_ID < 80100) {
            self::markTestSkipped('Backed enums require PHP 8.1+.');
        }

        $transaction = new Transaction(TransactionContext::make()->setSampled(true));
        $transaction->initSpanRecorder();
        $this->sentry->method('getSpan')->willReturn($transaction);
        $this->sentry->method('getClient')->willReturn(new NoOpClient());

        $response = new MockResponse();
        $client = new TraceableHttpClient(new MockHttpClient($response), $this->sentry);
        $client->request('POST', 'https://www.example.com/', [
            'json' => ['status' => BackedEnumFixture::Active, 'password' => 'secret'],
        ])->getContent();

        $this->assertSame('{"status":"active","password":"secret"}', $response->getRequestOptions()['body']);
        $this->assertNotNull($transaction->getSpanRecorder());
        $this->assertSame('{"status":"active","password":"[Filtered]"}', $transaction->getSpanRecorder()->getSpans()[1]->getData()['http.request.body.data'] ?? null);
    }

    public function testOversizedJsonArrayRespectsMaxRequestBodySizeBudget(): void
    {
        $transaction = new Transaction(TransactionContext::make()->setSampled(true));
        $transaction->initSpanRecorder();
        $this->sentry->method('getSpan')->willReturn($transaction);
        $this->sentry->method('getClient')->willReturn(new NoOpClient(['max_request_body_size' => 'small']));

        $payload = array_fill(0, 501, 0);
        $response = new MockResponse();
        $client = new TraceableHttpClient(new MockHttpClient($response), $this->sentry);
        $client->request('POST', 'https://www.example.com/', ['json' => $payload])->getContent();

        $this->assertSame(json_encode($payload), $response->getRequestOptions()['body']);
        $this->assertNotNull($transaction->getSpanRecorder());
        $this->assertArrayNotHasKey('http.request.body.data', $transaction->getSpanRecorder()->getSpans()[1]->getData());
    }

    public function testRecursiveJsonArrayIsDelegatedToTheHttpClient(): void
    {
        $transaction = new Transaction(TransactionContext::make()->setSampled(true));
        $transaction->initSpanRecorder();
        $this->sentry->method('getSpan')->willReturn($transaction);
        $this->sentry->method('getClient')->willReturn(new NoOpClient());

        $payload = [];
        $payload['self'] = &$payload;
        $client = new TraceableHttpClient(new MockHttpClient(new MockResponse()), $this->sentry);

        $this->expectException(\InvalidArgumentException::class);

        $client->request('POST', 'https://www.example.com/', ['json' => $payload]);
    }

    public function testJsonSerializerReturningOversizedArrayRespectsBudget(): void
    {
        $transaction = new Transaction(TransactionContext::make()->setSampled(true));
        $transaction->initSpanRecorder();
        $this->sentry->method('getSpan')->willReturn($transaction);
        $this->sentry->method('getClient')->willReturn(new NoOpClient(['max_request_body_size' => 'small']));

        $items = array_fill(0, 501, 0);
        $payload = $this->createMock(\JsonSerializable::class);
        $payload->expects($this->once())->method('jsonSerialize')->willReturn($items);

        $response = new MockResponse();
        $client = new TraceableHttpClient(new MockHttpClient($response), $this->sentry);
        $client->request('POST', 'https://www.example.com/', ['json' => $payload])->getContent();

        $this->assertSame(json_encode($items), $response->getRequestOptions()['body']);
        $this->assertNotNull($transaction->getSpanRecorder());
        $this->assertArrayNotHasKey('http.request.body.data', $transaction->getSpanRecorder()->getSpans()[1]->getData());
    }

    public function testRequestDoesNotContainTracingHeaders(): void
    {
        $options = new Options([
            'dsn' => 'http://public:secret@example.com/sentry/1',
            'trace_propagation_targets' => [],
        ]);
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('getOptions')
            ->willReturn($options);

        $transaction = new Transaction(new TransactionContext());
        $transaction->initSpanRecorder();

        $this->sentry->expects($this->once())
            ->method('getSpan')
            ->willReturn($transaction);
        $this->sentry->expects($this->once())
            ->method('getClient')
            ->willReturn($client);

        $mockResponse = new MockResponse();
        $decoratedHttpClient = new MockHttpClient($mockResponse);
        $httpClient = new TraceableHttpClient($decoratedHttpClient, $this->sentry);
        $response = $httpClient->request('PUT', 'https://www.example.com/test-page');

        $this->assertInstanceOf(AbstractTraceableResponse::class, $response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('PUT', $response->getInfo('http_method'));
        $this->assertSame('https://www.example.com/test-page', $response->getInfo('url'));
        $this->assertArrayNotHasKey('sentry-trace', $mockResponse->getRequestOptions()['normalized_headers']);
        $this->assertArrayNotHasKey('traceparent', $mockResponse->getRequestOptions()['normalized_headers']);
        $this->assertArrayNotHasKey('baggage', $mockResponse->getRequestOptions()['normalized_headers']);
        $this->assertNotNull($transaction->getSpanRecorder());

        $spans = $transaction->getSpanRecorder()->getSpans();
        $expectedData = [
            'http.url' => 'https://www.example.com/test-page',
            'http.request.method' => 'PUT',
            'url.full' => 'https://www.example.com/test-page',
        ];

        $this->assertCount(2, $spans);
        $this->assertNull($spans[1]->getEndTimestamp());
        $this->assertSame('http.client', $spans[1]->getOp());
        $this->assertSame('PUT https://www.example.com/test-page', $spans[1]->getDescription());
        $this->assertSame($expectedData, $spans[1]->getData());
    }

    public function testRequestDoesContainsTracingHeadersWithoutTransaction(): void
    {
        $options = new Options([
            'dsn' => 'http://public:secret@example.com/sentry/1',
            'release' => '1.0.0',
            'environment' => 'test',
            'trace_propagation_targets' => ['www.example.com'],
        ]);
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->exactly(4))
            ->method('getOptions')
            ->willReturn($options);

        $propagationContext = PropagationContext::fromDefaults();
        $propagationContext->setTraceId(new TraceId('566e3688a61d4bc888951642d6f14a19'));
        $propagationContext->setSpanId(new SpanId('566e3688a61d4bc8'));

        SentrySdk::init($client);
        SentrySdk::getIsolationScope()->setPropagationContext($propagationContext);

        $mockResponse = new MockResponse();
        $decoratedHttpClient = new MockHttpClient($mockResponse);
        $httpClient = new TraceableHttpClient($decoratedHttpClient, new Sentry());
        $response = $httpClient->request('POST', 'https://www.example.com/test-page');

        $this->assertInstanceOf(AbstractTraceableResponse::class, $response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('POST', $response->getInfo('http_method'));
        $this->assertSame('https://www.example.com/test-page', $response->getInfo('url'));
        $this->assertSame([\sprintf('sentry-trace: %s', $propagationContext->toTraceparent())], $mockResponse->getRequestOptions()['normalized_headers']['sentry-trace']);
        $this->assertSame([\sprintf('baggage: %s', $propagationContext->toBaggage())], $mockResponse->getRequestOptions()['normalized_headers']['baggage']);
    }

    public function testRequestContainsTracingHeadersOfTheDefaultOptionsWithoutClient(): void
    {
        $propagationContext = PropagationContext::fromDefaults();
        $propagationContext->setTraceId(new TraceId('566e3688a61d4bc888951642d6f14a19'));
        $propagationContext->setSpanId(new SpanId('566e3688a61d4bc8'));

        SentrySdk::getIsolationScope()->setPropagationContext($propagationContext);

        $mockResponse = new MockResponse();
        $decoratedHttpClient = new MockHttpClient($mockResponse);
        $httpClient = new TraceableHttpClient($decoratedHttpClient, new Sentry());
        $httpClient->request('GET', 'https://www.example.com/test-page');

        // Like the Guzzle middleware of the SDK, the default `trace_propagation_targets` option propagates the trace to every host
        $this->assertSame([\sprintf('sentry-trace: %s', $propagationContext->toTraceparent())], $mockResponse->getRequestOptions()['normalized_headers']['sentry-trace']);
        $this->assertSame([\sprintf('baggage: %s', $propagationContext->toBaggage())], $mockResponse->getRequestOptions()['normalized_headers']['baggage']);
    }

    public function testRequestSetsUnknownErrorAsSpanStatusIfResponseStatusCodeIsUnavailable(): void
    {
        $options = new Options([
            'dsn' => 'http://public:secret@example.com/sentry/1',
        ]);
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('getOptions')
            ->willReturn($options);

        $transaction = new Transaction(new TransactionContext());
        $transaction->initSpanRecorder();

        $this->sentry->expects($this->once())
            ->method('getSpan')
            ->willReturn($transaction);

        $this->sentry->expects($this->once())
            ->method('getClient')
            ->willReturn($client);

        $decoratedHttpClient = new MockHttpClient(new MockResponse());
        $httpClient = new TraceableHttpClient($decoratedHttpClient, $this->sentry);

        // Cancelling the response is the only way that does not override in any
        // way the status code and leave it set to 0. This is a required precondition
        // for the span status to be set to the expected value.
        $response = $httpClient->request('GET', 'https://www.example.com/test-page');
        $response->cancel();

        $this->assertNotNull($transaction->getSpanRecorder());
        $this->assertInstanceOf(AbstractTraceableResponse::class, $response);

        // Call gc to invoke destructors at the right time.
        unset($response);

        gc_mem_caches();
        gc_collect_cycles();

        $spans = $transaction->getSpanRecorder()->getSpans();

        $this->assertCount(2, $spans);
        $this->assertNotNull($spans[1]->getEndTimestamp());
        $this->assertSame('GET https://www.example.com/test-page', $spans[1]->getDescription());
        $this->assertSame(SpanStatus::unknownError(), $spans[1]->getStatus());
    }

    public function testRequestDoesNotReadResponseDataIfSpanIsNotSampled(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->method('getOptions')
            ->willReturn(new Options(['trace_propagation_targets' => []]));

        $transactionContext = new TransactionContext();
        $transactionContext->setSampled(false);

        $transaction = new Transaction($transactionContext);
        $transaction->initSpanRecorder();

        $this->sentry->expects($this->once())
            ->method('getSpan')
            ->willReturn($transaction);
        $this->sentry->method('getClient')
            ->willReturn($client);

        $decoratedResponse = $this->createMock(ResponseInterface::class);
        // The status code is the only info read, to set the span status
        $decoratedResponse->expects($this->once())
            ->method('getInfo')
            ->with('http_code')
            ->willReturn(200);
        $decoratedResponse->method('getContent')
            ->willReturn('{"foo":"bar"}');

        $this->decoratedHttpClient->expects($this->once())
            ->method('request')
            ->willReturn($decoratedResponse);

        $response = $this->httpClient->request('GET', 'https://www.example.com/test-page');

        $this->assertSame('{"foo":"bar"}', $response->getContent());
        $this->assertSame('{"foo":"bar"}', $response->getContent());

        $this->assertNotNull($transaction->getSpanRecorder());

        $spans = $transaction->getSpanRecorder()->getSpans();

        $this->assertCount(2, $spans);
        $this->assertSame(SpanStatus::ok(), $spans[1]->getStatus());
        $this->assertSame(200, $spans[1]->getData('http.response.status_code'));
    }

    public function testStream(): void
    {
        $transaction = new Transaction(new TransactionContext());
        $transaction->initSpanRecorder();

        $this->sentry->expects($this->once())
            ->method('getSpan')
            ->willReturn($transaction);

        $this->sentry->method('getClient')
            ->willReturn(new NoOpClient());

        $decoratedHttpClient = new MockHttpClient(new MockResponse(['foo', 'bar']));
        $httpClient = new TraceableHttpClient($decoratedHttpClient, $this->sentry);
        $response = $httpClient->request('GET', 'https://www.example.com/test-page');
        $chunks = [];

        foreach ($httpClient->stream($response) as $chunkResponse => $chunk) {
            $this->assertSame($response, $chunkResponse);

            $chunks[] = $chunk->getContent();
        }

        $this->assertNotNull($transaction->getSpanRecorder());

        $spans = $transaction->getSpanRecorder()->getSpans();
        $expectedData = [
            'http.url' => 'https://www.example.com/test-page',
            'http.request.method' => 'GET',
            'url.full' => 'https://www.example.com/test-page',
            'http.response.status_code' => 200,
        ];

        $this->assertSame('foobar', implode('', $chunks));
        $this->assertCount(2, $spans);

        $this->assertNotNull($spans[1]->getEndTimestamp());
        $this->assertSame('http.client', $spans[1]->getOp());
        $this->assertSame('GET https://www.example.com/test-page', $spans[1]->getDescription());
        $this->assertSame($expectedData, $spans[1]->getData());

        $loopIndex = 0;

        foreach ($httpClient->stream($response) as $chunk) {
            ++$loopIndex;
        }

        $this->assertSame(1, $loopIndex);
    }

    public function testStreamThrowsExceptionIfResponsesArgumentIsInvalid(): void
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('"Sentry\\SentryBundle\\Tracing\\HttpClient\\AbstractTraceableHttpClient::stream()" expects parameter 1 to be an iterable of TraceableResponse objects, "stdClass" given.');

        // @phpstan-ignore argument.type (the invalid argument is what this test exercises)
        $this->httpClient->stream(new \stdClass());
    }

    public function testSetLogger(): void
    {
        $logger = new NullLogger();

        $this->decoratedHttpClient->expects($this->once())
            ->method('setLogger')
            ->with($logger);

        $this->httpClient->setLogger($logger);
    }

    public function testReset(): void
    {
        $this->decoratedHttpClient->expects($this->once())
            ->method('reset');

        $this->httpClient->reset();
    }

    public function testWithOptions(): void
    {
        if (!method_exists(MockHttpClient::class, 'withOptions')) {
            self::markTestSkipped();
        }

        $transaction = new Transaction(new TransactionContext());
        $transaction->initSpanRecorder();

        $this->sentry->expects($this->exactly(2))
            ->method('getSpan')
            ->willReturn($transaction);

        $this->sentry->method('getClient')
            ->willReturn(new NoOpClient());

        $responses = [
            new MockResponse(),
            new MockResponse(),
        ];

        $decoratedHttpClient = new MockHttpClient($responses, 'https://www.example.com');
        $httpClient1 = new TraceableHttpClient($decoratedHttpClient, $this->sentry);
        $httpClient2 = $httpClient1->withOptions(['base_uri' => 'https://www.example.org']);

        $this->assertNotSame($httpClient1, $httpClient2);

        $response = $httpClient1->request('GET', 'test-page');

        $this->assertInstanceOf(AbstractTraceableResponse::class, $response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('GET', $response->getInfo('http_method'));
        $this->assertSame('https://www.example.com/test-page', $response->getInfo('url'));

        $response = $httpClient2->request('GET', 'test-page');

        $this->assertInstanceOf(AbstractTraceableResponse::class, $response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('GET', $response->getInfo('http_method'));
        $this->assertSame('https://www.example.org/test-page', $response->getInfo('url'));
    }

    public function testRequestCollectsDefaultHeaders(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('getOptions')
            ->willReturn(new Options(['data_collection' => [], 'trace_propagation_targets' => []]));

        $transactionContext = new TransactionContext();
        $transactionContext->setSampled(true);

        $transaction = new Transaction($transactionContext);
        $transaction->initSpanRecorder();

        $this->sentry->expects($this->once())
            ->method('getSpan')
            ->willReturn($transaction);
        $this->sentry->expects($this->once())
            ->method('getClient')
            ->willReturn($client);

        $httpClient = new TraceableHttpClient(new MockHttpClient(new MockResponse()), $this->sentry, [
            'User-Agent' => 'my-app',
            'Accept' => 'text/html',
        ]);
        $httpClient->request('GET', 'https://www.example.com/', ['headers' => ['Accept' => 'application/json']])->getContent();

        $this->assertNotNull($transaction->getSpanRecorder());

        $spans = $transaction->getSpanRecorder()->getSpans();

        $this->assertCount(2, $spans);
        $this->assertSame('application/json', $spans[1]->getData()['http.request.header.accept'] ?? null);
        $this->assertSame('my-app', $spans[1]->getData()['http.request.header.user-agent'] ?? null);
    }

    public function testRequestCollectsHeadersOfWithOptions(): void
    {
        if (!method_exists(MockHttpClient::class, 'withOptions')) {
            self::markTestSkipped('This test requires the withOptions() method of the HTTP client.');
        }

        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())
            ->method('getOptions')
            ->willReturn(new Options(['data_collection' => [], 'trace_propagation_targets' => []]));

        $transactionContext = new TransactionContext();
        $transactionContext->setSampled(true);

        $transaction = new Transaction($transactionContext);
        $transaction->initSpanRecorder();

        $this->sentry->expects($this->once())
            ->method('getSpan')
            ->willReturn($transaction);
        $this->sentry->expects($this->once())
            ->method('getClient')
            ->willReturn($client);

        $httpClient = (new TraceableHttpClient(new MockHttpClient(new MockResponse()), $this->sentry, ['User-Agent' => 'my-app']))
            ->withOptions(['headers' => ['User-Agent' => 'my-other-app', 'X-Api-Version' => '2']]);
        $httpClient->request('GET', 'https://www.example.com/')->getContent();

        $this->assertNotNull($transaction->getSpanRecorder());

        $spans = $transaction->getSpanRecorder()->getSpans();

        $this->assertCount(2, $spans);
        $this->assertSame('my-other-app', $spans[1]->getData()['http.request.header.user-agent'] ?? null);
        $this->assertSame('2', $spans[1]->getData()['http.request.header.x-api-version'] ?? null);
    }
}

if (interface_exists(HttpClientInterface::class)) {
    interface TestableHttpClientInterface extends HttpClientInterface, LoggerAwareInterface, ResetInterface
    {
    }
}
