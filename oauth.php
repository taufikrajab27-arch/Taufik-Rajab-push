<?php
declare(strict_types=1);

session_start();

function oauthEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
}

function oauthShowMessage(string $message, bool $isError = true): never
{
    http_response_code($isError ? 400 : 200);
    $safeMessage = oauthEscape($message);
    $status = $isError ? "role=\"alert\"" : "role=\"status\"";
    echo <<<HTML
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="theme-color" content="#344a5f">
  <link rel="icon" type="image/png" sizes="64x64" href="favicon.png?v=1">
  <title>Login sosial | EduStream</title>
  <script src="theme.js?v=1"></script>
  <link rel="stylesheet" href="taufik.css?v=theme-9">
</head>
<body>
  <main class="login-page">
    <section class="login-card auth-result" aria-labelledby="oauth-title">
      <div class="card-mark"><img class="brand-logo-image" src="edustream-logo.png" alt="EduStream"></div>
      <h1 id="oauth-title">Login sosial</h1>
      <p class="intro" {$status}>{$safeMessage}</p>
      <a class="submit-button auth-link-button" href="masuk.html">Kembali ke halaman masuk</a>
      <a class="signup-prompt" href="register.php">Belum punya akun mahasiswa? Daftar di sini</a>
    </section>
  </main>
</body>
</html>
HTML;
    exit;
}

function oauthSetting(string $name): string
{
    $value = $_SERVER[$name] ?? getenv($name);
    if (is_string($value) && trim($value) !== "") {
        return trim($value);
    }

    static $config = null;
    if ($config === null) {
        $configPath = __DIR__ . "/koneksi/hosting-config.php";
        $loadedConfig = is_file($configPath) ? require $configPath : [];
        if (!is_array($loadedConfig)) {
            throw new UnexpectedValueException("Hosting configuration must return an array.");
        }
        $config = $loadedConfig;
    }

    $configuredValue = $config[$name] ?? "";
    return is_string($configuredValue) ? trim($configuredValue) : "";
}

function oauthHttpRequest(string $url, ?array $form = null, array $headers = []): array
{
    $body = $form === null ? null : http_build_query($form, "", "&", PHP_QUERY_RFC3986);
    if (function_exists("curl_init")) {
        $curl = curl_init($url);
        if ($curl === false) {
            throw new RuntimeException("Unable to initialize the OAuth HTTP client.");
        }
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => $headers,
        ];
        if ($body !== null) {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $body;
            $options[CURLOPT_HTTPHEADER][] = "Content-Type: application/x-www-form-urlencoded";
        }
        curl_setopt_array($curl, $options);
        $responseBody = curl_exec($curl);
        $statusCode = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);
        if (!is_string($responseBody) || $statusCode < 200 || $statusCode >= 300) {
            error_log("OAuth provider HTTP request failed with status {$statusCode}: {$curlError}");
            throw new RuntimeException("The identity provider could not complete the request.");
        }
    } else {
        $requestHeaders = $headers;
        if ($body !== null) {
            $requestHeaders[] = "Content-Type: application/x-www-form-urlencoded";
        }
        $context = stream_context_create([
            "http" => [
                "method" => $body === null ? "GET" : "POST",
                "header" => implode("\r\n", $requestHeaders),
                "content" => $body ?? "",
                "timeout" => 20,
                "ignore_errors" => true,
                "follow_location" => 0,
            ],
            "ssl" => [
                "verify_peer" => true,
                "verify_peer_name" => true,
            ],
        ]);
        $responseBody = @file_get_contents($url, false, $context);
        $responseHeaders = $http_response_header ?? [];
        $statusCode = 0;
        foreach ($responseHeaders as $responseHeader) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $responseHeader, $matches) === 1) {
                $statusCode = (int) $matches[1];
            }
        }
        if (!is_string($responseBody) || $statusCode < 200 || $statusCode >= 300) {
            error_log("OAuth provider HTTP request failed with status {$statusCode}.");
            throw new RuntimeException("The identity provider could not complete the request.");
        }
    }

    $decoded = json_decode($responseBody, true);
    if (!is_array($decoded)) {
        throw new RuntimeException("The identity provider returned an invalid response.");
    }
    return $decoded;
}

