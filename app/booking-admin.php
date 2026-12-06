<?php
declare(strict_types=1);
final class BookingTeacherAssignmentError extends RuntimeException {}

function adminBookingTrashTable(): void {
    db()->exec("CREATE TABLE IF NOT EXISTS booking_admin_trash (
        booking_kind ENUM('general','tanseisha') NOT NULL,
        booking_id BIGINT UNSIGNED NOT NULL,
        deleted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (booking_kind,booking_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function bookingTeacherAssignments(): void {
    static $ready=false;
    if($ready)return;
    $pdo=db();
    if($pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='booking_teacher_assignments'")->fetchColumn()){
        $ready=true;
        return;
    }
    $pdo->exec('CREATE TABLE IF NOT EXISTS booking_teacher_assignments (
        booking_id BIGINT UNSIGNED PRIMARY KEY,
        teacher_id BIGINT UNSIGNED NOT NULL,
        CONSTRAINT fk_booking_teacher_override_booking FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE,
        CONSTRAINT fk_booking_teacher_override_teacher FOREIGN KEY (teacher_id) REFERENCES teachers(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $ready=true;
}

function menuTeacherExpression(PDO $pdo): string {
    $hasTeacher=(bool)$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='menus' AND COLUMN_NAME='teacher_id'")->fetchColumn();
    return $hasTeacher?'m.teacher_id':'NULL';
}

function generalBookingRows(bool $deleted=false): array {
    adminBookingTrashTable();
    bookingTeacherAssignments();
    $pdo=db();
    $menuTeacher=menuTeacherExpression($pdo);
    $query="SELECT b.*,m.name AS menu_name,t.name AS teacher_name,a.teacher_id AS assigned_teacher_id,trash.deleted_at
        FROM bookings b JOIN menus m ON m.id=b.menu_id
        LEFT JOIN booking_teacher_assignments a ON a.booking_id=b.id
        LEFT JOIN teachers t ON t.id=COALESCE(a.teacher_id,$menuTeacher)
        LEFT JOIN booking_admin_trash trash ON trash.booking_kind='general' AND trash.booking_id=b.id";
    $query.=' WHERE trash.booking_id IS '.($deleted?'NOT NULL':'NULL');
    $query.=' ORDER BY '.($deleted?'trash.deleted_at DESC, ':'').'b.starts_at DESC,b.id DESC LIMIT 500';
    return $pdo->query($query)->fetchAll();
}

function corporateTeacherOverlap(PDO $pdo,int $teacher,string $start,string $end): bool {
    static $slotsReady=null;
    if($slotsReady===null){
        $slotsReady=(bool)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='corporate_slots'")->fetchColumn();
    }
    if(!$slotsReady)return false;
    $check=$pdo->prepare('SELECT 1 FROM corporate_slots WHERE teacher_id=? AND booked_id IS NOT NULL
        AND starts_at<? AND ends_at>? LIMIT 1');
    $check->execute([$teacher,$end,$start]);
    return (bool)$check->fetchColumn();
}

function assignGeneralBookingTeacher(int $id,int $teacher): void {
    $pdo=db();
    bookingTeacherAssignments();
    $menuTeacher=menuTeacherExpression($pdo);
    bookingLock($pdo);
    try{
        $q=$pdo->prepare("SELECT b.starts_at,b.ends_at,b.status,sp.expires_at,
          $menuTeacher AS menu_teacher_id,COALESCE(a.teacher_id,$menuTeacher) AS current_teacher_id
          FROM bookings b JOIN menus m ON m.id=b.menu_id
          LEFT JOIN booking_teacher_assignments a ON a.booking_id=b.id
          LEFT JOIN stripe_payments sp ON sp.booking_id=b.id WHERE b.id=?");
        $q->execute([$id]);
        $booking=$q->fetch();
        if(!$booking)throw new BookingTeacherAssignmentError('予約が見つかりません',404);
        if($teacher){
            $q=$pdo->prepare('SELECT 1 FROM teachers WHERE id=? AND active=1');
            $q->execute([$teacher]);
            if(!$q->fetchColumn())throw new BookingTeacherAssignmentError('有効な担当講師を選択してください',400);
        }
        $effectiveTeacher=$teacher?:((int)$booking['menu_teacher_id']?:null);
        $now=(new DateTimeImmutable())->format('Y-m-d H:i:s');
        $occupiesSlot=in_array($booking['status'],['confirmed','pending_review'],true)||
            ($booking['status']==='pending_payment'&&$booking['expires_at']>$now);
        if($occupiesSlot&&$booking['ends_at']>$now&&(int)$booking['current_teacher_id']!==(int)$effectiveTeacher){
            $q=$pdo->prepare("SELECT 1 FROM bookings b JOIN menus m ON m.id=b.menu_id
                LEFT JOIN booking_teacher_assignments a ON a.booking_id=b.id
                LEFT JOIN stripe_payments sp ON sp.booking_id=b.id
                WHERE b.id<>? AND b.starts_at<? AND b.ends_at>?
                  AND (b.status IN ('confirmed','pending_review') OR (b.status='pending_payment' AND sp.expires_at>?))
                  AND (? IS NULL OR COALESCE(a.teacher_id,$menuTeacher) IS NULL OR COALESCE(a.teacher_id,$menuTeacher)=?) LIMIT 1");
            $q->execute([$id,$booking['ends_at'],$booking['starts_at'],$now,$effectiveTeacher,$effectiveTeacher]);
            if($q->fetchColumn()||($effectiveTeacher!==null&&corporateTeacherOverlap($pdo,$effectiveTeacher,$booking['starts_at'],$booking['ends_at']))){
                throw new BookingTeacherAssignmentError('この先生の別の予約と重複しています',409);
            }
        }
        if($teacher){
            $pdo->prepare('INSERT INTO booking_teacher_assignments(booking_id,teacher_id) VALUES(?,?)
                ON DUPLICATE KEY UPDATE teacher_id=VALUES(teacher_id)')->execute([$id,$teacher]);
        }else{
            $pdo->prepare('DELETE FROM booking_teacher_assignments WHERE booking_id=?')->execute([$id]);
        }
    }finally{
        bookingUnlock($pdo);
    }
}

function corporateBookingRestoreConflicts(PDO $pdo,int $id): bool {
    $q=$pdo->prepare("SELECT b.campaign_id,b.customer_email FROM corporate_bookings b
        JOIN corporate_slots s ON s.id=b.slot_id
        JOIN booking_admin_trash trash ON trash.booking_kind='tanseisha' AND trash.booking_id=b.id
        WHERE b.id=? AND b.status='confirmed' AND s.ends_at>NOW()");
    $q->execute([$id]);
    $booking=$q->fetch();
    return $booking && corporateHasUpcomingBooking($pdo,(int)$booking['campaign_id'],$booking['customer_email']);
}

function bookingAdminRoute(string $action,string $method): void {
    if($action==='generalBookingList' && $method==='GET'){
        requireAdmin();
        $deleted=($_GET['deleted']??'')==='1';
        jsonOut(['bookings'=>generalBookingRows($deleted),'teachers'=>$deleted?[]:
            db()->query('SELECT id,name FROM teachers WHERE active=1 ORDER BY name,id')->fetchAll()]);
    }
    if($action==='assignBookingTeacher' && $method==='POST'){
        requireAdmin();checkCsrf();
        $input=body();
        $id=filter_var($input['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $teacher=filter_var($input['teacher_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        if(!$id||$teacher===false)fail('予約と担当講師を確認してください');
        try{assignGeneralBookingTeacher($id,$teacher);}
        catch(BookingTeacherAssignmentError $e){fail($e->getMessage(),$e->getCode());}
        jsonOut(['ok'=>true]);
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
        $change=$pdo->prepare($sql);
        if($kind==='tanseisha'){
            bookingLock($pdo);
            try{
                $conflict=$operation==='restore'&&corporateBookingRestoreConflicts($pdo,$id);
                if(!$conflict)$change->execute([$kind,$id]);
            }finally{bookingUnlock($pdo);}
            if($conflict)fail('同じメールアドレスで別の予約が確定しているため、削除を戻せません',409);
        }else{
            $change->execute([$kind,$id]);
        }
        jsonOut(['ok'=>true]);
    }
}
