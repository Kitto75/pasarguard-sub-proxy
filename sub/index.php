<?php

if (empty($_SERVER['HTTP_USER_AGENT'])) {
    http_response_code(403);
    exit();
}

// PUT YOUR BASE URL HERE
const UPSTREAM = '';

$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
$url = UPSTREAM . $requestUri;

/**
 * Headers that must never be forwarded (hop-by-hop / connection-specific,
 * per RFC 7230 §6.1, plus a few that break proxying in practice)
 */
const REQUEST_HEADERS_TO_STRIP = [
    'host',
    'content-length',
    'connection',
    'accept-encoding', // let cURL handle compression negotiation
    'expect',          // avoid the "100-continue" round trip stall
    'transfer-encoding',
    'keep-alive',
    'proxy-connection',
];

const RESPONSE_HEADERS_TO_STRIP = [
    'transfer-encoding', // cURL already de-chunks the body for us
    'connection',
    'keep-alive',
    'content-encoding',  // cURL already decompressed the body (CURLOPT_ENCODING)
    'content-length',    // PHP/Apache will recalculate this correctly
];

/**
 * Build forwarded headers from the client request
 */
$forwardHeaders = [];

foreach (getallheaders() as $name => $value) {
    if (in_array(strtolower($name), REQUEST_HEADERS_TO_STRIP, true)) {
        continue;
    }
    $forwardHeaders[] = "$name: $value";
}

$ch = curl_init($url);

// Collect upstream response headers so we can relay them to the client
$responseHeaders = [];

curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_MAXREDIRS      => 5,
    CURLOPT_HEADER         => false,

    // forward full client user agent
    CURLOPT_USERAGENT      => $_SERVER['HTTP_USER_AGENT'],

    // send all client headers upstream (minus hop-by-hop ones)
    CURLOPT_HTTPHEADER     => $forwardHeaders,

    // auto-handle gzip / br / deflate
    CURLOPT_ENCODING       => '',

    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_SSL_VERIFYHOST => false,

    // --- Timeouts: fail fast instead of hanging ---
    CURLOPT_CONNECTTIMEOUT => 5,   // max time to establish the connection
    CURLOPT_TIMEOUT         => 20, // max total time for the whole request

    // --- Performance tuning ---
    CURLOPT_TCP_NODELAY     => true,               // disable Nagle's algorithm
    CURLOPT_TCP_KEEPALIVE   => 1,
    CURLOPT_TCP_KEEPIDLE    => 60,
    CURLOPT_TCP_KEEPINTVL   => 15,
    CURLOPT_HTTP_VERSION    => CURL_HTTP_VERSION_2TLS, // use HTTP/2 if upstream supports it
    CURLOPT_DNS_CACHE_TIMEOUT => 120,

    // capture response headers to relay back to the client
    CURLOPT_HEADERFUNCTION => function ($curl, $headerLine) use (&$responseHeaders) {
        $len = strlen($headerLine);
        $parts = explode(':', $headerLine, 2);
        if (count($parts) === 2) {
            $responseHeaders[] = [trim($parts[0]), trim($parts[1])];
        }
        return $len;
    },

    // proxy
    // if you get a connection error, try using a simple http/socks5 proxy
    // curl proxy types: https://curl.se/libcurl/c/CURLOPT_PROXYTYPE.html
    // CURLOPT_PROXYTYPE      => CURLPROXY_HTTP,
    // CURLOPT_PROXY          => '0.0.0.0:443',
    // CURLOPT_PROXYUSERPWD   => 'username:password',
]);

// forward request body (POST/PUT/etc)
$method = $_SERVER['REQUEST_METHOD'];

if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'])) {
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_POSTFIELDS, file_get_contents('php://input'));
}

$response = curl_exec($ch);

if ($response === false) {
    $error = curl_error($ch);
    $errno = curl_errno($ch);
    curl_close($ch);
    http_response_code(502);
    // CURLE_OPERATION_TIMEDOUT = 28, CURLE_COULDNT_CONNECT = 7
    error_log("Proxy error ($errno): $error for $url");
    exit("Bad Gateway.");
}

$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

curl_close($ch);

http_response_code($httpCode);

// Relay every upstream response header (minus hop-by-hop ones) instead of
// just Content-Type. This is what was breaking cookies/CORS/redirects.
foreach ($responseHeaders as [$name, $value]) {
    if (in_array(strtolower($name), RESPONSE_HEADERS_TO_STRIP, true)) {
        continue;
    }
    // Set-Cookie can appear multiple times, don't let PHP's header()
    // collapse them into one
    $replace = strtolower($name) !== 'set-cookie';
    header("$name: $value", $replace);
}

echo $response;