function oauthBase64UrlDecode(string $value): string
{
    $decoded = base64_decode(strtr($value, "-_", "+/") . str_repeat("=", (4 - strlen($value) % 4) % 4), true);
    if (!is_string($decoded)) {
        throw new RuntimeException("The identity provider returned an invalid token.");
    }
    return $decoded;
}

function oauthBase64UrlEncode(string $value): string
{
    return rtrim(strtr(base64_encode($value), "+/", "-_"), "=");
}

function oauthDerLength(int $length): string
{
    if ($length < 128) {
        return chr($length);
    }
    $encodedLength = "";
    while ($length > 0) {
        $encodedLength = chr($length & 0xff) . $encodedLength;
        $length >>= 8;
    }
    return chr(0x80 | strlen($encodedLength)) . $encodedLength;
}

function oauthDerElement(int $tag, string $value): string
{
    return chr($tag) . oauthDerLength(strlen($value)) . $value;
}

function oauthJwkRsaPublicKey(array $jwk): string
{
    $modulus = oauthBase64UrlDecode((string) ($jwk["n"] ?? ""));
    $exponent = oauthBase64UrlDecode((string) ($jwk["e"] ?? ""));
    $modulus = ltrim($modulus, "\0");
    $exponent = ltrim($exponent, "\0");
    if ($modulus === "" || $exponent === "") {
        throw new RuntimeException("The identity provider returned an invalid signing key.");
    }
    if ((ord($modulus[0]) & 0x80) !== 0) {
        $modulus = "\0" . $modulus;
    }
    if ((ord($exponent[0]) & 0x80) !== 0) {
        $exponent = "\0" . $exponent;
    }

    $rsaPublicKey = oauthDerElement(
        0x30,
        oauthDerElement(0x02, $modulus) . oauthDerElement(0x02, $exponent)
    );
    $algorithmIdentifier = hex2bin("300d06092a864886f70d0101010500");
    if (!is_string($algorithmIdentifier)) {
        throw new RuntimeException("Unable to build the identity provider signing key.");
    }
    $subjectPublicKeyInfo = oauthDerElement(
        0x30,
        $algorithmIdentifier . oauthDerElement(0x03, "\0" . $rsaPublicKey)
    );
    return "-----BEGIN PUBLIC KEY-----\n"
        . chunk_split(base64_encode($subjectPublicKeyInfo), 64, "\n")
        . "-----END PUBLIC KEY-----";
}

function oauthVerifyGoogleIdentityToken(string $identityToken, string $clientId, string $nonce): array
{
    $parts = explode(".", $identityToken);
    if (count($parts) !== 3) {
        throw new RuntimeException("Google returned an invalid identity token.");
    }
    $header = json_decode(oauthBase64UrlDecode($parts[0]), true);
    $claims = json_decode(oauthBase64UrlDecode($parts[1]), true);
    if (!is_array($header) || !is_array($claims) || ($header["alg"] ?? "") !== "RS256") {
        throw new RuntimeException("Google returned an invalid identity token.");
    }

    $keys = oauthHttpRequest("https://www.googleapis.com/oauth2/v3/certs");
    $key = null;
    foreach (($keys["keys"] ?? []) as $candidate) {
        if (is_array($candidate) && ($candidate["kid"] ?? "") === ($header["kid"] ?? null)) {
            $key = $candidate;
            break;
        }
    }
    if ($key === null) {
        throw new RuntimeException("Unable to verify Google's identity token.");
    }
    $publicKey = openssl_pkey_get_public(oauthJwkRsaPublicKey($key));
    if ($publicKey === false) {
        throw new RuntimeException("Unable to verify Google's identity token.");
    }
    $signature = oauthBase64UrlDecode($parts[2]);
    $verified = openssl_verify($parts[0] . "." . $parts[1], $signature, $publicKey, OPENSSL_ALGO_SHA256);
    if ($verified !== 1) {
        throw new RuntimeException("Google's identity token signature is invalid.");
    }

    $issuer = (string) ($claims["iss"] ?? "");
    $audiences = is_array($claims["aud"] ?? null) ? $claims["aud"] : [$claims["aud"] ?? null];
    $issuedAt = (int) ($claims["iat"] ?? 0);
    if (
        !in_array($issuer, ["accounts.google.com", "https://accounts.google.com"], true)
        || !in_array($clientId, $audiences, true)
        || isset($claims["azp"]) && !hash_equals($clientId, (string) $claims["azp"])
        || (int) ($claims["exp"] ?? 0) <= time()
        || $issuedAt < time() - 600
        || $issuedAt > time() + 60
        || !is_string($claims["sub"] ?? null)
        || !hash_equals($nonce, (string) ($claims["nonce"] ?? ""))
    ) {
        throw new RuntimeException("Google's identity token could not be validated.");
    }
    return $claims;
}

