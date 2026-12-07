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
if (
    !isset($_SESSION["user_id"], $_SESSION["user_email"])
    && !in_array($action, ["guest_join", "guest_status"], true)
) {
    meetingApiRespond(["error" => "Sesi login berakhir. Silakan masuk kembali."], 401);
}
if ($action === "guest_status" && empty($_SESSION["is_guest"])) {
    meetingApiRespond(["error" => "Sesi tamu tidak valid."], 401);
}
$userId = (int) ($_SESSION["user_id"] ?? 0);
if (
    !empty($_SESSION["is_guest"])
    && !in_array($action, ["sync", "signal", "leave", "guest_status", "guest_cancel"], true)
) {
    meetingApiRespond(["error" => "Akun tamu hanya dapat menggunakan fitur meeting."], 403);
}
require __DIR__ . "/koneksi/koneksi.php";
require __DIR__ . "/profile-completion.php";

if (
    isset($_SESSION["user_id"])
    && empty($_SESSION["is_guest"])
    && !in_array($action, ["complete_profile", "profile", "profile_avatar", "delete_avatar"], true)
    && !isUserProfileComplete($conn, $userId)
) {
    meetingApiRespond([
        "error" => "Lengkapi profil wajib sebelum menggunakan fitur ini.",
        "profile_incomplete" => true,
        "redirect" => "dashboard.php?page=profile",
    ], 403);
}

