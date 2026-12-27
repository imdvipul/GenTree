<?php
/**
 * Shared helper functions for Unified Family Events, Birthdays, Anniversaries,
 * timezone-aware leap-year calculations, and user notification preferences.
 */

function allowedEventCategories(): array {
    return [
        'birthday',
        'anniversary',
        'wedding',
        'engagement',
        'baby_shower',
        'naming',
        'housewarming',
        'thread_ceremony',
        'religious',
        'reunion',
        'retirement',
        'graduation',
        'festival',
        'other',
    ];
}

function normalizeEventCategory(
    ?string $category,
    ?string $title = null,
    ?string $description = null,
    ?string $emoji = null
): string {
    $cat = strtolower(trim((string)$category));
    if ($cat !== '' && in_array($cat, allowedEventCategories(), true)) {
        return $cat;
    }

    $text = strtolower(trim(($title ?? '') . ' ' . ($description ?? '')));
    if ($emoji === '🎂' || str_contains($text, 'birth') || str_contains($text, 'bday') || str_contains($text, "b'day")) {
        return 'birthday';
    }
    if (str_contains($text, 'anniversary')) {
        return 'anniversary';
    }
    if (str_contains($text, 'wedding') || str_contains($text, 'marriage')) {
        return 'wedding';
    }
    if (str_contains($text, 'engagement') || str_contains($text, 'ring ceremony')) {
        return 'engagement';
    }
    if (str_contains($text, 'baby shower') || str_contains($text, 'godh bharai')) {
        return 'baby_shower';
    }
    if (str_contains($text, 'housewarming') || str_contains($text, 'vastu') || str_contains($text, 'griha')) {
        return 'housewarming';
    }
    if (str_contains($text, 'reunion')) {
        return 'reunion';
    }
    if (str_contains($text, 'festival') || str_contains($text, 'diwali') || str_contains($text, 'navratri') || str_contains($text, 'holi')) {
        return 'festival';
    }

    return 'other';
}

function isValidTimezoneId(?string $tzName): bool {
    if (!$tzName) {
        return false;
    }
    return in_array($tzName, DateTimeZone::listIdentifiers(), true);
}

/**
 * Computes the next annual occurrence date for a recurring date (e.g. birth_date or marriage_date).
 * Handles Feb 29 leap-year dates safely by celebrating on Feb 28 in non-leap years.
 */
function computeNextOccurrenceData(string $rawDate, ?DateTimeZone $tz = null): ?array {
    $tz = $tz ?? new DateTimeZone('Asia/Kolkata');
    $clean = trim($rawDate);
    if ($clean === '' || str_starts_with($clean, '0000-00-00')) {
        return null;
    }

    $datePart = substr($clean, 0, 10);
    $orig = DateTimeImmutable::createFromFormat('Y-m-d', $datePart, $tz);
    if (!$orig) {
        return null;
    }

    $today = new DateTimeImmutable('today', $tz);
    $origYear = (int)$orig->format('Y');
    $month = (int)$orig->format('n');
    $origDay = (int)$orig->format('j');

    $buildForYear = function (int $year) use ($month, $origDay, $tz): DateTimeImmutable {
        $day = $origDay;
        if ($month === 2 && $day === 29) {
            $isLeap = ($year % 4 === 0 && $year % 100 !== 0) || ($year % 400 === 0);
            if (!$isLeap) {
                $day = 28;
            }
        }
        return (new DateTimeImmutable('now', $tz))
            ->setDate($year, $month, $day)
            ->setTime(0, 0, 0);
    };

    $targetYear = (int)$today->format('Y');
    $occurrence = $buildForYear($targetYear);

    if ($occurrence < $today) {
        $targetYear++;
        $occurrence = $buildForYear($targetYear);
    }

    $daysLeft = (int)$today->diff($occurrence)->format('%a');
    $years = max(0, $targetYear - $origYear);

    return [
        'original_date'   => $datePart,
        'next_occurrence' => $occurrence->format('Y-m-d'),
        'days_left'       => $daysLeft,
        'years'           => $years,
        'is_today'        => $daysLeft === 0,
    ];
}