function oauthCompleteLogin(string $provider, array $identity, string $flow = "login"): never
{
    $providerUserId = trim((string) ($identity["sub"] ?? ""));
    $email = strtolower(trim((string) ($identity["email"] ?? "")));
    $emailVerified = $identity["email_verified"] ?? false;
    $emailIsVerified = $emailVerified === true
        || $emailVerified === 1
        || $emailVerified === "1"
        || $emailVerified === "true";

    if (
        $providerUserId === ""
        || strlen($providerUserId) > 191
    ) {
        oauthShowMessage("Penyedia login tidak memberikan ID akun yang valid. Gunakan login email atau hubungi administrator.");
    }

    require __DIR__ . "/koneksi/koneksi.php";
    $transactionStarted = false;
    try {
        $conn->begin_transaction();
        $transactionStarted = true;
        $accountStatement = $conn->prepare(
            "SELECT u.id, u.email, u.nim
             FROM oauth_accounts oa
             INNER JOIN users u ON u.id = oa.user_id
             WHERE oa.provider = ? AND oa.provider_user_id = ? AND u.is_guest = 0
             LIMIT 1
             FOR UPDATE"
        );
        $accountStatement->bind_param("ss", $provider, $providerUserId);
        $accountStatement->execute();
        $accountStatement->bind_result($userId, $userEmail, $userNim);
        $accountExists = $accountStatement->fetch();
        $accountStatement->close();

        if (!$accountExists) {
            if (
                !$emailIsVerified
                || !filter_var($email, FILTER_VALIDATE_EMAIL)
                || strlen($email) > 254
            ) {
                $conn->rollback();
                $transactionStarted = false;
                oauthShowMessage("Penyedia login tidak memberikan email terverifikasi yang valid. Gunakan login email atau hubungi administrator.");
            }
            $userStatement = $conn->prepare(
                "SELECT id, email, nim FROM users
                 WHERE LOWER(email) = ? AND is_guest = 0 LIMIT 1 FOR UPDATE"
            );
            $userStatement->bind_param("s", $email);
            $userStatement->execute();
            $userStatement->bind_result($userId, $userEmail, $userNim);
            $userExists = $userStatement->fetch();
            $userStatement->close();
            if (!$userExists) {
                if ($flow !== "register") {
                    $conn->rollback();
                    $transactionStarted = false;
                    oauthShowMessage("Email Google ini belum memiliki akun. Daftar menggunakan Google atau buat akun mahasiswa terlebih dahulu.");
                }

                $displayName = trim((string) ($identity["name"] ?? ""));
                if ($displayName === "") {
                    $displayName = explode("@", $email)[0];
                }
                $displayName = mb_substr($displayName, 0, 100);
                $passwordHash = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
                if (!is_string($passwordHash)) {
                    throw new RuntimeException("Unable to create a password hash for the Google account.");
                }
                $createUserStatement = $conn->prepare(
                    "INSERT INTO users (email, display_name, password_hash) VALUES (?, ?, ?)"
                );
                $createUserStatement->bind_param("sss", $email, $displayName, $passwordHash);
                $createUserStatement->execute();
                $userId = (int) $conn->insert_id;
                $createUserStatement->close();
                $userEmail = $email;
                $userNim = null;
            }

            $linkStatement = $conn->prepare(
                "INSERT INTO oauth_accounts (provider, provider_user_id, user_id, email)
                 VALUES (?, ?, ?, ?)"
            );
            $linkStatement->bind_param("ssis", $provider, $providerUserId, $userId, $email);
            $linkStatement->execute();
            $linkStatement->close();
        }

        $conn->commit();
        $transactionStarted = false;
    } catch (mysqli_sql_exception $exception) {
        if ($transactionStarted) {
            $conn->rollback();
        }
        error_log("OAuth account lookup or linking failed: " . $exception->getMessage());
        oauthShowMessage("Akun tidak dapat disambungkan sekarang. Coba lagi atau gunakan login email.");
    }

    $securityStatement = $conn->prepare(
        "SELECT totp_enabled FROM users WHERE id = ? AND is_guest = 0 LIMIT 1"
    );
    $securityStatement->bind_param("i", $userId);
    $securityStatement->execute();
    $securityStatement->bind_result($totpEnabled);
    $securityStatement->fetch();
    $securityStatement->close();

    if ((int) $totpEnabled === 1) {
        session_regenerate_id(true);
        unset(
            $_SESSION["user_id"],
            $_SESSION["user_email"],
            $_SESSION["user_nim"],
            $_SESSION["is_guest"],
            $_SESSION["guest_room_code"]
        );
        $_SESSION["pending_totp_login"] = [
            "user_id" => (int) $userId,
            "expires_at" => time() + 300,
        ];
        $_SESSION["totp_login_attempts"] = 0;
        $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
        header("Location: login.php?step=authenticator", true, 303);
        exit;
    }

    session_regenerate_id(true);
    unset($_SESSION["is_guest"], $_SESSION["guest_room_code"]);
    $_SESSION["user_id"] = (int) $userId;
    $_SESSION["user_email"] = (string) $userEmail;
    $_SESSION["user_nim"] = $userNim;
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
    header("Location: dashboard.php", true, 303);
    exit;
}

