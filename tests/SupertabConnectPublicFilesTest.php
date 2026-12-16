<?php

declare(strict_types=1);

namespace Supertab\Connect\Tests;

use Firebase\JWT\JWT;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Supertab\Connect\Analytics\AnalyticsEvent;
use Supertab\Connect\Analytics\AnalyticsTransportInterface;
use Supertab\Connect\Bot\BotDetectorInterface;
use Supertab\Connect\Enum\EnforcementMode;
use Supertab\Connect\Http\HttpClientInterface;
use Supertab\Connect\Http\RequestContext;
use Supertab\Connect\Result\AllowResult;
use Supertab\Connect\Result\BlockResult;
use Supertab\Connect\Result\HandlerResult;
use Supertab\Connect\SupertabConnect;

/**
 * robots.txt and license.xml are readable with or without a license token in
 * every enforcement mode; a token sent with them is not verified (STC-1190). Mirrors connect-sdk-typescript
 * tests/public-files.test.ts.
 */
final class SupertabConnectPublicFilesTest extends TestCase
{
    private const BASE_URL = 'https://api-connect.supertab.co';

    private const ORIGIN = 'https://example.com';

    private const PUBLIC_PATHS = ['/robots.txt', '/license.xml'];

    private const TOKEN_KINDS = ['valid', 'expired', 'for another path', 'malformed', 'empty'];

    private \OpenSSLAsymmetricKey $privateKey;

    private string $kid;

    /** @var array{keys: list<array<string, string>>} */
    private array $jwks;

    /** @var list<AnalyticsEvent> */
    private array $events = [];

    /** @var list<array<string, mixed>> Decoded bodies of the billing events POSTed to /events. */
    private array $billingEvents = [];

    private int $botDetectorCalls = 0;

    /** JWKS GETs: the SDK fetches the keys to verify a token, and for nothing else here. */
    private int $jwksFetches = 0;

