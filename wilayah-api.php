<?php
declare(strict_types=1);

header("Content-Type: application/json; charset=utf-8");
header("Cache-Control: public, max-age=86400");

$type = (string) ($_GET["type"] ?? "");
$code = (string) ($_GET["code"] ?? "");

if ($type === "provinces") {
    $url = "https://wilayah.id/api/provinces.json";
} elseif ($type === "regencies" && preg_match('/^\d{2}$/', $code) === 1) {
    $url = "https://wilayah.id/api/regencies/" . rawurlencode($code) . ".json";
} elseif ($type === "districts" && preg_match('/^\d{2}\.\d{2}$/', $code) === 1) {
    $url = "https://wilayah.id/api/districts/" . rawurlencode($code) . ".json";
} elseif ($type === "villages" && preg_match('/^\d{2}\.\d{2}\.\d{2}$/', $code) === 1) {
    $url = "https://wilayah.id/api/villages/" . rawurlencode($code) . ".json";
} else {
    http_response_code(400);
    echo json_encode(["error" => "Permintaan wilayah tidak valid."], JSON_UNESCAPED_UNICODE);
    exit;
}

$response = false;
$statusCode = 0;

if (function_exists("curl_init")) {
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => ["Accept: application/json"],
    ]);

    $curlResponse = curl_exec($curl);
    $statusCode = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if (is_string($curlResponse)) {
        $response = $curlResponse;
    } else {
        error_log("Wilayah API cURL request failed: " . curl_error($curl));
    }
    curl_close($curl);
} elseif (filter_var(ini_get("allow_url_fopen"), FILTER_VALIDATE_BOOL)) {
    $context = stream_context_create([
        "http" => [
            "method" => "GET",
            "header" => "Accept: application/json\r\n",
            "timeout" => 15,
            "ignore_errors" => true,
        ],
        "ssl" => [
            "verify_peer" => true,
            "verify_peer_name" => true,
        ],
    ]);

    $httpResponseHeaders = [];
    set_error_handler(
        static function (int $severity, string $message): never {
            throw new ErrorException($message, 0, $severity);
        },
        E_WARNING
    );
    try {
        $streamResponse = file_get_contents($url, false, $context);
        $httpResponseHeaders = $http_response_header ?? [];
        if (is_string($streamResponse)) {
            $response = $streamResponse;
        }
    } catch (ErrorException $exception) {
        error_log("Wilayah API stream request failed: " . $exception->getMessage());
    } finally {
        restore_error_handler();
    }

    foreach ($httpResponseHeaders as $responseHeader) {
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $responseHeader, $matches) === 1) {
            $statusCode = (int) $matches[1];
        }
    }
} else {
    error_log("Wilayah API unavailable: cURL is disabled and allow_url_fopen is off.");
}

$payload = is_string($response) ? json_decode($response, true) : null;
if ($statusCode < 200 || $statusCode >= 300 || !is_array($payload["data"] ?? null)) {
    error_log("Wilayah API returned an invalid response (HTTP {$statusCode}).");
    http_response_code(502);
    echo json_encode(["error" => "Layanan data wilayah sedang tidak tersedia."], JSON_UNESCAPED_UNICODE);
    exit;
}

echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);