$provider = strtolower(trim((string) ($_GET["provider"] ?? "")));
$supportedProviders = ["google"];
$isCallback = isset($_SESSION["oauth_pending"])
    && (isset($_GET["state"]) || isset($_GET["code"]) || isset($_GET["error"]));

if ($isCallback) {
    if (($_SERVER["REQUEST_METHOD"] ?? "GET") !== "GET") {
        oauthShowMessage("Respons login tidak valid. Silakan coba lagi.");
    }
    $pending = $_SESSION["oauth_pending"];
    unset($_SESSION["oauth_pending"]);
    $callbackProvider = (string) ($pending["provider"] ?? "");
    $providedState = (string) ($_GET["state"] ?? "");
    $authorizationCode = (string) ($_GET["code"] ?? "");
    $providerError = (string) ($_GET["error"] ?? "");
    if (
        !in_array($callbackProvider, $supportedProviders, true)
        || $provider !== "" && $provider !== $callbackProvider
        || !is_string($pending["state"] ?? null)
        || $providedState === ""
        || !hash_equals($pending["state"], $providedState)
        || time() - (int) ($pending["created_at"] ?? 0) > 600
    ) {
        oauthShowMessage("Sesi login tidak valid atau kedaluwarsa. Mulai login lagi.");
    }
    if ($providerError !== "") {
        oauthShowMessage("Login dibatalkan atau ditolak oleh penyedia akun. Kamu dapat mencoba lagi.");
    }
    if ($authorizationCode === "" || strlen($authorizationCode) > 4096) {
        oauthShowMessage("Kode otorisasi tidak valid. Mulai login lagi.");
    }

    try {
        if ($callbackProvider === "google") {
            $clientId = oauthSetting("GOOGLE_CLIENT_ID");
            $clientSecret = oauthSetting("GOOGLE_CLIENT_SECRET");
            $redirectUri = oauthSetting("GOOGLE_REDIRECT_URI");
            $token = oauthHttpRequest("https://oauth2.googleapis.com/token", [
                "client_id" => $clientId,
                "client_secret" => $clientSecret,
                "code" => $authorizationCode,
                "code_verifier" => (string) ($pending["code_verifier"] ?? ""),
                "grant_type" => "authorization_code",
                "redirect_uri" => $redirectUri,
            ]);
            $identityToken = (string) ($token["id_token"] ?? "");
            if ($identityToken === "") {
                throw new RuntimeException("Google did not return an identity token.");
            }
            $identity = oauthVerifyGoogleIdentityToken(
                $identityToken,
                $clientId,
                (string) ($pending["nonce"] ?? "")
            );
        }
        oauthCompleteLogin($callbackProvider, $identity, (string) ($pending["flow"] ?? "login"));
    } catch (mysqli_sql_exception $exception) {
        error_log("OAuth database connection failed: " . $exception->getMessage());
        oauthShowMessage("Layanan login sedang tidak tersedia. Coba lagi nanti.");
    } catch (RuntimeException | JsonException $exception) {
        error_log("OAuth login failed for {$callbackProvider}: " . $exception->getMessage());
        oauthShowMessage("Login dengan " . ucfirst($callbackProvider) . " belum berhasil. Periksa konfigurasi dan coba lagi.");
    }
}

