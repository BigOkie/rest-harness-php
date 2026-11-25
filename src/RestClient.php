<?php

declare(strict_types=1);

namespace RestHarness;

class RestClient
{
    private string $baseUrl;
    private ?string $basicUser;
    private ?string $basicPassword;

    private ?string $hmacUsername;
    private ?string $hmacSecret; // already-decoded key (e.g. "02df0d8c030e...")
    private string $defaultAuthMode; // "basic" | "hmac"
    private bool $hmacDebug;

    public function __construct(
        string $baseUrl,
        ?string $basicUser,
        ?string $basicPassword,
        ?string $hmacUsername,
        ?string $hmacSecret,
        string $defaultAuthMode = 'basic',
        bool $hmacDebug = false
    ) {
        $this->baseUrl        = rtrim($baseUrl, '/');
        $this->basicUser      = $basicUser ?: null;
        $this->basicPassword  = $basicPassword ?: null;
        $this->hmacUsername   = $hmacUsername ?: null;
        $this->hmacSecret     = $hmacSecret ?: null;
        $this->defaultAuthMode = strtolower($defaultAuthMode) === 'hmac' ? 'hmac' : 'basic';
        $this->hmacDebug      = $hmacDebug;
    }

    /**
     * Perform an HTTP request.
     *
     * @param string $method  HTTP method (GET, POST, etc.)
     * @param string $path    API path, e.g. "/tokenization/tokenize"
     * @param array  $query   Query params (omit, etc.)
     * @param array  $headers Extra headers
     * @param mixed  $body    Array/object for JSON or null
     * @param string $authMode "basic" | "hmac" (scenario override)
     *
     * @return array{status:int,json:mixed,latency:float,error:?string}
     */
    public function request(
        string $method,
        string $path,
        array $query = [],
        array $headers = [],
        mixed $body = null,
        string $authMode = ''
    ): array {
        $method = strtoupper($method);
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . $path;
        }

        // Build query string for URL + canonical resource.
        $queryString = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $fullUrl = $this->baseUrl . $path;
        if ($queryString !== '') {
            $fullUrl .= '?' . $queryString;
        }

        // Prepare JSON body (minified).
        if ($body === null) {
            $bodyJson = '';
        } elseif (is_string($body)) {
            // Assume caller already provided JSON string.
            $bodyJson = $body;
        } else {
            $bodyJson = json_encode($body, JSON_UNESCAPED_SLASHES);
            if ($bodyJson === false) {
                $bodyJson = '';
            }
        }

        // Ensure Content-Type is set if we're sending JSON.
        $normalizedHeaders = [];
        $hasContentType = false;
        foreach ($headers as $k => $v) {
            $normalizedHeaders[] = $k . ': ' . $v;
            if (strcasecmp($k, 'Content-Type') === 0) {
                $hasContentType = true;
            }
        }
        if (!$hasContentType && $bodyJson !== '') {
            $normalizedHeaders[] = 'Content-Type: application/json';
        }

        // Determine auth mode (scenario override beats default).
        $mode = strtolower($authMode) ?: $this->defaultAuthMode;
        if (!in_array($mode, ['basic', 'hmac'], true)) {
            $mode = $this->defaultAuthMode;
        }

        // Apply authentication (Basic or HMAC).
        $curl = curl_init();
        $userPwd = null;
        if ($mode === 'basic' && $this->basicUser !== null && $this->basicPassword !== null) {
            $userPwd = $this->basicUser . ':' . $this->basicPassword;
        } elseif ($mode === 'hmac' && $this->hmacUsername !== null && $this->hmacSecret !== null) {
            $this->applyHmacHeaders(
                $method,
                $path,
                $queryString,
                $bodyJson,
                $normalizedHeaders
            );
        }

        // Now do the request.
        curl_setopt_array($curl, [
            CURLOPT_URL            => $fullUrl,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => false,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $normalizedHeaders,
            CURLOPT_TIMEOUT        => 30,
        ]);

        if ($userPwd !== null) {
            curl_setopt($curl, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
            curl_setopt($curl, CURLOPT_USERPWD, $userPwd);
        }

        if ($bodyJson !== '' && in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $bodyJson);
        }

