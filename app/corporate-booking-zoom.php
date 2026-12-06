<?php
declare(strict_types=1);

function corporateZoomBookingTable(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS corporate_booking_zoom (
        booking_id BIGINT UNSIGNED PRIMARY KEY,
        meeting_id VARCHAR(20) CHARACTER SET ascii NULL,
        join_url VARCHAR(2048) NULL,
        creation_attempted TINYINT NOT NULL DEFAULT 0,
        cancelled_at DATETIME NULL,
        retry_at DATETIME NULL,
        last_error VARCHAR(150) NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function corporateZoomBookingStatus(PDO $pdo): array {
    corporateZoomBookingTable($pdo);
    return $pdo->query("SELECT COUNT(z.join_url) AS ready,
        COUNT(*)-COUNT(z.join_url) AS pending, MAX(z.last_error) AS last_error
        FROM corporate_bookings b
        JOIN corporate_campaigns c ON c.id=b.campaign_id AND c.code='tanseisha'
        JOIN corporate_slots s ON s.id=b.slot_id
        LEFT JOIN booking_admin_trash trash ON trash.booking_kind='tanseisha' AND trash.booking_id=b.id
        LEFT JOIN corporate_booking_zoom z ON z.booking_id=b.id
        WHERE b.status='confirmed' AND s.starts_at>NOW() AND trash.booking_id IS NULL")->fetch();
}

function syncCorporateZoomBookings(PDO $pdo,array $env): void {
    if(!zoomConfigured($env))return;
    if(!(int)$pdo->query("SELECT GET_LOCK('hanamaru-corporate-zoom',0)")->fetchColumn())return;
    try{
        $jobs=$pdo->query("SELECT b.id,b.status,s.starts_at,t.name AS teacher_name,
                z.meeting_id,z.creation_attempted
            FROM corporate_bookings b
            JOIN corporate_campaigns c ON c.id=b.campaign_id AND c.code='tanseisha'
            JOIN corporate_slots s ON s.id=b.slot_id
            JOIN teachers t ON t.id=b.teacher_id
            LEFT JOIN booking_admin_trash trash ON trash.booking_kind='tanseisha' AND trash.booking_id=b.id
            LEFT JOIN corporate_booking_zoom z ON z.booking_id=b.id
            WHERE s.starts_at>NOW() AND (z.retry_at IS NULL OR z.retry_at<=NOW())
              AND ((b.status='confirmed' AND trash.booking_id IS NULL AND z.meeting_id IS NULL)
                OR (b.status='cancelled' AND z.creation_attempted=1 AND z.cancelled_at IS NULL))
            ORDER BY s.starts_at,b.id LIMIT 3")->fetchAll();
        if(!$jobs)return;

        $attempt=$pdo->prepare("INSERT INTO corporate_booking_zoom (booking_id,creation_attempted,retry_at)
            VALUES(?,1,NOW()+INTERVAL 2 MINUTE) ON DUPLICATE KEY UPDATE creation_attempted=1,retry_at=VALUES(retry_at)");
        $save=$pdo->prepare('UPDATE corporate_booking_zoom SET meeting_id=?,join_url=?,retry_at=NULL,last_error=NULL WHERE booking_id=?');
        $cancel=$pdo->prepare('UPDATE corporate_booking_zoom SET cancelled_at=NOW(),join_url=NULL,retry_at=NULL,last_error=NULL WHERE booking_id=?');
        $retry=$pdo->prepare("INSERT INTO corporate_booking_zoom (booking_id,retry_at,last_error)
            VALUES(?,NOW()+INTERVAL 2 MINUTE,?) ON DUPLICATE KEY UPDATE retry_at=VALUES(retry_at),last_error=VALUES(last_error),
            creation_attempted=IF(?,0,creation_attempted)");
        $host=corporateZoomHost($pdo,$env);
        try{
            $token=zoomAccessToken($env);
        }catch(RuntimeException $error){
            foreach($jobs as $job)$retry->execute([$job['id'],$error->getMessage(),0]);
            return;
        }

        $deadline=microtime(true)+20;
        foreach($jobs as $job){
            if(microtime(true)>=$deadline)break;
            $id=(int)$job['id'];
            $creating=false;
            try{
                if($job['status']==='cancelled'){
                    $meetingId=$job['meeting_id']??zoomFindBookingMeeting($token,$host,$id)['meeting_id']??null;
                    if($meetingId!==null)zoomDeleteMeeting($token,$meetingId);
                    $cancel->execute([$id]);
                    continue;
                }
                // A failed response does not prove that Zoom rejected the original request.
                $meeting=$job['creation_attempted']?zoomFindBookingMeeting($token,$host,$id):null;
                if($meeting===null){
                    $attempt->execute([$id]);
                    $creating=true;
                    $meeting=zoomCreateMeeting($token,$host,$job['teacher_name'],$job['starts_at'],$id);
                }
                $save->execute([$meeting['meeting_id'],$meeting['join_url'],$id]);
            }catch(RuntimeException $error){
                if($error instanceof PDOException)throw $error;
                $code=$error->getCode();
                $rejected=$creating&&$code>=400&&$code<500&&$code!==408;
                $retry->execute([$id,$error->getMessage(),(int)$rejected]);
            }
        }
    }finally{
        $pdo->query("SELECT RELEASE_LOCK('hanamaru-corporate-zoom')");
    }
}