if (!in_array($provider, $supportedProviders, true)) {
    oauthShowMessage("Login saat ini hanya mendukung Google.");
}
if (($_SERVER["REQUEST_METHOD"] ?? "GET") !== "GET") {
    header("Allow: GET");
    oauthShowMessage("Metode permintaan tidak didukung.");
}

$redirectUri = oauthSetting("GOOGLE_REDIRECT_URI");
$clientId = oauthSetting("GOOGLE_CLIENT_ID");
$requiredSettings = [$clientId, oauthSetting("GOOGLE_CLIENT_SECRET"), $redirectUri];
if (in_array("", $requiredSettings, true) || !filter_var($redirectUri, FILTER_VALIDATE_URL)) {
    oauthShowMessage("Login Google belum dikonfigurasi. Administrator perlu mengatur Google Client ID, Client Secret, dan URL callback di konfigurasi Apache.");
}

$state = oauthBase64UrlEncode(random_bytes(32));
$nonce = oauthBase64UrlEncode(random_bytes(32));
$authorizationParameters = [
    "client_id" => $clientId,
    "redirect_uri" => $redirectUri,
    "response_type" => "code",
    "scope" => "openid email profile",
    "state" => $state,
    "nonce" => $nonce,
];
$pending = [
    "provider" => $provider,
    "flow" => ($_GET["flow"] ?? "") === "register" ? "register" : "login",
    "state" => $state,
    "nonce" => $nonce,
    "created_at" => time(),
];

$verifier = oauthBase64UrlEncode(random_bytes(48));
$pending["code_verifier"] = $verifier;
$authorizationParameters["access_type"] = "online";
$authorizationParameters["prompt"] = "select_account";
$authorizationParameters["code_challenge"] = oauthBase64UrlEncode(hash("sha256", $verifier, true));
$authorizationParameters["code_challenge_method"] = "S256";
$authorizationUrl = "https://accounts.google.com/o/oauth2/v2/auth?";

$_SESSION["oauth_pending"] = $pending;
header("Location: " . $authorizationUrl . http_build_query($authorizationParameters, "", "&", PHP_QUERY_RFC3986), true, 302);
exit;
