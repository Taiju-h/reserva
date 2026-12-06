<?php
declare(strict_types=1);

function sendDueCorporateBookingReminders(PDO $pdo, ?callable $deliver = null): void {
    if (!corporateEmailReady()) return;
    if (!(int)$pdo->query("SELECT GET_LOCK('hanamaru-corporate-booking-reminders',0)")->fetchColumn()) return;
    $deliver ??= 'corporateEmailDeliver';
    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS corporate_booking_reminders (
            booking_id BIGINT UNSIGNED PRIMARY KEY,
            sent_to TEXT NOT NULL,
            finished_at DATETIME NULL,
            retry_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

        $jobs = $pdo->query("SELECT b.id AS booking_id, b.customer_email, b.customer_name,
                s.starts_at, t.name AS teacher_name,
                COALESCE(NULLIF(address.`value`,''),login_email.email,'') AS teacher_email,
                'reminder' AS notice, m.sent_to,z.join_url AS zoom_join_url
            FROM corporate_bookings b
            JOIN corporate_campaigns c ON c.id=b.campaign_id AND c.code='tanseisha'
            JOIN corporate_slots s ON s.id=b.slot_id
            JOIN teachers t ON t.id=b.teacher_id
            JOIN corporate_booking_zoom z ON z.booking_id=b.id AND z.join_url IS NOT NULL
            LEFT JOIN settings address ON address.`key`=CONCAT('corporate_mail_teacher_',b.teacher_id)
            LEFT JOIN teacher_email_logins login_email ON login_email.teacher_id=b.teacher_id
            LEFT JOIN booking_admin_trash trash ON trash.booking_kind='tanseisha' AND trash.booking_id=b.id
            LEFT JOIN corporate_booking_reminders m ON m.booking_id=b.id
            WHERE b.status='confirmed' AND trash.booking_id IS NULL
                AND s.starts_at>NOW() AND s.starts_at<=NOW()+INTERVAL 1 DAY
                AND b.created_at<=s.starts_at-INTERVAL 1 DAY
                AND m.finished_at IS NULL AND (m.retry_at IS NULL OR m.retry_at<=NOW())
            ORDER BY s.starts_at,b.id LIMIT 5")->fetchAll();
        if (!$jobs) return;

        $insert = $pdo->prepare("INSERT IGNORE INTO corporate_booking_reminders (booking_id,sent_to) VALUES (?,'[]')");
        $record = $pdo->prepare('UPDATE corporate_booking_reminders SET sent_to=? WHERE booking_id=?');
        $finish = $pdo->prepare('UPDATE corporate_booking_reminders SET finished_at=NOW() WHERE booking_id=?');
        $retry = $pdo->prepare('UPDATE corporate_booking_reminders SET retry_at=NOW()+INTERVAL 2 MINUTE WHERE booking_id=?');
        $stillDue = $pdo->prepare("SELECT 1 FROM corporate_bookings b JOIN corporate_slots s ON s.id=b.slot_id
            LEFT JOIN booking_admin_trash trash ON trash.booking_kind='tanseisha' AND trash.booking_id=b.id
            WHERE b.id=? AND b.status='confirmed' AND trash.booking_id IS NULL AND s.starts_at>NOW()");
        $deadline = microtime(true) + 20;

        foreach ($jobs as $job) {
            if (microtime(true) >= $deadline) break;
            $id = (int)$job['booking_id'];
            $insert->execute([$id]);
            $sent = json_decode($job['sent_to'] ?? '[]', true) ?: [];
            $complete = filter_var($job['teacher_email'], FILTER_VALIDATE_EMAIL) !== false;

            foreach (corporateBookingMailRecipients($job, []) as $address => $recipient) {
                $hash = hash('sha256', $address);
                if (in_array($hash, $sent, true)) continue;
                if (microtime(true) >= $deadline) { $complete = false; break; }
                $stillDue->execute([$id]);
                if (!$stillDue->fetchColumn()) { $complete = true; break; }

                [$subject, $message] = corporateBookingMailMessage($job, $recipient);
                try {
                    $delivered = $deliver($address, $subject, $message);
                } catch (Throwable $e) {
                    $delivered = false;
                    error_log('[corporate] booking reminder send failed for booking #'.$id);
                }
                if (!$delivered) { $complete = false; continue; }
                $sent[] = $hash;
                $record->execute([json_encode($sent, JSON_THROW_ON_ERROR), $id]);
            }

            ($complete ? $finish : $retry)->execute([$id]);
        }
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('hanamaru-corporate-booking-reminders')");
    }
}
