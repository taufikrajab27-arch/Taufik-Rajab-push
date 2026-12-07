<?php
declare(strict_types=1);

function isUserProfileComplete(mysqli $conn, int $userId): bool
{
    if (
        (int) ($_SESSION["profile_complete_user_id"] ?? 0) === $userId
        && is_bool($_SESSION["profile_complete"] ?? null)
    ) {
        return $_SESSION["profile_complete"];
    }

    $statement = $conn->prepare(
        "SELECT u.nim, u.province_name, u.regency_name, u.district_name, u.village_name,
                m.full_name, m.study_program, m.semester
         FROM users u
         LEFT JOIN mahasiswa m ON m.nim = u.nim
         WHERE u.id = ?
         LIMIT 1"
    );
    $statement->bind_param("i", $userId);
    $statement->execute();
    $result = $statement->get_result();
    $profile = $result->fetch_assoc();
    $statement->close();

    $isComplete = $profile !== null
        && preg_match('/^[A-Z0-9.-]{5,20}$/', strtoupper(trim((string) ($profile["nim"] ?? "")))) === 1
        && trim((string) ($profile["full_name"] ?? "")) !== ""
        && trim((string) ($profile["study_program"] ?? "")) !== ""
        && (int) ($profile["semester"] ?? 0) >= 1
        && (int) ($profile["semester"] ?? 0) <= 8
        && trim((string) ($profile["province_name"] ?? "")) !== ""
        && trim((string) ($profile["regency_name"] ?? "")) !== ""
        && trim((string) ($profile["district_name"] ?? "")) !== ""
        && trim((string) ($profile["village_name"] ?? "")) !== "";

    $_SESSION["profile_complete_user_id"] = $userId;
    $_SESSION["profile_complete"] = $isComplete;

    return $isComplete;
}