        // REST debug (toggle): prints request + response previews without needing to edit scenario files.
        // Enable with: REST_HARNESS_DEBUG=1
        if (getenv('REST_HARNESS_DEBUG') === '1') {
            fwrite(STDERR, "REST DEBUG ▶ {$method} {$fullUrl}\n");

            // Headers (redact Authorization)
            if (!empty($normalizedHeaders)) {
                $safe = [];
                foreach ($normalizedHeaders as $h) {
                    if (stripos($h, 'authorization:') === 0) {
                        $safe[] = 'Authorization: ***redacted***';
                    } else {
                        $safe[] = $h;
                    }
                }
                fwrite(STDERR, "REST DEBUG   headers: " . json_encode($safe, JSON_UNESCAPED_SLASHES) . "\n");
            }

            // Body preview
            if ($bodyJson !== '') {
                $p = $bodyJson;
                if (strlen($p) > 4000) $p = substr($p, 0, 4000) . '...<truncated>';
                fwrite(STDERR, "REST DEBUG   body: {$p}\n");
            } else {
                fwrite(STDERR, "REST DEBUG   body: <empty>\n");
            }
        }


        $start = microtime(true);
        $responseBody = curl_exec($curl);
        $end   = microtime(true);

        $latMs = ($end - $start) * 1000.0;

        if ($responseBody === false) {
            $err = curl_error($curl);
            curl_close($curl);
            return [
                'status'  => 0,
                'json'    => null,
                'latency' => $latMs,
                'error'   => 'cURL error: ' . $err,
            ];
        }

        $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        if (getenv('REST_HARNESS_DEBUG') === '1') {
            $p = is_string($responseBody) ? $responseBody : '';
            if (strlen($p) > 4000) $p = substr($p, 0, 4000) . '...<truncated>';
            fwrite(STDERR, "REST DEBUG ◀ status={$httpCode}\n");
            fwrite(STDERR, "REST DEBUG   resp: {$p}\n");
        }


        $json = null;
        $err  = null;
        $decoded = json_decode($responseBody, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            $json = $decoded;
        } else {
            $json = $responseBody;
        }

        if ($httpCode >= 400) {
            $err = "HTTP {$httpCode}";
            if (is_array($json)) {
                if (isset($json['errorCode']) || isset($json['errCode'])) {
                    $code = $json['errorCode'] ?? $json['errCode'];
                    $msg  = $json['message']   ?? $json['errMessage'] ?? '';
                    $err .= " errorCode={$code}";
                    if ($msg !== '') {
                        $err .= " message={$msg}";
                    }
                }
            }
        }

        return [
            'status'   => $httpCode,
            'json'     => $json,
            'body'     => is_string($responseBody) ? $responseBody : '',
            'latency'  => $latMs,
            'error'    => $err,
            // Optional: useful for diagnostics
            'url'      => $fullUrl,
            'method'   => $method,
        ];
    }

    /**
     * Apply HMAC auth header to the $headers array (in-place).
     *
     * Canonical resource must be: /api/... plus query string (if any),
     * i.e. "Path+Query" as per your Bruno HMAC debug.
     */
    private function applyHmacHeaders(
        string $method,
        string $path,
        string $queryString,
        string $bodyJson,
        array &$headers
    ): void {
        // Base path from baseUrl, e.g. "/api"
        $apiPath = parse_url($this->baseUrl, PHP_URL_PATH) ?? '';
        if ($apiPath === '' || $apiPath === '/') {
            $canonicalResource = $path;
        } else {
            $canonicalResource = rtrim($apiPath, '/') . $path;
        }

        if ($queryString !== '') {
            $canonicalResource .= '?' . $queryString;
        }

        $nonce     = bin2hex(random_bytes(12)); // 24 hex chars
        $timestamp = time();

        $contentHash = hash('sha256', $bodyJson);

        $stringToHash =
            $method . ' ' . $canonicalResource . "\n" .
            $nonce . "\n" .
            $timestamp . "\n" .
            "\n" .
            $contentHash;

        // HMAC-SHA256; $this->hmacSecret is already the decoded key string
        $signatureHex = hash_hmac('sha256', $stringToHash, $this->hmacSecret);

        if ($this->hmacDebug) {
            fwrite(STDOUT, "HMAC-DEBUG [{$method} {$path}]\n");
            fwrite(STDOUT, "  canonicalResource: {$canonicalResource}\n");
            fwrite(STDOUT, "  nonce: {$nonce}\n");
            fwrite(STDOUT, "  timestamp: {$timestamp}\n");
            fwrite(STDOUT, "  bodyJson: {$bodyJson}\n");
            fwrite(STDOUT, "  contentHash: {$contentHash}\n");
            fwrite(STDOUT, "  stringToHash:\n");
            fwrite(STDOUT, "    " . str_replace("\n", "\n    ", $stringToHash) . "\n");
            fwrite(STDOUT, "  signature (hex): {$signatureHex}\n");
        }

        $authHeader = sprintf(
            'Hmac username="%s", nonce="%s", timestamp="%d", response="%s"',
            $this->hmacUsername,
            $nonce,
            $timestamp,
            $signatureHex
        );

        $headers[] = 'Authorization: ' . $authHeader;
    }
}
