<?php
declare(strict_types=1);

/* ================= تنظیمات ================= */
const UPSTREAM_HOST   = 'cf.domain.com'; // change it to your real subdomain that pointing to your vps via cloudflare proxy 
const UPSTREAM_SCHEME = 'https';
const VERIFY_SSL      = true;   // اگه خطای SSL گرفتی (CA قدیمی هاست) false کن
const REWRITE_JSON    = false;  // JSON ممکنه آدرس سرور کانفیگ‌ها رو داشته باشه؛ فقط اگه لازمه true کن
const MAX_ATTEMPTS    = 2;
/* =========================================== */

const UPSTREAM = UPSTREAM_SCHEME . '://' . UPSTREAM_HOST;

if (empty($_SERVER['HTTP_USER_AGENT'])) {
    http_response_code(403);
    exit;
}

$publicHost = $_SERVER['HTTP_HOST'] ?? '';
if (!preg_match('/^[A-Za-z0-9.\-:]+$/', $publicHost)) {
    http_response_code(400);
    exit;
}
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
    || (($_SERVER['SERVER_PORT'] ?? '') === '443');
$publicScheme = $isHttps ? 'https' : 'http';
$publicBase   = $publicScheme . '://' . $publicHost;

/** دامنهٔ آپstream -> دامنهٔ عمومی */
function to_public(string $text): string
{
    global $publicBase, $publicHost, $publicScheme;
    $h = UPSTREAM_HOST;
    return str_ireplace(
        [
            'https:\/\/' . $h, 'http:\/\/' . $h,
            'https://' . $h,   'http://' . $h,
            '\/\/' . $h,       '//' . $h,
            $h,
        ],
        [
            $publicScheme . ':\/\/' . $publicHost, $publicScheme . ':\/\/' . $publicHost,
            $publicBase,       $publicBase,
            '\/\/' . $publicHost, '//' . $publicHost,
            $publicHost,
        ],
        $text
    );
}

/** دامنهٔ عمومی -> دامنهٔ آپstream (برای Origin/Referer) */
function to_upstream(string $text): string
{
    global $publicHost;
    return str_ireplace($publicHost, UPSTREAM_HOST, $text);
}

function client_headers(): array
{
    if (function_exists('getallheaders')) {
        return getallheaders();
    }
    $out = [];
    foreach ($_SERVER as $k => $v) {
        if (strpos($k, 'HTTP_') === 0) {
            $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($k, 5)))));
            $out[$name] = $v;
        }
    }
    if (isset($_SERVER['CONTENT_TYPE'])) {
        $out['Content-Type'] = $_SERVER['CONTENT_TYPE'];
    }
    return $out;
}

const REQUEST_STRIP = [
    'host', 'content-length', 'connection', 'accept-encoding', 'expect',
    'transfer-encoding', 'keep-alive', 'proxy-connection', 'te', 'upgrade',
    'forwarded', 'x-forwarded-for', 'x-forwarded-host', 'x-forwarded-proto',
    'x-real-ip',
];

const RESPONSE_STRIP = [
    'transfer-encoding', 'connection', 'keep-alive', 'content-encoding',
    'content-length', 'alt-svc', 'server', 'report-to', 'nel', 'x-powered-by',
];

/* ---------- ساخت هدرهای ارسالی ---------- */
$forward = [];
foreach (client_headers() as $name => $value) {
    $l = strtolower($name);
    if (in_array($l, REQUEST_STRIP, true) || strpos($l, 'cf-') === 0) {
        continue;
    }
    if ($l === 'origin' || $l === 'referer') {
        $value = to_upstream($value);
    }
    $forward[] = "$name: $value";
}
$forward[] = 'Host: ' . UPSTREAM_HOST;
$forward[] = 'X-Forwarded-For: ' . ($_SERVER['REMOTE_ADDR'] ?? '');
$forward[] = 'X-Forwarded-Host: ' . $publicHost;
$forward[] = 'X-Forwarded-Proto: ' . $publicScheme;

