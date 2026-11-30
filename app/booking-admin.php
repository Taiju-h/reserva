<?php
declare(strict_types=1);

function adminBookingTrashTable(): void {
    db()->exec("CREATE TABLE IF NOT EXISTS booking_admin_trash (
        booking_kind ENUM('general','tanseisha') NOT NULL,
        booking_id BIGINT UNSIGNED NOT NULL,
        deleted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (booking_kind,booking_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function generalBookingRows(bool $deleted=false): array {
    adminBookingTrashTable();
    $pdo=db();
    $hasTeacher=(bool)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='menus' AND COLUMN_NAME='teacher_id'")->fetchColumn();
    $teacherName=$hasTeacher?'t.name':'NULL';
    $teacherJoin=$hasTeacher?' LEFT JOIN teachers t ON t.id=m.teacher_id':'';
    $query="SELECT b.*,m.name AS menu_name,$teacherName AS teacher_name,trash.deleted_at
        FROM bookings b JOIN menus m ON m.id=b.menu_id
        LEFT JOIN booking_admin_trash trash ON trash.booking_kind='general' AND trash.booking_id=b.id";
    $query.=$teacherJoin.' WHERE trash.booking_id IS '.($deleted?'NOT NULL':'NULL');
    $query.=' ORDER BY '.($deleted?'trash.deleted_at DESC, ':'').'b.starts_at DESC,b.id DESC LIMIT 500';
    return $pdo->query($query)->fetchAll();
}

function bookingAdminRoute(string $action,string $method): void {
    if($action==='generalBookingList' && $method==='GET'){
        requireAdmin();
        jsonOut(['bookings'=>generalBookingRows(($_GET['deleted']??'')==='1')]);
    }
    if($action==='adminBookingTrash' && $method==='POST'){
        requireAdmin();checkCsrf();
        $input=body();
        $id=filter_var($input['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $kind=$input['kind']??'';
        $operation=$input['operation']??'';
        if(!$id||!in_array($kind,['general','tanseisha'],true)||!in_array($operation,['delete','restore'],true))
            fail('予約と操作を確認してください');
        $pdo=db();
        if($kind==='tanseisha'){
            $check=$pdo->prepare("SELECT b.id FROM corporate_bookings b JOIN corporate_campaigns c
                ON c.id=b.campaign_id WHERE b.id=? AND c.code='tanseisha'");
        }else{
            $check=$pdo->prepare('SELECT id FROM bookings WHERE id=?');
        }
        $check->execute([$id]);
        if(!$check->fetchColumn())fail('予約が見つかりません',404);
        adminBookingTrashTable();

        // The list marker is independent of cancellation, payment and slot allocation.
        $sql=$operation==='delete'
            ? 'INSERT INTO booking_admin_trash(booking_kind,booking_id) VALUES(?,?)
                ON DUPLICATE KEY UPDATE booking_id=VALUES(booking_id)'
            : 'DELETE FROM booking_admin_trash WHERE booking_kind=? AND booking_id=?';
        $pdo->prepare($sql)->execute([$kind,$id]);
        jsonOut(['ok'=>true]);
    }
}
