<?php
declare(strict_types=1);

function totpBase32Encode(string $value): string
{
    $alphabet = "ABCDEFGHIJKLMNOPQRSTUVWXYZ234567";
    $bits = "";
    foreach (str_split($value) as $character) {
        $bits .= str_pad(decbin(ord($character)), 8, "0", STR_PAD_LEFT);
    }

    $encoded = "";
    foreach (str_split($bits, 5) as $chunk) {
        if (strlen($chunk) === 5) {
            $encoded .= $alphabet[bindec($chunk)];
        }
    }
    return $encoded;
}

function totpBase32Decode(string $value): string
{
    $alphabet = "ABCDEFGHIJKLMNOPQRSTUVWXYZ234567";
    $bits = "";
    foreach (str_split(strtoupper(rtrim($value, "="))) as $character) {
        $position = strpos($alphabet, $character);
        if ($position === false) {
            throw new UnexpectedValueException("Secret authenticator tidak valid.");
        }
        $bits .= str_pad(decbin($position), 5, "0", STR_PAD_LEFT);
    }

    $decoded = "";
    foreach (str_split($bits, 8) as $chunk) {
        if (strlen($chunk) === 8) {
            $decoded .= chr(bindec($chunk));
        }
    }
    return $decoded;
}

function totpGenerateSecret(): string
{
    return totpBase32Encode(random_bytes(20));
}

function totpCodeForCounter(string $secret, int $counter): string
{
    $key = totpBase32Decode($secret);
    $message = pack("N2", intdiv($counter, 4294967296), $counter % 4294967296);
    $hash = hash_hmac("sha1", $message, $key, true);
    $offset = ord($hash[strlen($hash) - 1]) & 0x0f;
    $binary = unpack("N", substr($hash, $offset, 4))[1] & 0x7fffffff;
    return str_pad((string) ($binary % 1000000), 6, "0", STR_PAD_LEFT);
}

function totpMatchingCounter(string $secret, string $code, ?int $lastCounter = null): ?int
{
    $normalizedCode = preg_replace('/\s+/', "", $code);
    if (!is_string($normalizedCode) || preg_match('/^\d{6}$/', $normalizedCode) !== 1) {
        return null;
    }

    $currentCounter = intdiv(time(), 30);
    foreach ([$currentCounter - 1, $currentCounter, $currentCounter + 1] as $counter) {
        if (
            $counter >= 0
            && ($lastCounter === null || $counter > $lastCounter)
            && hash_equals(totpCodeForCounter($secret, $counter), $normalizedCode)
        ) {
            return $counter;
        }
    }
    return null;
}

function totpEncryptionKey(): string
{
    $configuredKey = getenv("TOTP_ENCRYPTION_KEY");
    if (!is_string($configuredKey) || preg_match('/^[a-f0-9]{64}$/i', $configuredKey) !== 1) {
        throw new RuntimeException("TOTP_ENCRYPTION_KEY harus diatur sebagai 64 karakter hex.");
    }
    $key = hex2bin($configuredKey);
    if (!is_string($key) || strlen($key) !== 32) {
        throw new RuntimeException("TOTP_ENCRYPTION_KEY harus diatur sebagai 64 karakter hex.");
    }
    return $key;
}

function totpEncryptSecret(string $secret): string
{
    $iv = random_bytes(12);
    $tag = "";
    $ciphertext = openssl_encrypt(
        $secret,
        "aes-256-gcm",
        totpEncryptionKey(),
        OPENSSL_RAW_DATA,
        $iv,
        $tag
    );
    if (!is_string($ciphertext)) {
        throw new RuntimeException("Secret authenticator tidak dapat dienkripsi.");
    }
    return base64_encode($iv . $tag . $ciphertext);
}

function totpDecryptSecret(string $encryptedSecret): string
{
    $payload = base64_decode($encryptedSecret, true);
    if (!is_string($payload) || strlen($payload) < 29) {
        throw new UnexpectedValueException("Secret authenticator tersimpan tidak valid.");
    }
    $secret = openssl_decrypt(
        substr($payload, 28),
        "aes-256-gcm",
        totpEncryptionKey(),
        OPENSSL_RAW_DATA,
        substr($payload, 0, 12),
        substr($payload, 12, 16)
    );
    if (!is_string($secret)) {
        throw new RuntimeException("Secret authenticator tidak dapat didekripsi.");
    }
    return $secret;
}