$url    = UPSTREAM . ($_SERVER['REQUEST_URI'] ?? '/');
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$body   = in_array($method, ['GET', 'HEAD', 'OPTIONS'], true) ? null : file_get_contents('php://input');

/* ---------- ارسال درخواست (با Retry) ---------- */
$response = false;
$status   = 502;
$headers  = [];

for ($attempt = 1; $attempt <= MAX_ATTEMPTS; $attempt++) {
    $headers = [];
    $ch = curl_init($url);

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER    => true,
        CURLOPT_FOLLOWLOCATION    => false, // ریدایرکت‌ها رو خودِ مرورگر دنبال می‌کنه
        CURLOPT_HEADER            => false,
        CURLOPT_USERAGENT         => $_SERVER['HTTP_USER_AGENT'],
        CURLOPT_HTTPHEADER        => $forward,
        CURLOPT_ENCODING          => '',
        CURLOPT_SSL_VERIFYPEER    => VERIFY_SSL,
        CURLOPT_SSL_VERIFYHOST    => VERIFY_SSL ? 2 : 0,
        CURLOPT_CONNECTTIMEOUT    => 5,
        CURLOPT_TIMEOUT           => 20,
        CURLOPT_TCP_NODELAY       => true,
        CURLOPT_TCP_KEEPALIVE     => 1,
        CURLOPT_HTTP_VERSION      => CURL_HTTP_VERSION_2TLS,
        CURLOPT_DNS_CACHE_TIMEOUT => 120,
        CURLOPT_HEADERFUNCTION    => function ($c, $line) use (&$headers) {
            $len = strlen($line);
            if (stripos($line, 'HTTP/') === 0) {
                $headers = []; // شروع یه پاسخ جدید (مثلاً بعد از 100-continue)
                return $len;
            }
            $p = explode(':', $line, 2);
            if (count($p) === 2) {
                $headers[] = [trim($p[0]), trim($p[1])];
            }
            return $len;
        },
    ]);

    if ($method === 'HEAD') {
        curl_setopt($ch, CURLOPT_NOBODY, true);
    } elseif ($method !== 'GET') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    }
    if ($body !== null && $body !== '') {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }

    $response = curl_exec($ch);

    if ($response !== false) {
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        break;
    }

    error_log('Proxy error (' . curl_errno($ch) . '): ' . curl_error($ch) . " for $url [attempt $attempt]");
    curl_close($ch);
}

if ($response === false) {
    http_response_code(502);
    exit('Bad Gateway.');
}

/* ---------- پاسخ به کلاینت ---------- */
http_response_code($status);

$contentType = '';
foreach ($headers as [$name, $value]) {
    $l = strtolower($name);

    if (in_array($l, RESPONSE_STRIP, true) || strpos($l, 'cf-') === 0) {
        continue;
    }
    if ($l === 'content-type') {
        $contentType = strtolower($value);
    }
    if ($l === 'set-cookie') {
        // Domain کوکی رو حذف می‌کنیم تا روی دامنهٔ عمومی ست بشه
        $value = preg_replace('/;\s*Domain=[^;]*/i', '', $value);
        header("$name: $value", false);
        continue;
    }

    header("$name: " . to_public($value), true);
}

// بازنویسی بدنه فقط برای محتوای صفحه (نه کانفیگ‌های سابسکریپشن)
$rewrite = (bool) preg_match(
    '#^(text/html|application/xhtml|text/css|(application|text)/(x-)?javascript|image/svg\+xml)#',
    $contentType
);
if (!$rewrite && REWRITE_JSON && strpos($contentType, 'json') !== false) {
    $rewrite = true;
}
if ($rewrite) {
    $response = to_public($response);
}

if ($method !== 'HEAD' && !in_array($status, [204, 304], true)) {
    echo $response;
}