$transactionStarted = false;
try {
    if ($action === "guest_join") {
        if (isset($_SESSION["user_id"])) {
            meetingApiRespond(["error" => "Keluar dari akun terlebih dahulu untuk bergabung sebagai tamu."], 409);
        }
        $guestName = trim((string) ($request["display_name"] ?? ""));
        $guestToken = strtolower(trim((string) ($request["token"] ?? "")));
        if (
            mb_strlen($guestName) < 2
            || mb_strlen($guestName) > 60
            || preg_match('/[\p{C}]/u', $guestName) === 1
            || preg_match('/^[a-f0-9]{64}$/', $guestToken) !== 1
        ) {
            meetingApiRespond(["error" => "Nama tampilan atau tautan undangan tidak valid."], 422);
        }

        $conn->query(
            "DELETE FROM users
             WHERE is_guest = 1 AND id IN (
               SELECT gj.user_id
               FROM meeting_guest_joins gj
               INNER JOIN meetings m ON m.id = gj.meeting_id
               WHERE (gj.status = 'pending'
                      AND gj.created_at < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 1 DAY))
                  OR m.status <> 'active'
             )"
        );
        $conn->query(
            "DELETE FROM users
             WHERE is_guest = 1 AND id IN (
               SELECT p.user_id FROM meeting_participants p
               WHERE p.last_seen_at < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 1 DAY)
             )"
        );
        $meetingStatement = $conn->prepare(
            "SELECT id, room_code, guest_admission_mode
             FROM meetings WHERE guest_link_token = ? AND status = 'active' LIMIT 1"
        );
        $meetingStatement->bind_param("s", $guestToken);
        $meetingStatement->execute();
        $meetingStatement->bind_result($meetingId, $roomCode, $admissionMode);
        $found = $meetingStatement->fetch();
        $meetingStatement->close();
        if (!$found) {
            meetingApiRespond(["error" => "Tautan meeting tidak ditemukan atau meeting sudah berakhir."], 404);
        }

        $guestEmail = "guest-" . bin2hex(random_bytes(16)) . "@guest.invalid";
        $guestPassword = password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT);
        $conn->begin_transaction();
        $transactionStarted = true;
        $guestStatement = $conn->prepare(
            "INSERT INTO users (email, display_name, password_hash, is_guest)
             VALUES (?, ?, ?, 1)"
        );
        $guestStatement->bind_param("sss", $guestEmail, $guestName, $guestPassword);
        $guestStatement->execute();
        $guestId = (int) $conn->insert_id;
        $guestStatement->close();

        $joinStatus = $admissionMode === "approval" ? "pending" : "approved";
        $joinStatement = $conn->prepare(
            "INSERT INTO meeting_guest_joins (meeting_id, user_id, status) VALUES (?, ?, ?)"
        );
        $joinStatement->bind_param("iis", $meetingId, $guestId, $joinStatus);
        $joinStatement->execute();
        $joinStatement->close();

        if ($joinStatus === "approved") {
            $participantStatement = $conn->prepare(
                "INSERT INTO meeting_participants (meeting_id, user_id) VALUES (?, ?)"
            );
            $participantStatement->bind_param("ii", $meetingId, $guestId);
            $participantStatement->execute();
            $participantStatement->close();
        }
        $conn->commit();
        $transactionStarted = false;

        session_regenerate_id(true);
        $_SESSION["user_id"] = $guestId;
        $_SESSION["user_email"] = $guestEmail;
        $_SESSION["is_guest"] = true;
        $_SESSION["guest_room_code"] = (string) $roomCode;
        $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
        meetingApiRespond([
            "ok" => true,
            "status" => $joinStatus,
            "csrf_token" => (string) $_SESSION["csrf_token"],
            "redirect" => $joinStatus === "approved"
                ? "meeting-setup.php?code=" . rawurlencode((string) $roomCode)
                : null,
        ], 201);
    }

    if ($action === "guest_status") {
        $guestId = (int) $_SESSION["user_id"];
        $guestRoomCode = (string) ($_SESSION["guest_room_code"] ?? "");
        $statusStatement = $conn->prepare(
            "SELECT gj.status, m.status
             FROM meeting_guest_joins gj
             INNER JOIN meetings m ON m.id = gj.meeting_id
             WHERE gj.user_id = ? AND m.room_code = ? LIMIT 1"
        );
        $statusStatement->bind_param("is", $guestId, $guestRoomCode);
        $statusStatement->execute();
        $statusStatement->bind_result($guestJoinStatus, $currentMeetingStatus);
        $found = $statusStatement->fetch();
        $statusStatement->close();
        if (!$found || $currentMeetingStatus !== "active") {
            unset($_SESSION["user_id"], $_SESSION["user_email"], $_SESSION["is_guest"], $_SESSION["guest_room_code"]);
            meetingApiRespond(["ok" => true, "status" => "denied"]);
        }
        if ($guestJoinStatus === "approved") {
            meetingApiRespond([
                "ok" => true,
                "status" => "approved",
                "redirect" => "meeting-setup.php?code=" . rawurlencode($guestRoomCode),
            ]);
        }
        meetingApiRespond(["ok" => true, "status" => $guestJoinStatus]);
    }

    if ($action === "guest_cancel") {
        if (empty($_SESSION["is_guest"])) {
            meetingApiRespond(["error" => "Sesi tamu tidak valid."], 401);
        }
        $guestId = (int) $_SESSION["user_id"];
        $deleteGuest = $conn->prepare(
            "DELETE FROM users
             WHERE id = ? AND is_guest = 1
               AND id IN (SELECT user_id FROM meeting_guest_joins WHERE status = 'pending')"
        );
        $deleteGuest->bind_param("i", $guestId);
        $deleteGuest->execute();
        $wasCancelled = $deleteGuest->affected_rows === 1;
        $deleteGuest->close();
        if (!$wasCancelled) {
            meetingApiRespond(["error" => "Permintaan sudah diproses dan tidak dapat dibatalkan."], 409);
        }
        unset($_SESSION["user_id"], $_SESSION["user_email"], $_SESSION["is_guest"], $_SESSION["guest_room_code"]);
        session_regenerate_id(true);
        $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
        meetingApiRespond(["ok" => true, "csrf_token" => (string) $_SESSION["csrf_token"]]);
    }

    if (in_array(
        $action,
        ["complete_profile", "delete_avatar", "profile_avatar", "profile", "settings"],
        true
    )) {
        goto account_actions;
    }

    if ($action === "create") {
        $title = trim((string) ($request["title"] ?? ""));
        $guestAdmissionMode = (string) ($request["guest_admission_mode"] ?? "direct");
        if (mb_strlen($title) > 120) {
            meetingApiRespond(["error" => "Nama meeting maksimal 120 karakter."], 422);
        }
        if (!in_array($guestAdmissionMode, ["direct", "approval"], true)) {
            meetingApiRespond(["error" => "Mode penerimaan tamu tidak valid."], 422);
        }
        if ($title === "") {
            $title = "Meeting baru";
        }

        $roomCode = strtoupper(bin2hex(random_bytes(5)));
        $guestLinkToken = bin2hex(random_bytes(32));
        $conn->begin_transaction();
        $transactionStarted = true;
        $meetingStatement = $conn->prepare(
            "INSERT INTO meetings
                (room_code, host_user_id, title, guest_link_token, guest_admission_mode)
             VALUES (?, ?, ?, ?, ?)"
        );
        $meetingStatement->bind_param("sisss", $roomCode, $userId, $title, $guestLinkToken, $guestAdmissionMode);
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
            "guest_link" => "guest-meeting.php?token=" . rawurlencode($guestLinkToken),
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

    if ($meetingStatus !== "active" && in_array($action, ["guest_lobby", "guest_admit"], true)) {
        meetingApiRespond(["error" => "Meeting ini sudah berakhir.", "ended" => true], 410);
    }

    if ($action === "guest_lobby") {
        if ($hostUserId !== $userId) {
            meetingApiRespond(["error" => "Hanya host yang dapat melihat daftar permintaan."], 403);
        }
        $lobbyStatement = $conn->prepare(
            "SELECT u.id, u.display_name
             FROM meeting_guest_joins gj
             INNER JOIN users u ON u.id = gj.user_id
             WHERE gj.meeting_id = ? AND gj.status = 'pending' AND u.is_guest = 1
             ORDER BY gj.created_at ASC"
        );
        $lobbyStatement->bind_param("i", $meetingId);
        $lobbyStatement->execute();
        $lobbyResult = $lobbyStatement->get_result();
        $pendingGuests = [];
        while ($guest = $lobbyResult->fetch_assoc()) {
            $pendingGuests[] = [
                "user_id" => (int) $guest["id"],
                "name" => (string) $guest["display_name"],
            ];
        }
        $lobbyStatement->close();
        meetingApiRespond(["ok" => true, "pending_guests" => $pendingGuests]);
    }

    if ($action === "guest_admit") {
        if ($hostUserId !== $userId) {
            meetingApiRespond(["error" => "Hanya host yang dapat mengelola permintaan."], 403);
        }
        $guestId = (int) ($request["guest_id"] ?? 0);
        $decision = (string) ($request["decision"] ?? "");
        if ($guestId < 1 || !in_array($decision, ["approve", "deny"], true)) {
            meetingApiRespond(["error" => "Permintaan tamu tidak valid."], 422);
        }
        $conn->begin_transaction();
        $transactionStarted = true;
        if ($decision === "approve") {
            $approveStatement = $conn->prepare(
                "UPDATE meeting_guest_joins gj
                 INNER JOIN users u ON u.id = gj.user_id
                 SET gj.status = 'approved'
                 WHERE gj.meeting_id = ? AND gj.user_id = ? AND gj.status = 'pending' AND u.is_guest = 1"
            );
            $approveStatement->bind_param("ii", $meetingId, $guestId);
            $approveStatement->execute();
            $wasApproved = $approveStatement->affected_rows === 1;
            $approveStatement->close();
            if ($wasApproved) {
                $participantStatement = $conn->prepare(
                    "INSERT INTO meeting_participants (meeting_id, user_id) VALUES (?, ?)"
                );
                $participantStatement->bind_param("ii", $meetingId, $guestId);
                $participantStatement->execute();
                $participantStatement->close();
            }
        } else {
            $denyStatement = $conn->prepare(
                "DELETE FROM users
                 WHERE id = ? AND is_guest = 1
                   AND id IN (
                     SELECT user_id FROM meeting_guest_joins
                     WHERE meeting_id = ? AND status = 'pending'
                   )"
            );
            $denyStatement->bind_param("ii", $guestId, $meetingId);
            $denyStatement->execute();
            $wasApproved = $denyStatement->affected_rows === 1;
            $denyStatement->close();
        }
        $conn->commit();
        $transactionStarted = false;
        if (!$wasApproved) {
            meetingApiRespond(["error" => "Permintaan tamu sudah diproses atau tidak ditemukan."], 404);
        }
        meetingApiRespond(["ok" => true]);
    }

    if ($action === "leave") {
        $wasGuest = !empty($_SESSION["is_guest"]);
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
            $guestCleanupStatement = $conn->prepare(
                "DELETE FROM users
                 WHERE is_guest = 1 AND id IN (
                   SELECT user_id FROM meeting_guest_joins WHERE meeting_id = ?
                 )"
            );
            $guestCleanupStatement->bind_param("i", $meetingId);
            $guestCleanupStatement->execute();
            $guestCleanupStatement->close();
            $conn->commit();
            $transactionStarted = false;
        } else {
            $membershipStatement->bind_param("ii", $meetingId, $userId);
            $membershipStatement->execute();
            $membershipStatement->close();
            if ($wasGuest) {
                $deleteGuest = $conn->prepare("DELETE FROM users WHERE id = ? AND is_guest = 1");
                $deleteGuest->bind_param("i", $userId);
                $deleteGuest->execute();
                $deleteGuest->close();
                unset($_SESSION["user_id"], $_SESSION["user_email"], $_SESSION["is_guest"], $_SESSION["guest_room_code"]);
            }
        }
        meetingApiRespond([
            "ok" => true,
            "redirect" => $wasGuest ? "guest-meeting.php?left=1" : "dashboard.php",
        ]);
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
        $isDescription = in_array($signalType, ["offer", "answer"], true)
            && is_array($signalPayload)
            && is_string($signalPayload["sdp"] ?? null)
            && strlen($signalPayload["sdp"]) <= 30000
            && ($signalPayload["type"] ?? "") === $signalType;
        $isCandidate = $signalType === "candidate"
            && is_array($signalPayload)
            && is_string($signalPayload["candidate"] ?? null)
            && $signalPayload["candidate"] !== ""
            && strlen($signalPayload["candidate"]) <= 2048
            && (
                !array_key_exists("sdpMid", $signalPayload)
                || $signalPayload["sdpMid"] === null
                || (is_string($signalPayload["sdpMid"]) && strlen($signalPayload["sdpMid"]) <= 256)
            )
            && (
                !array_key_exists("sdpMLineIndex", $signalPayload)
                || $signalPayload["sdpMLineIndex"] === null
                || (
                    is_int($signalPayload["sdpMLineIndex"])
                    && $signalPayload["sdpMLineIndex"] >= 0
                    && $signalPayload["sdpMLineIndex"] <= 100
                )
            );
        if (
            $recipientId < 1
            || $recipientId === $userId
            || (!$isDescription && !$isCandidate)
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
            $conn->query("ALTER TABLE mahasiswa ADD COLUMN semester_started_at DATE DEFAULT NULL");
        } catch (mysqli_sql_exception) {}
        $nim = trim((string) ($request["nim"] ?? ""));
        $fullName = trim((string) ($request["full_name"] ?? ""));
        $studyProgram = trim((string) ($request["study_program"] ?? ""));
        $semester = (int) ($request["semester"] ?? 0);
        $provinceCode = trim((string) ($request["province_code"] ?? ""));
        $provinceName = trim((string) ($request["province_name"] ?? ""));
        $regencyCode = trim((string) ($request["regency_code"] ?? ""));
        $regencyName = trim((string) ($request["regency_name"] ?? ""));
        $districtCode = trim((string) ($request["district_code"] ?? ""));
        $districtName = trim((string) ($request["district_name"] ?? ""));
        $villageCode = trim((string) ($request["village_code"] ?? ""));
        $villageName = trim((string) ($request["village_name"] ?? ""));

        $profileStatement = $conn->prepare(
            "SELECT u.nim, m.full_name, m.study_program, m.semester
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
        if ($nim === "" || preg_match('/^[A-Z0-9.-]{5,20}$/', $nim) !== 1) {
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

        $fullName = $fullName !== "" ? $fullName : (string) ($currentProfile["full_name"] ?? "");
        if ($fullName === "" || mb_strlen($fullName) > 100) {
            meetingApiRespond(["error" => "Nama lengkap wajib diisi (maksimal 100 karakter)."], 422);
        }
        if ($studyProgram === "" || mb_strlen($studyProgram) > 100) {
            meetingApiRespond(["error" => "Program studi wajib diisi (maksimal 100 karakter)."], 422);
        }
        $locations = [
            "Provinsi" => [$provinceCode, $provinceName, '/^\d{2}$/'],
            "Kabupaten/Kota" => [$regencyCode, $regencyName, '/^\d{2}\.\d{2}$/'],
            "Kecamatan" => [$districtCode, $districtName, '/^\d{2}\.\d{2}\.\d{2}$/'],
            "Desa/Kelurahan" => [$villageCode, $villageName, '/^\d{2}\.\d{2}\.\d{2}\.\d{4}$/'],
        ];
        foreach ($locations as $locationLabel => [$locationCode, $locationValue, $codePattern]) {
            if (
                preg_match($codePattern, $locationCode) !== 1
                || $locationValue === ""
                || mb_strlen($locationValue) > 100
            ) {
                meetingApiRespond(["error" => "{$locationLabel} wajib diisi (maksimal 100 karakter)."], 422);
            }
        }
        if (
            !str_starts_with($regencyCode, $provinceCode . ".")
            || !str_starts_with($districtCode, $regencyCode . ".")
            || !str_starts_with($villageCode, $districtCode . ".")
        ) {
            meetingApiRespond(["error" => "Pilih susunan wilayah yang sesuai dari provinsi hingga desa/kelurahan."], 422);
        }
        $semesterStartedAt = date("Y-m-d");

        $conn->begin_transaction();
        $transactionStarted = true;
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

        $updateStatement = $conn->prepare(
            "UPDATE users
             SET nim = ?, province_code = ?, province_name = ?, regency_code = ?, regency_name = ?,
                 district_code = ?, district_name = ?, village_code = ?, village_name = ?
             WHERE id = ?"
        );
        $updateStatement->bind_param(
            "ssssssssi",
            $nim,
            $provinceCode,
            $provinceName,
            $regencyCode,
            $regencyName,
            $districtCode,
            $districtName,
            $villageCode,
            $villageName,
            $userId
        );
        $updateStatement->execute();
        $updateStatement->close();
        $conn->commit();
        $transactionStarted = false;
        $_SESSION["profile_complete_user_id"] = $userId;
        $_SESSION["profile_complete"] = true;
        meetingApiRespond([
            "ok" => true,
            "message" => "Kelengkapan profil berhasil disimpan.",
            "profile_complete" => true,
        ]);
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
            $conn->query("ALTER TABLE users ADD COLUMN display_name VARCHAR(100) DEFAULT NULL");
        } catch (mysqli_sql_exception) {}
        try {
            $conn->query("ALTER TABLE users ADD COLUMN avatar_path VARCHAR(255) DEFAULT NULL");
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
                    $conn->query("ALTER TABLE mahasiswa ADD COLUMN semester_started_at DATE DEFAULT NULL");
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