function getDefaultNotificationPreferences(): array {
    return [
        'birthday_reminders'    => true,
        'anniversary_reminders' => true,
        'event_reminders'       => true,
        'festival_reminders'    => true,
        'document_reminders'    => true,
        'reminder_days'         => [7, 3, 1, 0],
        'timezone'              => 'Asia/Kolkata',
    ];
}

function getUserNotificationPreferences(PDO $pdo, int $userId): array {
    $defaults = getDefaultNotificationPreferences();

    try {
        $stmt = $pdo->prepare("
            SELECT birthday_reminders, anniversary_reminders, event_reminders,
                   festival_reminders, document_reminders, reminder_days_json, timezone
            FROM notification_preferences
            WHERE user_id = ?
            LIMIT 1
        ");
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return $defaults;
        }

        $days = json_decode((string)$row['reminder_days_json'], true);
        if (!is_array($days) || empty($days)) {
            $days = $defaults['reminder_days'];
        } else {
            $days = array_values(array_unique(array_map('intval', $days)));
        }

        $tz = isValidTimezoneId($row['timezone'] ?? null) ? $row['timezone'] : $defaults['timezone'];

        return [
            'birthday_reminders'    => (bool)$row['birthday_reminders'],
            'anniversary_reminders' => (bool)$row['anniversary_reminders'],
            'event_reminders'       => (bool)$row['event_reminders'],
            'festival_reminders'    => (bool)$row['festival_reminders'],
            'document_reminders'    => (bool)$row['document_reminders'],
            'reminder_days'         => $days,
            'timezone'              => $tz,
        ];
    } catch (Throwable $e) {
        return $defaults;
    }
}

function upsertUserNotificationPreferences(PDO $pdo, int $userId, array $input): array {
    $current = getUserNotificationPreferences($pdo, $userId);

    $birthday    = array_key_exists('birthday_reminders', $input) ? (int)(bool)$input['birthday_reminders'] : (int)$current['birthday_reminders'];
    $anniversary = array_key_exists('anniversary_reminders', $input) ? (int)(bool)$input['anniversary_reminders'] : (int)$current['anniversary_reminders'];
    $events      = array_key_exists('event_reminders', $input) ? (int)(bool)$input['event_reminders'] : (int)$current['event_reminders'];
    $festivals   = array_key_exists('festival_reminders', $input) ? (int)(bool)$input['festival_reminders'] : (int)$current['festival_reminders'];
    $documents   = array_key_exists('document_reminders', $input) ? (int)(bool)$input['document_reminders'] : (int)$current['document_reminders'];

    $days = $current['reminder_days'];
    if (isset($input['reminder_days']) && is_array($input['reminder_days'])) {
        $allowedDays = [0, 1, 2, 3, 7, 14, 30];
        $parsed = array_values(array_unique(array_filter(
            array_map('intval', $input['reminder_days']),
            fn($d) => in_array($d, $allowedDays, true)
        )));
        if (!empty($parsed)) {
            rsort($parsed);
            $days = $parsed;
        }
    }

    $tz = $current['timezone'];
    if (isset($input['timezone']) && isValidTimezoneId((string)$input['timezone'])) {
        $tz = (string)$input['timezone'];
    }

    $stmt = $pdo->prepare("
        INSERT INTO notification_preferences
            (user_id, birthday_reminders, anniversary_reminders, event_reminders,
             festival_reminders, document_reminders, reminder_days_json, timezone)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            birthday_reminders = VALUES(birthday_reminders),
            anniversary_reminders = VALUES(anniversary_reminders),
            event_reminders = VALUES(event_reminders),
            festival_reminders = VALUES(festival_reminders),
            document_reminders = VALUES(document_reminders),
            reminder_days_json = VALUES(reminder_days_json),
            timezone = VALUES(timezone)
    ");
    $stmt->execute([
        $userId,
        $birthday,
        $anniversary,
        $events,
        $festivals,
        $documents,
        json_encode($days),
        $tz,
    ]);

    return getUserNotificationPreferences($pdo, $userId);
}