    protected function setUp(): void
    {
        SupertabConnect::resetInstance();
        SupertabConnect::setBaseUrl(self::BASE_URL);

        $key = openssl_pkey_new([
            'curve_name' => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        $this->privateKey = $key;
        $this->kid = 'test-key-' . bin2hex(random_bytes(4));

        $details = openssl_pkey_get_details($key);
        $this->jwks = ['keys' => [[
            'kty' => 'EC',
            'crv' => 'P-256',
            // OpenSSL strips leading zero bytes; a JWK coordinate must be the full 32 bytes.
            'x' => $this->base64UrlEncode(str_pad($details['ec']['x'], 32, "\0", STR_PAD_LEFT)),
            'y' => $this->base64UrlEncode(str_pad($details['ec']['y'], 32, "\0", STR_PAD_LEFT)),
            'kid' => $this->kid,
            'alg' => 'ES256',
            'use' => 'sig',
        ]]];
    }

    protected function tearDown(): void
    {
        SupertabConnect::resetInstance();
        SupertabConnect::setBaseUrl(self::BASE_URL);
    }

    // --- No token: GET and HEAD on the two files are always allowed ---

    /**
     * @return iterable<string, array{string, string, EnforcementMode}>
     */
    public static function exemptRequestProvider(): iterable
    {
        foreach (self::PUBLIC_PATHS as $path) {
            foreach (['GET', 'HEAD'] as $method) {
                foreach (EnforcementMode::cases() as $mode) {
                    yield "{$method} {$path} in {$mode->value} mode" => [$path, $method, $mode];
                }
            }
        }
    }

    #[DataProvider('exemptRequestProvider')]
    public function test_allows_a_bot_without_a_token(string $path, string $method, EnforcementMode $mode): void
    {
        $stc = $this->sdk($mode);

        $result = $stc->handleRequest($this->context($path, $method));

        // A plain allow: no block, and no RSL signal headers even in observe mode.
        $this->assertInstanceOf(AllowResult::class, $result);
        $this->assertSame([], $result->headers);
        $this->assertSame(0, $this->botDetectorCalls, 'the bot detector must not be called');

        // Analytics still records the request, as an allowed one.
        $this->assertCount(1, $this->events);
        $payload = $this->events[0]->toArray();
        $this->assertSame($path, $payload['path']);
        $this->assertSame($method, $payload['method']);
        $this->assertFalse($payload['has_token']);
        $this->assertSame('absent', $payload['token_outcome']);
        $this->assertSame('allow', $payload['final_action']);
        $this->assertSame($mode->value, $payload['enforcement_mode']);

        // No token, so no billing event.
        $this->assertSame([], $this->billingEvents);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function publicPathProvider(): iterable
    {
        foreach (self::PUBLIC_PATHS as $path) {
            yield $path => [$path];
        }
    }

    #[DataProvider('publicPathProvider')]
    public function test_ignores_the_query_string(string $path): void
    {
        $result = $this->sdk()->handleRequest($this->context("{$path}?v=1"));

        $this->assertInstanceOf(AllowResult::class, $result);
        $this->assertSame(0, $this->botDetectorCalls);
    }

    // --- No token: everything else is unchanged ---

    public function test_another_path_still_blocks_in_enforce_mode(): void
    {
        $result = $this->sdk()->handleRequest($this->context('/article'));

        $this->assertInstanceOf(BlockResult::class, $result);
        $this->assertSame(401, $result->status);
        $this->assertSame(1, $this->botDetectorCalls);
        $this->assertSame('block', $this->events[0]->toArray()['final_action']);
    }

    public function test_another_path_still_signals_in_observe_mode(): void
    {
        $result = $this->sdk(EnforcementMode::OBSERVE)->handleRequest($this->context('/article'));

        $this->assertInstanceOf(AllowResult::class, $result);
        $this->assertSame('token_required', $result->headers['X-RSL-Status']);
        $this->assertSame('observe', $this->events[0]->toArray()['final_action']);
    }

    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function otherMethodProvider(): iterable
    {
        foreach (self::PUBLIC_PATHS as $path) {
            // Lowercase is a different method on the wire, and null means the
            // caller did not say: neither is known to be a read.
            foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS', 'get', 'head', '', null] as $method) {
                yield var_export($method, true) . " {$path}" => [$path, $method];
            }
        }
    }

    #[DataProvider('otherMethodProvider')]
    public function test_other_methods_on_the_public_paths_keep_the_old_behaviour(string $path, ?string $method): void
    {
        $blocked = $this->sdk()->handleRequest($this->context($path, $method));

        $this->assertInstanceOf(BlockResult::class, $blocked);
        $this->assertSame(401, $blocked->status);
        $this->assertSame(1, $this->botDetectorCalls);

        SupertabConnect::resetInstance();
        $signalled = $this->sdk(EnforcementMode::OBSERVE)->handleRequest($this->context($path, $method));

        $this->assertInstanceOf(AllowResult::class, $signalled);
        $this->assertSame('token_required', $signalled->headers['X-RSL-Status']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonMatchingPathProvider(): iterable
    {
        $paths = [
            '/blog/robots.txt',
            '/Robots.txt',
            '/ROBOTS.TXT',
            '/robots.txt/',
            '/robots.txt.bak',
            '/robots%2Etxt',
            '/robots.tx%74',
            '//robots.txt',
            '/static/../robots.txt',
            '/./robots.txt',
            '/%2e%2e/robots.txt',
            '/robots.txt;v=1',
            '/robots.txt%00',
            '/robots.txt%3Fv=1',
            '/robots.txt#top',
            '/article?next=/robots.txt',
            '/article?/robots.txt',
            '/article#/robots.txt',
            '/License.xml',
            '/license.xml/',
            '/a/license.xml',
            '/license%2Exml',
            '/',
            '',
        ];
        foreach ($paths as $path) {
            yield var_export($path, true) => [$path];
        }
    }

    #[DataProvider('nonMatchingPathProvider')]
    public function test_similar_paths_are_not_exempt(string $path): void
    {
        $result = $this->sdk()->handleRequest($this->context($path));

        $this->assertInstanceOf(BlockResult::class, $result);
        $this->assertSame(401, $result->status);
        $this->assertSame(1, $this->botDetectorCalls);
    }

    // --- Token present: the two files stay public, and the token is not verified ---

    /**
     * @return iterable<string, array{string, string, EnforcementMode, string}>
     */
    public static function tokenOnPublicFileProvider(): iterable
    {
        foreach (self::PUBLIC_PATHS as $path) {
            foreach (['GET', 'HEAD'] as $method) {
                foreach (EnforcementMode::cases() as $mode) {
                    foreach (self::TOKEN_KINDS as $kind) {
                        yield "{$kind} token, {$method} {$path} in {$mode->value} mode" => [$path, $method, $mode, $kind];
                    }
                }
            }
        }
    }

    #[DataProvider('tokenOnPublicFileProvider')]
    public function test_a_license_token_does_not_change_the_outcome(
        string $path,
        string $method,
        EnforcementMode $mode,
        string $kind,
    ): void {
        $stc = $this->sdk($mode);
        $context = $this->context($path, $method);
        $context->authorizationHeader = 'License ' . $this->tokenOfKind($kind);

        $result = $stc->handleRequest($context);

        $this->assertInstanceOf(AllowResult::class, $result);
        $this->assertSame([], $result->headers);
        $this->assertSame(0, $this->botDetectorCalls, 'the bot detector must not be called');
        $this->assertSame(0, $this->jwksFetches, 'the token must not be verified');
        $this->assertSame([], $this->billingEvents, 'the token must not be billed');

        // Recorded as a token-carrying request whose token was not looked at,
        // the same values disabled mode records.
        $this->assertCount(1, $this->events);
        $payload = $this->events[0]->toArray();
        $this->assertSame($path, $payload['path']);
        $this->assertTrue($payload['has_token']);
        $this->assertSame('not_validated', $payload['token_outcome']);
        $this->assertSame('allow', $payload['final_action']);
        $this->assertSame($mode->value, $payload['enforcement_mode']);
    }

    /**
     * @return iterable<string, array{string, EnforcementMode, string}>
     */
    public static function nonLicenseAuthorizationProvider(): iterable
    {
        // The SDK only treats "License <token>" as a token; anything else is "no token".
        foreach (self::PUBLIC_PATHS as $path) {
            foreach (EnforcementMode::cases() as $mode) {
                foreach (['Bearer something', 'Basic dXNlcjpwYXNz', 'license lowercase-scheme', 'License'] as $header) {
                    yield "'{$header}', {$path} in {$mode->value} mode" => [$path, $mode, $header];
                }
            }
        }
    }

    #[DataProvider('nonLicenseAuthorizationProvider')]
    public function test_another_authorization_scheme_is_recorded_as_no_token(string $path, EnforcementMode $mode, string $header): void
    {
        $context = $this->context($path);
        $context->authorizationHeader = $header;

        $result = $this->sdk($mode)->handleRequest($context);

        $this->assertInstanceOf(AllowResult::class, $result);
        $this->assertSame([], $result->headers);
        $this->assertSame(0, $this->botDetectorCalls);
        $this->assertSame(0, $this->jwksFetches);
        $this->assertSame([], $this->billingEvents);

        $payload = $this->events[0]->toArray();
        $this->assertFalse($payload['has_token']);
        $this->assertSame('absent', $payload['token_outcome']);
        $this->assertSame('allow', $payload['final_action']);
    }

    // --- Token present on a request that is not a public-file read: unchanged ---

    /**
     * @return iterable<string, array{string, EnforcementMode, string}>
     */
    public static function tokenOnNonExemptRequestProvider(): iterable
    {
        $variants = [
            'POST /robots.txt',
            'lowercase get /license.xml',
            'no method, /robots.txt',
            'method unset, /robots.txt',
            '/robots.txt/',
            'raw path /article',
            'raw path /license.xml on /robots.txt',
            'raw path /robots.txt on /license.xml',
        ];
        foreach ($variants as $variant) {
            foreach (EnforcementMode::cases() as $mode) {
                foreach (['valid', 'expired'] as $kind) {
                    yield "{$kind} token, {$variant} in {$mode->value} mode" => [$variant, $mode, $kind];
                }
            }
        }
    }

    #[DataProvider('tokenOnNonExemptRequestProvider')]
    public function test_a_token_on_a_request_that_only_resembles_a_public_file_is_handled_as_on_any_other_path(
        string $variant,
        EnforcementMode $mode,
        string $kind,
    ): void {
        // Each variant against the same request for /article.
        [$context, $baseline] = match ($variant) {
            'POST /robots.txt' => [$this->context('/robots.txt', 'POST'), $this->context('/article', 'POST')],
            'lowercase get /license.xml' => [$this->context('/license.xml', 'get'), $this->context('/article', 'get')],
            'no method, /robots.txt' => [$this->context('/robots.txt', null), $this->context('/article', null)],
            'method unset, /robots.txt' => [$this->contextWithoutMethod('/robots.txt'), $this->context('/article', null)],
            '/robots.txt/' => [$this->context('/robots.txt/'), $this->context('/article')],
            'raw path /article' => [$this->context('/robots.txt'), $this->context('/article')],
            'raw path /license.xml on /robots.txt' => [$this->context('/robots.txt'), $this->context('/article')],
            'raw path /robots.txt on /license.xml' => [$this->context('/license.xml'), $this->context('/article')],
        };
        if ($variant === 'raw path /article') {
            $context->rawPath = '/article';
            $baseline->rawPath = '/article';
        }
        if ($variant === 'raw path /license.xml on /robots.txt') {
            $context->rawPath = '/license.xml';
        }
        if ($variant === 'raw path /robots.txt on /license.xml') {
            $context->rawPath = '/robots.txt';
        }
        $token = $this->tokenOfKind($kind);

        [$expected, $expectedEvent, $expectedBilling] = $this->handle($mode, $baseline, $token);
        [$actual, $actualEvent, $actualBilling] = $this->handle($mode, $context, $token);

        $this->assertEquals($expected, $actual);
        $this->assertSame($expectedEvent, $actualEvent);
        $this->assertSame($expectedBilling, $actualBilling);
        $this->assertTokenHandledAsBefore($mode, $kind, $actual, $actualEvent, $actualBilling);
    }

    /**
     * @return iterable<string, array{EnforcementMode, string}>
     */
    public static function modeAndTokenKindProvider(): iterable
    {
        foreach (EnforcementMode::cases() as $mode) {
            foreach (['valid', 'expired'] as $kind) {
                yield "{$kind} token in {$mode->value} mode" => [$mode, $kind];
            }
        }
    }

    #[DataProvider('modeAndTokenKindProvider')]
    public function test_a_token_on_another_path_is_handled_as_before(EnforcementMode $mode, string $kind): void
    {
        [$result, $event, $billing] = $this->handle($mode, $this->context('/article'), $this->tokenOfKind($kind));

        $this->assertTokenHandledAsBefore($mode, $kind, $result, $event, $billing);
    }

    #[DataProvider('modeAndTokenKindProvider')]
    public function test_a_token_with_a_crafted_host_header_is_handled_as_before(EnforcementMode $mode, string $kind): void
    {
        $server = [
            'HTTPS' => 'on',
            'HTTP_HOST' => 'example.com/robots.txt?',
            'REQUEST_URI' => '/article',
            'REQUEST_METHOD' => 'GET',
            'HTTP_USER_AGENT' => 'SupertabBot/1.0',
            'HTTP_AUTHORIZATION' => 'License ' . $this->tokenOfKind($kind),
        ];

        [$result, $event, $billing] = $this->handle($mode, RequestContext::fromServer($server));

        $this->assertTokenHandledAsBefore($mode, $kind, $result, $event, $billing);
    }

    #[DataProvider('publicPathProvider')]
    public function test_a_token_for_another_path_would_be_refused(string $path): void
    {
        // Control for the token kinds above: on a request that is not exempt,
        // a token issued for /article is refused, so the exemption is what lets
        // it through on the public files.
        [$result, $event] = $this->handle(EnforcementMode::ENFORCE, $this->context($path, 'POST'), $this->tokenOfKind('for another path'));

        $this->assertInstanceOf(BlockResult::class, $result);
        $this->assertSame('block', $event['final_action']);
        $this->assertTrue($event['has_token']);
        $this->assertNotSame('not_validated', $event['token_outcome']);
    }

    // --- Raw path: the decision is made on the path the application really serves ---

    #[DataProvider('publicPathProvider')]
    public function test_a_context_built_from_server_variables_is_exempt(string $path): void
    {
        $result = $this->sdk()->handleRequest(RequestContext::fromServer($this->server("{$path}?v=1")));

        $this->assertInstanceOf(AllowResult::class, $result);
        $this->assertSame([], $result->headers);
        $this->assertSame(0, $this->botDetectorCalls);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function spoofedServerProvider(): iterable
    {
        // The URL is assembled from the client's Host header, so a crafted Host
        // can make the URL's path read "/robots.txt" while PHP serves REQUEST_URI.
        yield 'path injected through the Host header' => [[
            'HTTP_HOST' => 'example.com/robots.txt?',
            'REQUEST_URI' => '/article',
        ]];
        yield 'path injected through the Host header, as a fragment' => [[
            'HTTP_HOST' => 'example.com/robots.txt#',
            'REQUEST_URI' => '/article',
        ]];
        yield 'path injected through SERVER_NAME' => [[
            'SERVER_NAME' => 'example.com/license.xml?',
            'REQUEST_URI' => '/article',
        ]];
        yield 'absolute-form request target' => [[
            'HTTP_HOST' => 'example.com',
            'REQUEST_URI' => 'https://example.com/robots.txt',
        ]];
        yield 'fragment in the request target' => [[
            'HTTP_HOST' => 'example.com',
            'REQUEST_URI' => '/robots.txt#/../article',
        ]];
        yield 'dot segments in the request target' => [[
            'HTTP_HOST' => 'example.com',
            'REQUEST_URI' => '/static/../robots.txt',
        ]];
        yield 'encoded dot segments in the request target' => [[
            'HTTP_HOST' => 'example.com',
            'REQUEST_URI' => '/%2e%2e/robots.txt',
        ]];
        yield 'public path only in the query string' => [[
            'HTTP_HOST' => 'example.com',
            'REQUEST_URI' => '/article?/robots.txt',
        ]];
        yield 'non-GET method' => [[
            'HTTP_HOST' => 'example.com',
            'REQUEST_URI' => '/robots.txt',
            'REQUEST_METHOD' => 'POST',
        ]];
        // The SDK reads the real method only; an override header changes nothing.
        yield 'method override header on a POST' => [[
            'HTTP_HOST' => 'example.com',
            'REQUEST_URI' => '/robots.txt',
            'REQUEST_METHOD' => 'POST',
            'HTTP_X_HTTP_METHOD_OVERRIDE' => 'GET',
        ]];
    }

    /**
     * @param  array<string, string>  $server
     */
    #[DataProvider('spoofedServerProvider')]
    public function test_a_request_that_only_looks_like_a_public_file_is_not_exempt(array $server): void
    {
        $server += ['HTTPS' => 'on', 'REQUEST_METHOD' => 'GET', 'HTTP_USER_AGENT' => 'SupertabBot/1.0'];

        $result = $this->sdk()->handleRequest(RequestContext::fromServer($server));

        $this->assertInstanceOf(BlockResult::class, $result);
        $this->assertSame(401, $result->status);
        $this->assertSame(1, $this->botDetectorCalls);
    }

    public function test_the_raw_path_must_match_as_well_as_the_url(): void
    {
        // A caller that serves a different path than the URL it reports.
        $context = $this->context('/robots.txt');
        $context->rawPath = '/article';

        $this->assertInstanceOf(BlockResult::class, $this->sdk()->handleRequest($context));
    }

    public function test_the_raw_path_cannot_exempt_a_url_that_does_not_match(): void
    {
        $context = $this->context('/article');
        $context->rawPath = '/robots.txt';

        $this->assertInstanceOf(BlockResult::class, $this->sdk()->handleRequest($context));
    }

    /**
     * @return iterable<string, array{string, string, EnforcementMode}>
     */
    public static function mismatchedRawPathProvider(): iterable
    {
        foreach ([['/robots.txt', '/license.xml'], ['/license.xml', '/robots.txt']] as [$urlPath, $rawPath]) {
            foreach (EnforcementMode::cases() as $mode) {
                yield "url {$urlPath}, raw path {$rawPath} in {$mode->value} mode" => [$urlPath, $rawPath, $mode];
            }
        }
    }

    #[DataProvider('mismatchedRawPathProvider')]
    public function test_a_raw_path_naming_the_other_public_file_is_not_exempt(
        string $urlPath,
        string $rawPath,
        EnforcementMode $mode,
    ): void {
        // Both paths are public, but they must name the same file.
        $context = $this->context($urlPath);
        $context->rawPath = $rawPath;

        [$expected, $expectedEvent, $expectedDetectorCalls] = $this->handleWithoutToken($mode, $this->context('/article'));
        [$actual, $actualEvent, $actualDetectorCalls] = $this->handleWithoutToken($mode, $context);

        $this->assertEquals($expected, $actual);
        $this->assertSame($expectedEvent, $actualEvent);
        $this->assertSame($expectedDetectorCalls, $actualDetectorCalls);
        $this->assertSame(1, $actualDetectorCalls);
    }

    /**
     * @return iterable<string, array{string, EnforcementMode}>
     */
    public static function unsetMethodProvider(): iterable
    {
        foreach (['/article', '/robots.txt', '/license.xml'] as $path) {
            foreach (EnforcementMode::cases() as $mode) {
                yield "{$path} in {$mode->value} mode" => [$path, $mode];
            }
        }
    }

    #[DataProvider('unsetMethodProvider')]
    public function test_a_context_without_a_method_property_is_handled_as_one_without_a_method(
        string $path,
        EnforcementMode $mode,
    ): void {
        // A context whose method was unset (or that was hydrated without one)
        // does not throw, and is not exempt: it is handled as a null method on
        // any other path, as origin/main handles it.
        [$expected, $expectedEvent, $expectedDetectorCalls] = $this->handleWithoutToken($mode, $this->context('/article', null));
        [$actual, $actualEvent, $actualDetectorCalls] = $this->handleWithoutToken($mode, $this->contextWithoutMethod($path));

        $this->assertEquals($expected, $actual);
        $this->assertSame($expectedEvent, $actualEvent);
        $this->assertSame($expectedDetectorCalls, $actualDetectorCalls);
        $this->assertSame(1, $actualDetectorCalls);
    }

    public function test_the_raw_path_is_compared_as_given(): void
    {
        // No query stripping, decoding or normalising: the caller passes the bare path.
        foreach (['/robots.txt?v=1', '/robots%2Etxt', '/x/../robots.txt', '/robots.txt/', ''] as $rawPath) {
            SupertabConnect::resetInstance();
            $context = $this->context('/robots.txt');
            $context->rawPath = $rawPath;

            $this->assertInstanceOf(BlockResult::class, $this->sdk()->handleRequest($context), $rawPath);
        }
    }

    public function test_a_context_serialized_before_raw_path_existed_is_handled_as_without_one(): void
    {
        foreach (['/robots.txt', '/article'] as $path) {
            // Serialized before RequestContext had rawPath: the property is absent from the payload.
            $serialized = serialize($this->context($path));
            $withoutRawPath = preg_replace(
                ['/s:7:"rawPath";N;/', '/^O:(\d+):"([^"]+)":(\d+):/'],
                ['', 'O:$1:"$2":' . (count(get_object_vars($this->context($path))) - 1) . ':'],
                $serialized,
            );
            $this->assertNotSame($serialized, $withoutRawPath);
            $this->assertStringNotContainsString('rawPath', $withoutRawPath);

            SupertabConnect::resetInstance();
            $expected = $this->sdk()->handleRequest($this->context($path));
            SupertabConnect::resetInstance();
            $actual = $this->sdk()->handleRequest(unserialize($withoutRawPath));

            $this->assertEquals($expected, $actual, $path);
        }
    }

    // --- Helpers ---

    private function sdk(EnforcementMode $mode = EnforcementMode::ENFORCE): SupertabConnect
    {
        $this->events = [];
        $this->billingEvents = [];
        $this->botDetectorCalls = 0;
        $this->jwksFetches = 0;

        // Counts every request as a bot, so the outcome never rests on the detector's heuristics.
        $botDetector = $this->createStub(BotDetectorInterface::class);
        $botDetector->method('isBot')->willReturnCallback(function (): bool {
            $this->botDetectorCalls++;

            return true;
        });

        $transport = $this->createStub(AnalyticsTransportInterface::class);
        $transport->method('emit')->willReturnCallback(function (AnalyticsEvent $event): void {
            $this->events[] = $event;
        });

        $httpClient = $this->createStub(HttpClientInterface::class);
        $httpClient->method('get')->willReturnCallback(function (): array {
            $this->jwksFetches++;

            return [
                'statusCode' => 200,
                'body' => (string) json_encode($this->jwks),
            ];
        });
        $httpClient->method('post')->willReturnCallback(function (string $url, string $body): array {
            $this->billingEvents[] = json_decode($body, true);

            return ['statusCode' => 200, 'body' => ''];
        });

        return new SupertabConnect(
            apiKey: 'test-key',
            enforcement: $mode,
            botDetector: $botDetector,
            httpClient: $httpClient,
            analyticsTransport: $transport,
        );
    }

    private function context(string $pathAndQuery, ?string $method = 'GET'): RequestContext
    {
        return new RequestContext(
            url: self::ORIGIN . $pathAndQuery,
            userAgent: 'SupertabBot/1.0',
            method: $method,
            requestId: 'req-1',
        );
    }

    private function contextWithoutMethod(string $pathAndQuery): RequestContext
    {
        $context = $this->context($pathAndQuery);
        unset($context->method);

        return $context;
    }

    /**
     * Run one request without a token through a fresh SDK instance and return
     * the result, the analytics event without its per-request fields, and the
     * number of bot-detector calls.
     *
     * @return array{HandlerResult, array<string, mixed>, int}
     */
    private function handleWithoutToken(EnforcementMode $mode, RequestContext $context): array
    {
        SupertabConnect::resetInstance();
        $result = $this->sdk($mode)->handleRequest($context);

        $this->assertCount(1, $this->events);
        $event = $this->events[0]->toArray();
        $this->assertSame(parse_url($context->url, PHP_URL_PATH), $event['path']);
        unset($event['path'], $event['timestamp']);
        $this->assertSame([], $this->billingEvents);

        return [$result, $event, $this->botDetectorCalls];
    }

    /**
     * @return array<string, string>
     */
    private function server(string $requestUri): array
    {
        return [
            'HTTPS' => 'on',
            'HTTP_HOST' => 'example.com',
            'REQUEST_URI' => $requestUri,
            'REQUEST_METHOD' => 'GET',
            'HTTP_USER_AGENT' => 'SupertabBot/1.0',
        ];
    }

    /**
     * Run one request through a fresh SDK instance and return what can be
     * compared across paths: the result, the analytics event without its
     * per-request fields, and the billing event's properties without the page
     * URL (null when no billing event was recorded). With $token, it is sent
     * as "License <token>".
     *
     * @return array{HandlerResult, array<string, mixed>, array<string, mixed>|null}
     */
    private function handle(EnforcementMode $mode, RequestContext $context, ?string $token = null): array
    {
        SupertabConnect::resetInstance();
        $stc = $this->sdk($mode);

        if ($token !== null) {
            $context->authorizationHeader = "License {$token}";
        }
        $result = $stc->handleRequest($context);

        $this->assertSame(0, $this->botDetectorCalls, 'a token skips bot detection on every path');
        $this->assertCount(1, $this->events);
        $event = $this->events[0]->toArray();
        $this->assertSame(parse_url($context->url, PHP_URL_PATH), $event['path']);
        unset($event['path'], $event['timestamp']);

        $this->assertLessThanOrEqual(1, count($this->billingEvents));
        $billing = null;
        if ($this->billingEvents !== []) {
            $billing = $this->findProperties($this->billingEvents[0]);
            $this->assertSame($context->url, $billing['page_url']);
            unset($billing['page_url']);
        }

        return [$result, $event, $billing];
    }

    /**
     * What origin/main does with a token on any path: verified and billed,
     * except in disabled mode, which allows without looking at it.
     *
     * @param  array<string, mixed>  $event
     * @param  array<string, mixed>|null  $billing
     */
    private function assertTokenHandledAsBefore(
        EnforcementMode $mode,
        string $kind,
        HandlerResult $result,
        array $event,
        ?array $billing,
    ): void {
        $this->assertTrue($event['has_token']);
        $this->assertSame($mode->value, $event['enforcement_mode']);

        if ($mode === EnforcementMode::DISABLED) {
            $this->assertInstanceOf(AllowResult::class, $result);
            $this->assertSame('not_validated', $event['token_outcome']);
            $this->assertSame('allow', $event['final_action']);
            $this->assertSame(0, $this->jwksFetches);
            $this->assertNull($billing);

            return;
        }

        $this->assertSame(1, $this->jwksFetches, 'the token is verified');

        if ($kind === 'valid') {
            $this->assertInstanceOf(AllowResult::class, $result);
            $this->assertSame([], $result->headers);
            $this->assertSame('valid', $event['token_outcome']);
            $this->assertSame('allow', $event['final_action']);
            $this->assertSame('valid', $billing['verification_status']);

            return;
        }

        $this->assertInstanceOf(BlockResult::class, $result);
        $this->assertSame(401, $result->status);
        $this->assertSame('expired', $event['token_outcome']);
        $this->assertSame('block', $event['final_action']);
        $this->assertSame('invalid', $billing['verification_status']);
    }

    private function tokenOfKind(string $kind): string
    {
        return match ($kind) {
            'valid' => $this->token(['exp' => time() + 3600]),
            'expired' => $this->token(['exp' => time() - 3600]),
            'for another path' => $this->token(['exp' => time() + 3600, 'aud' => self::ORIGIN . '/article']),
            'malformed' => 'not-a-jwt',
            'empty' => '',
        };
    }

    /**
     * Locate the billing event's properties wherever the recorder nests them.
     *
     * @param  array<string, mixed>  $body
     *
     * @return array<string, mixed>
     */
    private function findProperties(array $body): array
    {
        if (isset($body['page_url'])) {
            return $body;
        }
        foreach ($body as $value) {
            if (is_array($value)) {
                $found = $this->findProperties($value);
                if ($found !== []) {
                    return $found;
                }
            }
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function token(array $claims): string
    {
        return JWT::encode(
            $claims + ['iss' => self::BASE_URL, 'aud' => self::ORIGIN, 'license_id' => 'lic_123'],
            $this->privateKey,
            'ES256',
            $this->kid,
        );
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
