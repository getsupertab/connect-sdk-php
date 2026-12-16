<?php

declare(strict_types=1);

namespace Supertab\Connect\Http;

use Supertab\Connect\Analytics\CdnRequestSignals;

final class RequestContext
{
    /**
     * Declared with a default rather than promoted, so a context serialized
     * before this property existed still reads as null once unserialized.
     */
    public ?string $rawPath = null;

    /**
     * @param  array<string, string>  $headers  Header keys are normalized when converted to event properties
     * @param  string|null  $method  HTTP request method (analytics).
     * @param  string|null  $clientIp  Connecting client IP (analytics). Defaults to REMOTE_ADDR via fromGlobals().
     * @param  string|null  $requestId  Request identifier (analytics). A UUID is generated downstream if null.
     * @param  string|null  $requestCountry  Injection-only classification signal; never auto-derived at the origin.
     * @param  int|null  $requestAsn  Injection-only classification signal; never auto-derived at the origin.
     * @param  string|null  $tlsFingerprint  Injection-only classification signal; never auto-derived at the origin.
     * @param  CdnRequestSignals|null  $cdnSignals  Injection-only Capture-v2 CDN plumbing (TLS/transport signals,
     *                                              verified-bot category, …); not derivable at a PHP origin.
     * @param  string|null  $rawPath  Path of the request exactly as the application serves it: no query string,
     *                                no decoding, no dot-segment removal. fromServer() sets it from REQUEST_URI.
     *                                When set, the robots.txt / license.xml exemption in handleRequest() also
     *                                requires it to be exactly one of those paths, so it can only narrow the
     *                                exemption. Set it when `url` may not match what is served (for example a
     *                                URL assembled from the Host header, or one your framework normalised).
     */
    public function __construct(
        public string $url,
        public ?string $authorizationHeader = null,
        public ?string $userAgent = null,
        public ?string $accept = null,
        public ?string $acceptLanguage = null,
        public ?string $secChUa = null,
        public array $headers = [],
        public ?string $method = null,
        public ?string $clientIp = null,
        public ?string $requestId = null,
        public ?string $requestCountry = null,
        public ?int $requestAsn = null,
        public ?string $tlsFingerprint = null,
        public ?CdnRequestSignals $cdnSignals = null,
        ?string $rawPath = null,
    ) {
        $this->rawPath = $rawPath;
    }

    /**
     * Resolve the Authorization header from $_SERVER, falling back to the
     * SAPI's raw request headers.
     *
     * Apache with mod_php withholds Authorization from the CGI-style
     * $_SERVER variables (a CGI-era security behavior), while
     * getallheaders() still exposes it. Without the fallback, challenge and
     * license-token verification silently fail closed on vanilla Apache —
     * every bearer looks absent.
     *
     * @param array<string, mixed> $server Typically $_SERVER
     * @param array<string, mixed> $requestHeaders Raw request headers as reported by getallheaders()
     */
    public static function resolveAuthorizationHeader(array $server, array $requestHeaders): ?string
    {
        $auth = $server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
        if (is_string($auth) && $auth !== '') {
            return $auth;
        }

        foreach ($requestHeaders as $name => $value) {
            if (strcasecmp((string) $name, 'Authorization') === 0 && is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * Build a RequestContext from PHP's $_SERVER superglobal.
     */
    public static function fromGlobals(): self
    {
        return self::fromServer(
            $_SERVER,
            function_exists('getallheaders') ? (getallheaders() ?: []) : [],
        );
    }

    /**
     * Build a RequestContext from a $_SERVER-shaped array, for hosts that
     * pre-process $_SERVER (e.g. WordPress adds slashes to it).
     *
     * @param array<string, mixed> $server $_SERVER-shaped array
     * @param array<string, mixed> $requestHeaders Raw request headers as reported by getallheaders()
     */
    public static function fromServer(array $server, array $requestHeaders = []): self
    {
        $scheme = (! empty($server['HTTPS']) && $server['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $server['HTTP_HOST'] ?? $server['SERVER_NAME'] ?? 'localhost';
        $uri = $server['REQUEST_URI'] ?? '/';
        $url = "{$scheme}://{$host}{$uri}";

        // The request target as PHP received it, cut at the query string only.
        // `$url` above embeds the client's Host header, so its path alone is
        // not proof of what is being served.
        $rawPath = explode('?', (string) $uri, 2)[0];

        $authorization = self::resolveAuthorizationHeader($server, $requestHeaders);

        $userAgent = $server['HTTP_USER_AGENT'] ?? null;
        $accept = $server['HTTP_ACCEPT'] ?? null;
        $acceptLanguage = $server['HTTP_ACCEPT_LANGUAGE'] ?? null;
        $secChUa = $server['HTTP_SEC_CH_UA'] ?? null;

        // Analytics signals available natively at the origin.
        $method = $server['REQUEST_METHOD'] ?? null;
        $clientIp = $server['REMOTE_ADDR'] ?? null;
        $requestId = $server['HTTP_X_REQUEST_ID'] ?? null;

        $headers = [];
        foreach ($server as $key => $value) {
            if (! is_string($key) || ! is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = $value;
                continue;
            }
            // Content-Type and Content-Length are exposed without the HTTP_ prefix in CGI/FPM
            if ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $name = strtolower(str_replace('_', '-', $key));
                $headers[$name] = $value;
            }
        }

        return new self(
            url: $url,
            authorizationHeader: $authorization,
            userAgent: $userAgent,
            accept: $accept,
            acceptLanguage: $acceptLanguage,
            secChUa: $secChUa,
            headers: $headers,
            method: $method,
            clientIp: $clientIp,
            requestId: $requestId,
            rawPath: $rawPath,
        );
    }
}
