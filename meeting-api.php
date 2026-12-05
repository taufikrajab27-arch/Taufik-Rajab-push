<?php
declare(strict_types=1);

session_start();
header("Content-Type: application/json; charset=utf-8");
header("Cache-Control: no-store");

function meetingApiRespond(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    header("Content-Type: application/json; charset=utf-8");
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (!isset($_SESSION["user_id"], $_SESSION["user_email"])) {
    meetingApiRespond(["error" => "Sesi login berakhir. Silakan masuk kembali."], 401);
}
if (($_SERVER["REQUEST_METHOD"] ?? "GET") !== "POST") {
    header("Allow: POST");
    meetingApiRespond(["error" => "Metode permintaan tidak didukung."], 405);
}

$contentType = strtolower((string) ($_SERVER["CONTENT_TYPE"] ?? ""));
$isJsonRequest = str_starts_with($contentType, "application/json");
$csrfToken = (string) ($_SERVER["HTTP_X_CSRF_TOKEN"] ?? $_POST["csrf_token"] ?? "");
if (
    $csrfToken === ""
    || !isset($_SESSION["csrf_token"])
    || !hash_equals((string) $_SESSION["csrf_token"], $csrfToken)
) {
    meetingApiRespond(["error" => "Permintaan tidak valid. Muat ulang halaman lalu coba lagi."], 403);
}

$request = $_POST;
if ($isJsonRequest) {
    $rawBody = file_get_contents("php://input");
    if (!is_string($rawBody) || strlen($rawBody) > 35000) {
        meetingApiRespond(["error" => "Data permintaan terlalu besar."], 413);
    }
    $request = json_decode($rawBody, true);
    if (!is_array($request)) {
        meetingApiRespond(["error" => "Format permintaan tidak valid."], 400);
    }
}

$action = (string) ($request["action"] ?? "");
$userId = (int) $_SESSION["user_id"];
require __DIR__ . "/koneksi/koneksi.php";

$transactionStarted = false;
try {
    if (in_array(
        $action,
        ["complete_profile", "delete_avatar", "profile_avatar", "profile", "settings"],
        true
    )) {
        goto account_actions;
    }

    if ($action === "create") {
        $title = trim((string) ($request["title"] ?? ""));
        if (mb_strlen($title) > 120) {
            meetingApiRespond(["error" => "Nama meeting maksimal 120 karakter."], 422);
        }
        if ($title === "") {
            $title = "Meeting baru";
        }

        $roomCode = strtoupper(bin2hex(random_bytes(5)));
        $conn->begin_transaction();
        $transactionStarted = true;
        $meetingStatement = $conn->prepare(
            "INSERT INTO meetings (room_code, host_user_id, title) VALUES (?, ?, ?)"
        );
        $meetingStatement->bind_param("sis", $roomCode, $userId, $title);
        $meetingStatement->execute();
        $meetingId = (int) $conn->insert_id;
        $meetingStatement->close();

        $participantStatement = $conn->prepare(
            "INSERT INTO meeting_participants (meeting_id, user_id) VALUES (?, ?)"
        );
        $participantStatement->bind_param("ii", $meetingId, $userId);
        $participantStatement->execute();
        $participantStatement->close();
        $conn->commit();
        $transactionStarted = false;

        meetingApiRespond([
            "ok" => true,
            "room_code" => $roomCode,
            "redirect" => "meeting-setup.php?code=" . rawurlencode($roomCode),
        ], $isJsonRequest ? 201 : 303);
    }

    if ($action === "join") {
        $roomCode = strtoupper(trim((string) ($request["room_code"] ?? "")));
        if (preg_match('/^[A-F0-9]{10}$/', $roomCode) !== 1) {
            meetingApiRespond(["error" => "Masukkan kode meeting 10 karakter yang valid."], 422);
        }

        $meetingStatement = $conn->prepare(
            "SELECT id, status FROM meetings WHERE room_code = ? LIMIT 1"
        );
        $meetingStatement->bind_param("s", $roomCode);
        $meetingStatement->execute();
        $meetingStatement->bind_result($meetingId, $meetingStatus);
        $found = $meetingStatement->fetch();
        $meetingStatement->close();
        if (!$found) {
            meetingApiRespond(["error" => "Kode meeting tidak ditemukan."], 404);
        }
        if ($meetingStatus !== "active") {
            meetingApiRespond(["error" => "Meeting ini sudah berakhir."], 410);
        }

        $meetingId = (int) $meetingId;
        $membershipStatement = $conn->prepare(
            "SELECT left_at FROM meeting_participants WHERE meeting_id = ? AND user_id = ? LIMIT 1"
        );
        $membershipStatement->bind_param("ii", $meetingId, $userId);
        $membershipStatement->execute();
        $membershipStatement->bind_result($leftAt);
        $wasMember = $membershipStatement->fetch();
        $wasAway = $wasMember && $leftAt !== null;
        $membershipStatement->close();

        $joinStatement = $conn->prepare(
            "INSERT INTO meeting_participants (meeting_id, user_id)
             VALUES (?, ?)
             ON DUPLICATE KEY UPDATE
               joined_at = IF(left_at IS NOT NULL, CURRENT_TIMESTAMP, joined_at),
               last_seen_at = CURRENT_TIMESTAMP,
               left_at = NULL"
        );
        $joinStatement->bind_param("ii", $meetingId, $userId);
        $joinStatement->execute();
        $joinStatement->close();

        meetingApiRespond([
            "ok" => true,
            "room_code" => $roomCode,
            "redirect" => "meeting-setup.php?code=" . rawurlencode($roomCode),
            "rejoined" => $wasMember && $wasAway,
        ], $isJsonRequest ? 200 : 303);
    }

    $roomCode = strtoupper(trim((string) ($request["room_code"] ?? "")));
    if (preg_match('/^[A-F0-9]{10}$/', $roomCode) !== 1) {
        meetingApiRespond(["error" => "Kode meeting tidak valid."], 422);
    }

    $meetingStatement = $conn->prepare(
        "SELECT id, host_user_id, status FROM meetings WHERE room_code = ? LIMIT 1"
    );
    $meetingStatement->bind_param("s", $roomCode);
    $meetingStatement->execute();
    $meetingStatement->bind_result($meetingId, $hostUserId, $meetingStatus);
    $found = $meetingStatement->fetch();
    $meetingStatement->close();
    if (!$found) {
        meetingApiRespond(["error" => "Meeting tidak ditemukan."], 404);
    }
    $meetingId = (int) $meetingId;
    $hostUserId = (int) $hostUserId;

    if ($action === "leave") {
        $membershipStatement = $conn->prepare(
            "UPDATE meeting_participants SET left_at = CURRENT_TIMESTAMP
             WHERE meeting_id = ? AND user_id = ? AND left_at IS NULL"
        );

        if (!empty($request["end_meeting"])) {
            if ($hostUserId !== $userId) {
                meetingApiRespond(["error" => "Hanya host yang dapat mengakhiri meeting."], 403);
            }
            $conn->begin_transaction();
            $transactionStarted = true;
            $endStatement = $conn->prepare(
                "UPDATE meetings SET status = 'ended', ended_at = CURRENT_TIMESTAMP
                 WHERE id = ? AND status = 'active'"
            );
            $endStatement->bind_param("i", $meetingId);
            $endStatement->execute();
            $endStatement->close();
            $participantsStatement = $conn->prepare(
                "UPDATE meeting_participants SET left_at = COALESCE(left_at, CURRENT_TIMESTAMP)
                 WHERE meeting_id = ?"
            );
            $participantsStatement->bind_param("i", $meetingId);
            $participantsStatement->execute();
            $participantsStatement->close();
            $conn->commit();
            $transactionStarted = false;
        } else {
            $membershipStatement->bind_param("ii", $meetingId, $userId);
            $membershipStatement->execute();
            $membershipStatement->close();
        }
        meetingApiRespond(["ok" => true, "redirect" => "dashboard.php"]);
    }

    if ($meetingStatus !== "active") {
        meetingApiRespond(["error" => "Meeting ini sudah berakhir.", "ended" => true], 410);
    }

    $membershipStatement = $conn->prepare(
        "SELECT 1 FROM meeting_participants
         WHERE meeting_id = ? AND user_id = ? AND left_at IS NULL LIMIT 1"
    );
    $membershipStatement->bind_param("ii", $meetingId, $userId);
    $membershipStatement->execute();
    $membershipStatement->store_result();
    $isParticipant = $membershipStatement->num_rows === 1;
    $membershipStatement->close();
    if (!$isParticipant) {
        meetingApiRespond(["error" => "Gabung ke meeting terlebih dahulu."], 403);
    }

    if ($action === "sync") {
        $heartbeatStatement = $conn->prepare(
            "UPDATE meeting_participants SET last_seen_at = CURRENT_TIMESTAMP
             WHERE meeting_id = ? AND user_id = ?"
        );
        $heartbeatStatement->bind_param("ii", $meetingId, $userId);
        $heartbeatStatement->execute();
        $heartbeatStatement->close();

        $participantsStatement = $conn->prepare(
            "SELECT p.user_id,
                    COALESCE(NULLIF(u.display_name, ''), NULLIF(m.full_name, ''), SUBSTRING_INDEX(u.email, '@', 1)) AS display_name,
                    u.avatar_path
             FROM meeting_participants p
             INNER JOIN users u ON u.id = p.user_id
             LEFT JOIN mahasiswa m ON m.nim = u.nim
             WHERE p.meeting_id = ? AND p.user_id <> ? AND p.left_at IS NULL
               AND p.last_seen_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 45 SECOND)
             ORDER BY p.joined_at ASC"
        );
        $participantsStatement->bind_param("ii", $meetingId, $userId);
        $participantsStatement->execute();
        $participantResult = $participantsStatement->get_result();
        $participants = [];
        while ($participant = $participantResult->fetch_assoc()) {
            $participants[] = [
                "user_id" => (int) $participant["user_id"],
                "name" => (string) $participant["display_name"],
                "avatar_path" => (string) ($participant["avatar_path"] ?? ""),
            ];
        }
        $participantsStatement->close();

        $afterId = max(0, (int) ($request["after_id"] ?? 0));
        $signalStatement = $conn->prepare(
            "SELECT id, sender_user_id, signal_type, payload
             FROM meeting_signals
             WHERE meeting_id = ? AND recipient_user_id = ? AND id > ?
               AND created_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 10 MINUTE)
             ORDER BY id ASC LIMIT 100"
        );
        $signalStatement->bind_param("iii", $meetingId, $userId, $afterId);
        $signalStatement->execute();
        $signalResult = $signalStatement->get_result();
        $signals = [];
        while ($signal = $signalResult->fetch_assoc()) {
            $payload = json_decode((string) $signal["payload"], true);
            if (!is_array($payload)) {
                error_log("Invalid meeting signal payload for signal " . (int) $signal["id"]);
                continue;
            }
            $signals[] = [
                "id" => (int) $signal["id"],
                "sender_id" => (int) $signal["sender_user_id"],
                "type" => (string) $signal["signal_type"],
                "payload" => $payload,
            ];
        }
        $signalStatement->close();

        meetingApiRespond([
            "ok" => true,
            "participants" => $participants,
            "signals" => $signals,
            "after_id" => $signals === [] ? $afterId : $signals[array_key_last($signals)]["id"],
        ]);
    }

    if ($action === "signal") {
        $recipientId = (int) ($request["recipient_id"] ?? 0);
        $signalType = (string) ($request["signal_type"] ?? "");
        $signalPayload = $request["payload"] ?? null;
        if (
            $recipientId < 1
            || $recipientId === $userId
            || !in_array($signalType, ["offer", "answer"], true)
            || !is_array($signalPayload)
            || !is_string($signalPayload["sdp"] ?? null)
            || strlen($signalPayload["sdp"]) > 30000
            || ($signalPayload["type"] ?? "") !== $signalType
        ) {
            meetingApiRespond(["error" => "Data koneksi meeting tidak valid."], 422);
        }

        $recipientStatement = $conn->prepare(
            "SELECT 1 FROM meeting_participants
             WHERE meeting_id = ? AND user_id = ? AND left_at IS NULL
               AND last_seen_at >= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 45 SECOND)
             LIMIT 1"
        );
        $recipientStatement->bind_param("ii", $meetingId, $recipientId);
        $recipientStatement->execute();
        $recipientStatement->store_result();
        $recipientIsActive = $recipientStatement->num_rows === 1;
        $recipientStatement->close();
        if (!$recipientIsActive) {
            meetingApiRespond(["error" => "Peserta tujuan tidak lagi berada di meeting."], 409);
        }

        $encodedPayload = json_encode($signalPayload, JSON_UNESCAPED_SLASHES);
        if (!is_string($encodedPayload)) {
            meetingApiRespond(["error" => "Data koneksi tidak dapat diproses."], 422);
        }
        $signalStatement = $conn->prepare(
            "INSERT INTO meeting_signals
                (meeting_id, sender_user_id, recipient_user_id, signal_type, payload)
             VALUES (?, ?, ?, ?, ?)"
        );
        $signalStatement->bind_param(
            "iiiss",
            $meetingId,
            $userId,
            $recipientId,
            $signalType,
            $encodedPayload
        );
        $signalStatement->execute();
        $signalStatement->close();
        meetingApiRespond(["ok" => true]);
    }

    account_actions:
    if ($action === "complete_profile") {
        try {
            $conn->query("ALTER TABLE mahasiswa ADD COLUMN IF NOT EXISTS semester_started_at DATE DEFAULT NULL");
        } catch (mysqli_sql_exception) {}
        $nim = trim((string) ($request["nim"] ?? ""));
        $studyProgram = trim((string) ($request["study_program"] ?? ""));
        $semester = (int) ($request["semester"] ?? 0);
        $provinceName = trim((string) ($request["province_name"] ?? ""));
        $regencyName = trim((string) ($request["regency_name"] ?? ""));
        $districtName = trim((string) ($request["district_name"] ?? ""));
        $villageName = trim((string) ($request["village_name"] ?? ""));

        $profileStatement = $conn->prepare(
            "SELECT u.nim, u.email, u.display_name, u.province_name, u.regency_name, u.district_name, u.village_name,
                    m.full_name, m.study_program, m.semester
             FROM users u
             LEFT JOIN mahasiswa m ON m.nim = u.nim
             WHERE u.id = ? LIMIT 1"
        );
        $profileStatement->bind_param("i", $userId);
        $profileStatement->execute();
        $profileResult = $profileStatement->get_result();
        $currentProfile = $profileResult->fetch_assoc() ?: [];
        $profileStatement->close();

        $nim = $nim !== "" ? strtoupper($nim) : (string) ($currentProfile["nim"] ?? "");
        if ($nim !== "" && preg_match('/^[A-Z0-9.-]{5,20}$/', $nim) !== 1) {
            meetingApiRespond(["error" => "Format NIM tidak valid."], 422);
        }
        if ($nim !== "") {
            $ownerStatement = $conn->prepare(
                "SELECT id FROM users WHERE nim = ? AND id <> ? LIMIT 1"
            );
            $ownerStatement->bind_param("si", $nim, $userId);
            $ownerStatement->execute();
            $ownerResult = $ownerStatement->get_result();
            $nimOwner = $ownerResult->fetch_assoc();
            $ownerStatement->close();
            if ($nimOwner) {
                meetingApiRespond(["error" => "NIM tersebut sudah terdaftar pada akun lain. Gunakan NIM milikmu sendiri."], 409);
            }
        }
        $studyProgram = $studyProgram !== "" ? $studyProgram : (string) ($currentProfile["study_program"] ?? "");
        if ($semester === 0) $semester = (int) ($currentProfile["semester"] ?? 0);
        if ($semester < 1 || $semester > 8) {
            meetingApiRespond(["error" => "Pilih semester dari 1 sampai 8."], 422);
        }

        $provinceName = $provinceName !== "" ? $provinceName : (string) ($currentProfile["province_name"] ?? "");
        $regencyName = $regencyName !== "" ? $regencyName : (string) ($currentProfile["regency_name"] ?? "");
        $districtName = $districtName !== "" ? $districtName : (string) ($currentProfile["district_name"] ?? "");
        $villageName = $villageName !== "" ? $villageName : (string) ($currentProfile["village_name"] ?? "");
        $fullName = trim((string) (
            $currentProfile["display_name"]
            ?? $currentProfile["full_name"]
            ?? explode("@", (string) ($currentProfile["email"] ?? ""))[0]
        ));
        $semesterStartedAt = date("Y-m-d");

        if ($nim !== "") {
            $studentStatement = $conn->prepare(
                "INSERT INTO mahasiswa (nim, full_name, study_program, semester, semester_started_at)
                 VALUES (?, ?, ?, ?, COALESCE(?, CURRENT_DATE))
                 ON DUPLICATE KEY UPDATE
                   full_name = VALUES(full_name),
                   study_program = VALUES(study_program),
                   semester = VALUES(semester),
                   semester_started_at = COALESCE(semester_started_at, CURRENT_DATE)"
            );
            $studentStatement->bind_param("sssis", $nim, $fullName, $studyProgram, $semester, $semesterStartedAt);
            $studentStatement->execute();
            $studentStatement->close();
        }

        $updateStatement = $conn->prepare(
            "UPDATE users SET nim = ?, province_name = ?, regency_name = ?, district_name = ?, village_name = ? WHERE id = ?"
        );
        $updateStatement->bind_param(
            "sssssi",
            $nim,
            $provinceName,
            $regencyName,
            $districtName,
            $villageName,
            $userId
        );
        $updateStatement->execute();
        $updateStatement->close();
        meetingApiRespond(["ok" => true, "message" => "Kelengkapan profil berhasil disimpan."]);
    }

    if ($action === "delete_avatar") {
        $oldPathStatement = $conn->prepare("SELECT avatar_path FROM users WHERE id = ? LIMIT 1");
        $oldPathStatement->bind_param("i", $userId);
        $oldPathStatement->execute();
        $oldPathResult = $oldPathStatement->get_result();
        $oldAvatar = $oldPathResult->fetch_assoc();
        $oldPathStatement->close();

        if (!empty($oldAvatar["avatar_path"])) {
            $oldFile = __DIR__ . "/" . (string) $oldAvatar["avatar_path"];
            if (str_starts_with((string) $oldAvatar["avatar_path"], "avatars/") && is_file($oldFile)) {
                @unlink($oldFile);
            }
        }

        $clearAvatarStatement = $conn->prepare("UPDATE users SET avatar_path = NULL WHERE id = ?");
        $clearAvatarStatement->bind_param("i", $userId);
        $clearAvatarStatement->execute();
        $clearAvatarStatement->close();
        meetingApiRespond(["ok" => true, "message" => "Foto profil berhasil dihapus.", "avatar_path" => null]);
    }

    if ($action === "profile_avatar") {
        if (!isset($_FILES["avatar"]) || !is_uploaded_file((string) $_FILES["avatar"]["tmp_name"])) {
            meetingApiRespond(["error" => "Pilih foto profil terlebih dahulu."], 422);
        }

        $file = $_FILES["avatar"];
        if ((int) $file["error"] !== UPLOAD_ERR_OK) {
            meetingApiRespond(["error" => "Foto profil gagal diunggah."], 422);
        }
        if ((int) $file["size"] > 2 * 1024 * 1024) {
            meetingApiRespond(["error" => "Ukuran foto maksimal 2 MB."], 422);
        }

        $fileInfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $fileInfo->file((string) $file["tmp_name"]);
        $extensionByMime = ["image/jpeg" => "jpg", "image/png" => "png", "image/webp" => "webp"];
        $extension = $extensionByMime[$mimeType] ?? null;
        if ($extension === null) {
            meetingApiRespond(["error" => "Foto harus berformat JPG, PNG, atau WebP."], 422);
        }

        $uploadDirectory = __DIR__ . "/avatars";
        if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true)) {
            meetingApiRespond(["error" => "Folder foto profil tidak dapat dibuat."], 500);
        }
        $avatarPath = "avatars/user-" . $userId . "-" . bin2hex(random_bytes(8)) . "." . $extension;
        if (!move_uploaded_file((string) $file["tmp_name"], __DIR__ . "/" . $avatarPath)) {
            meetingApiRespond(["error" => "Foto profil tidak dapat disimpan."], 500);
        }

        $oldPathStatement = $conn->prepare("SELECT avatar_path FROM users WHERE id = ? LIMIT 1");
        $oldPathStatement->bind_param("i", $userId);
        $oldPathStatement->execute();
        $oldPathResult = $oldPathStatement->get_result();
        $oldAvatar = $oldPathResult->fetch_assoc();
        $oldPathStatement->close();
        if (!empty($oldAvatar["avatar_path"])) {
            $oldFile = __DIR__ . "/" . (string) $oldAvatar["avatar_path"];
            if (str_starts_with((string) $oldAvatar["avatar_path"], "avatars/") && is_file($oldFile)) {
                @unlink($oldFile);
            }
        }

        $avatarStatement = $conn->prepare("UPDATE users SET avatar_path = ? WHERE id = ?");
        $avatarStatement->bind_param("si", $avatarPath, $userId);
        $avatarStatement->execute();
        $avatarStatement->close();
        meetingApiRespond(["ok" => true, "message" => "Foto profil berhasil diperbarui.", "avatar_path" => $avatarPath]);
    }

    if ($action === "profile") {
        try {
            $conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS display_name VARCHAR(100) DEFAULT NULL");
        } catch (mysqli_sql_exception) {}
        try {
            $conn->query("ALTER TABLE users ADD COLUMN IF NOT EXISTS avatar_path VARCHAR(255) DEFAULT NULL");
        } catch (mysqli_sql_exception) {}

        $displayName = trim((string) ($request["display_name"] ?? ""));
        if (mb_strlen($displayName) < 2 || mb_strlen($displayName) > 100) {
            meetingApiRespond(["error" => "Nama pengguna harus 2 sampai 100 karakter."], 422);
        }
        $semester = (int) ($request["semester"] ?? 0);
        $semesterStartedAt = trim((string) ($request["semester_started_at"] ?? ""));
        if ($semester >= 1 && $semester <= 8) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $semesterStartedAt) !== 1) {
                meetingApiRespond(["error" => "Tanggal mulai semester tidak valid."], 422);
            }
            $profileNimStatement = $conn->prepare(
                "SELECT nim FROM users WHERE id = ? LIMIT 1"
            );
            $profileNimStatement->bind_param("i", $userId);
            $profileNimStatement->execute();
            $profileNimResult = $profileNimStatement->get_result();
            $profileNimRow = $profileNimResult->fetch_assoc();
            $profileNimStatement->close();
            $profileNim = (string) ($profileNimRow["nim"] ?? "");
            if ($profileNim !== "") {
                try {
                    $conn->query("ALTER TABLE mahasiswa ADD COLUMN IF NOT EXISTS semester_started_at DATE DEFAULT NULL");
                } catch (mysqli_sql_exception) {}
                $semesterStatement = $conn->prepare(
                    "UPDATE mahasiswa SET semester = ?, semester_started_at = ? WHERE nim = ?"
                );
                $semesterStatement->bind_param("iss", $semester, $semesterStartedAt, $profileNim);
                $semesterStatement->execute();
                $semesterStatement->close();
            }
        }

        $avatarPath = null;
        if (isset($_FILES["avatar"]) && is_uploaded_file((string) $_FILES["avatar"]["tmp_name"])) {
            $file = $_FILES["avatar"];
            if ((int) $file["error"] !== UPLOAD_ERR_OK) {
                meetingApiRespond(["error" => "Foto profil gagal diunggah."], 422);
            }
            if ((int) $file["size"] > 2 * 1024 * 1024) {
                meetingApiRespond(["error" => "Ukuran foto maksimal 2 MB."], 422);
            }
            $fileInfo = new finfo(FILEINFO_MIME_TYPE);
            $mimeType = $fileInfo->file((string) $file["tmp_name"]);
            $extensionByMime = [
                "image/jpeg" => "jpg",
                "image/png" => "png",
                "image/webp" => "webp",
            ];
            $extension = $extensionByMime[$mimeType] ?? null;
            if ($extension === null) {
                meetingApiRespond(["error" => "Foto harus berformat JPG, PNG, atau WebP."], 422);
            }

            $uploadDirectory = __DIR__ . "/avatars";
            if (!is_dir($uploadDirectory) && !mkdir($uploadDirectory, 0755, true)) {
                meetingApiRespond(["error" => "Folder foto profil tidak dapat dibuat."], 500);
            }
            $avatarPath = "avatars/user-" . $userId . "-" . bin2hex(random_bytes(8)) . "." . $extension;
            if (!move_uploaded_file((string) $file["tmp_name"], __DIR__ . "/" . $avatarPath)) {
                meetingApiRespond(["error" => "Foto profil tidak dapat disimpan."], 500);
            }

            $oldPathStatement = $conn->prepare("SELECT avatar_path FROM users WHERE id = ? LIMIT 1");
            $oldPathStatement->bind_param("i", $userId);
            $oldPathStatement->execute();
            $oldPathResult = $oldPathStatement->get_result();
            $oldAvatar = $oldPathResult->fetch_assoc();
            $oldPathStatement->close();
            if (!empty($oldAvatar["avatar_path"])) {
                $oldFile = __DIR__ . "/" . (string) $oldAvatar["avatar_path"];
                if (str_starts_with((string) $oldAvatar["avatar_path"], "avatars/") && is_file($oldFile)) {
                    @unlink($oldFile);
                }
            }
        }

        if ($avatarPath === null) {
            $profileStatement = $conn->prepare(
                "UPDATE users SET display_name = ? WHERE id = ?"
            );
            $profileStatement->bind_param("si", $displayName, $userId);
        } else {
            $profileStatement = $conn->prepare(
                "UPDATE users SET display_name = ?, avatar_path = ? WHERE id = ?"
            );
            $profileStatement->bind_param("ssi", $displayName, $avatarPath, $userId);
        }
        $profileStatement->execute();
        $profileStatement->close();
        $_SESSION["user_display_name"] = $displayName;

        meetingApiRespond([
            "ok" => true,
            "message" => "Profil berhasil diperbarui.",
            "display_name" => $displayName,
            "avatar_path" => $avatarPath,
        ]);
    }

    if ($action === "settings") {
        $preferenceFields = [
            "email_notifications",
            "default_camera_enabled",
            "default_mic_muted",
        ];
        $preferenceValues = [];
        foreach ($preferenceFields as $field) {
            $value = $request[$field] ?? null;
            if (!in_array($value, [0, 1, false, true], true)) {
                meetingApiRespond(["error" => "Nilai pengaturan tidak valid."], 422);
            }
            $preferenceValues[] = (int) $value;
        }
        [$emailNotifications, $defaultCameraEnabled, $defaultMicMuted] = $preferenceValues;
        $settingsStatement = $conn->prepare(
            "INSERT INTO user_meeting_preferences
                (user_id, email_notifications, default_camera_enabled, default_mic_muted)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               email_notifications = VALUES(email_notifications),
               default_camera_enabled = VALUES(default_camera_enabled),
               default_mic_muted = VALUES(default_mic_muted)"
        );
        $settingsStatement->bind_param(
            "iiii",
            $userId,
            $emailNotifications,
            $defaultCameraEnabled,
            $defaultMicMuted
        );
        $settingsStatement->execute();
        $settingsStatement->close();
        meetingApiRespond(["ok" => true, "message" => "Pengaturan berhasil disimpan."]);
    }

    meetingApiRespond(["error" => "Aksi meeting tidak dikenal."], 400);
} catch (mysqli_sql_exception $exception) {
    if ($transactionStarted) {
        $conn->rollback();
    }
    error_log("Meeting API database failure: " . $exception->getMessage());
    meetingApiRespond(["error" => "Permintaan meeting gagal diproses. Coba lagi."], 500);
}
