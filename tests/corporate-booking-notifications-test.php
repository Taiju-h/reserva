<?php
declare(strict_types=1);

function setting(string $key, string $default = ''): string { return $default; }

require __DIR__.'/../app/corporate-policy.php';
require __DIR__.'/../app/corporate-booking-mail.php';
require __DIR__.'/../app/google-calendar.php';

$booking = [
    'id' => 42,
    'booking_id' => 42,
    'teacher_name' => '山田 花子',
    'teacher_email' => 'teacher@example.com',
    'customer_name' => '佐藤 太郎',
    'customer_email' => 'customer@example.com',
    'starts_at' => '2026-12-20 09:00:00',
    'ends_at' => '2026-12-20 10:00:00',
    'desired_state' => 'confirmed',
    'notice' => 'reminder',
];
$event = googleCalendarEvent($booking);
$cancelled = googleCalendarEvent(array_replace($booking, ['desired_state' => 'cancelled']));
[$customerSubject, $customerText] = corporateBookingMailMessage($booking, 'customer');
[$teacherSubject, $teacherText] = corporateBookingMailMessage($booking, 'teacher');
[$confirmationSubject] = corporateBookingMailMessage(array_replace($booking, ['notice' => 'confirmed']), 'customer');
$checks = [
    'calendar title contains both names' => $event['summary'] === '丹青社 キャリア相談｜山田 花子先生／佐藤 太郎様 #42',
    'calendar keeps Tokyo time' => $event['start']['dateTime'] === '2026-12-20T09:00:00+09:00',
    'cancelled calendar events are marked' => str_starts_with($cancelled['summary'], '【取消】') && $cancelled['transparency'] === 'transparent',
    'calendar event omits email addresses' => !str_contains($event['description'], '@'),
    'reminder goes to booker and teacher' => corporateBookingMailRecipients($booking, []) === [
        'customer@example.com' => 'customer', 'teacher@example.com' => 'teacher',
    ],
    'reminder has its own subject' => $customerSubject === $teacherSubject && $customerSubject !== $confirmationSubject,
    'booker reminder identifies appointment' => str_contains($customerText, '山田 花子') && str_contains($customerText, '2026-12-20 09:00'),
    'teacher reminder identifies booker' => str_contains($teacherText, '佐藤 太郎') && str_contains($teacherText, '2026-12-20 09:00'),
];
foreach ($checks as $description => $passed) {
    if (!$passed) throw new RuntimeException($description);
}
echo "PASS corporate booking notification and calendar payload checks\n";
