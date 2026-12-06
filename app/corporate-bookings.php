<?php
declare(strict_types=1);
// Isolated company-funded pilot. Never calls Stripe and never modifies public menus.
require_once __DIR__.'/corporate-schedule-blocks.php';
final class CorporateBookingConflict extends RuntimeException {}
function corporateCampaign(): array {
    $q=db()->prepare("SELECT * FROM corporate_campaigns WHERE code='tanseisha' LIMIT 1");
    $q->execute();
    $campaign=$q->fetch(PDO::FETCH_ASSOC)?:[];
    if(in_array($campaign['name']??'',['丹青社 セカンドキャリア相談','丹青社 60歳以降のセカンドキャリア相談','丹青社 60代からのセカンドキャリア相談'],true))
        $campaign['name']='丹青社 キャリア相談';
    return $campaign;
}
function corporateAuthorized(array $campaign): bool {
    return $campaign && (int)$campaign['published']===1;
}
function requireCorporateBookingIntake(array $campaign): void {
    if(!corporateAuthorized($campaign))fail('現在は予約を受け付けていません',403);
    if(!corporateBookingIntakeStarted())fail('予約受付の開始前です',403);
}
function corporatePublicationReviewRecorded(int $campaignId): bool {
    $q=db()->prepare('SELECT 1 FROM settings WHERE `key`=?');
    $q->execute(['corporate_publication_review_'.$campaignId]);
    return (bool)$q->fetchColumn();
}
function corporatePublicationBlockers(array $campaign): array {
    if(!$campaign)return ['案件と担当講師を登録してください'];
    $blockers=[];
    if(!corporatePublicationReviewRecorded((int)$campaign['id'])){
        if(setting('CORPORATE_TLS_APPROVED')!=='yes')$blockers[]='SSL接続の確認が未登録です';
        if(setting('CORPORATE_PRIVACY_APPROVED')!=='yes')$blockers[]='個人情報の取り扱いの確認が未登録です';
    }
    if(corporateEmailVerificationRequired()&&!corporateEmailReady())$blockers[]='メール本人確認に必要な送信設定が未完了です';
    $q=db()->prepare('SELECT EXISTS(SELECT 1 FROM corporate_teachers ct JOIN teachers t ON t.id=ct.teacher_id
        WHERE ct.campaign_id=? AND ct.enabled=1 AND t.active=1)');
    $q->execute([$campaign['id']]);
    if(!(int)$q->fetchColumn()){
        $blockers[]='有効な担当講師を1名以上登録してください';
        return $blockers;
    }
    corporateScheduleBlocksTable(db());
    $q=db()->prepare('SELECT s.starts_at,s.ends_at FROM corporate_slots s
        JOIN corporate_teachers ct ON ct.campaign_id=s.campaign_id AND ct.teacher_id=s.teacher_id
        JOIN teachers t ON t.id=ct.teacher_id
        WHERE s.campaign_id=? AND ct.enabled=1 AND t.active=1 AND s.booked_id IS NULL AND s.starts_at>NOW()
          AND NOT EXISTS (SELECT 1 FROM corporate_schedule_blocks bl
            WHERE bl.campaign_id=s.campaign_id AND bl.teacher_id=s.teacher_id
              AND bl.starts_at IN (s.starts_at,CAST(DATE(s.starts_at) AS DATETIME)))');
    $q->execute([$campaign['id']]);
    while($slot=$q->fetch()){
        if(corporateAllowedInterval($slot['starts_at'],$slot['ends_at']))return $blockers;
    }
    $blockers[]='担当講師の今後の空き枠を登録してください';
    return $blockers;
}
require_once __DIR__.'/corporate-policy.php';
function corporateCampaignTeachers(int $campaignId): array {
    $q=db()->prepare("SELECT t.id,t.name,COALESCE(p.summary,'') AS summary,
         COALESCE(p.career,'') AS career,COALESCE(p.qualifications_text,'') AS qualifications_text,
         COALESCE(p.training,'') AS training,COALESCE(p.message,'') AS message,
         COALESCE(p.photo_path,'') AS photo_path,a.teacher_id IS NOT NULL AS has_photo_asset
       FROM corporate_teachers ct JOIN teachers t ON t.id=ct.teacher_id
       LEFT JOIN teacher_profiles p ON p.teacher_id=t.id
       LEFT JOIN teacher_photo_assets a ON a.teacher_id=t.id
       WHERE ct.campaign_id=? AND ct.enabled=1 AND t.active=1
       ORDER BY CASE WHEN REPLACE(REPLACE(t.name,' ',''),'　','')=? THEN 1 ELSE 0 END,t.name");
    $q->execute([$campaignId,'上田晶美']);
    $teachers=$q->fetchAll(PDO::FETCH_ASSOC);

    $q=db()->prepare('SELECT tq.teacher_id,qm.name FROM corporate_teachers ct
       JOIN teacher_qualifications tq ON tq.teacher_id=ct.teacher_id
       JOIN qualification_master qm ON qm.id=tq.qualification_id
       WHERE ct.campaign_id=? AND ct.enabled=1 ORDER BY qm.name');
    $q->execute([$campaignId]);
    $linked=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$linked[$row['teacher_id']][]=$row['name'];

    foreach($teachers as &$teacher){
        $teacher['photo_url']=teacherPortraitUrl((int)$teacher['id'],$teacher['photo_path'],(bool)$teacher['has_photo_asset']);
        $teacher['qualifications']=teacherQualificationLabels($teacher['qualifications_text'],$linked[$teacher['id']]??[]);
        unset($teacher['photo_path'],$teacher['has_photo_asset'],$teacher['qualifications_text']);
    }
    unset($teacher);
    return $teachers;
}
function corporateTeacherName(int $teacher): ?array {
    $q=db()->prepare('SELECT t.id,t.name,COALESCE(p.summary,"") AS summary,COALESCE(p.career,"") AS career,
          COALESCE(p.photo_path,"") AS photo_path
        FROM teachers t LEFT JOIN teacher_profiles p ON p.teacher_id=t.id WHERE t.id=? AND t.active=1 LIMIT 1');
    $q->execute([$teacher]);
    return $q->fetch(PDO::FETCH_ASSOC)?:null;
}
function corporateAvailability(int $campaignId,int $teacherId,string $date): array {
    if(!dateValid($date)||$date<'2026-12-20'||$date>'2027-02-28')return [];
    if($date>='2026-12-28'&&$date<='2027-01-03')return [];
    $until=(new DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
    return array_map(static fn(array $slot): array=>['id'=>$slot['id'],'time'=>$slot['time']],
        corporateOpenSlots($campaignId,$date,$until,$teacherId));
}
function corporateOpenSlots(int $campaignId,string $from,string $until,?int $teacherId=null): array {
    bookingTeacherAssignments();
    $pdo=db();$menuTeacher=menuTeacherExpression($pdo);
    corporateScheduleBlocksTable($pdo);
    $now=(new DateTimeImmutable('now',new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
    $teacherFilter=$teacherId===null?'':' AND s.teacher_id=?';
    $q=$pdo->prepare("SELECT s.id,s.starts_at,s.ends_at,s.teacher_id,t.name AS teacher_name
      FROM corporate_slots s JOIN corporate_teachers ct
        ON ct.campaign_id=s.campaign_id AND ct.teacher_id=s.teacher_id AND ct.enabled=1
      JOIN teachers t ON t.id=s.teacher_id AND t.active=1
      WHERE s.campaign_id=? AND s.starts_at>=? AND s.starts_at<?
      AND s.starts_at>? AND s.booked_id IS NULL
      AND NOT EXISTS (SELECT 1 FROM corporate_schedule_blocks bl
          WHERE bl.campaign_id=s.campaign_id AND bl.teacher_id=s.teacher_id
            AND bl.starts_at IN (s.starts_at,CAST(DATE(s.starts_at) AS DATETIME)))
      AND (SELECT COUNT(*) FROM corporate_slots occupied
          WHERE occupied.campaign_id=s.campaign_id AND occupied.booked_id IS NOT NULL
            AND occupied.starts_at<s.ends_at AND occupied.ends_at>s.starts_at)<CAST(? AS UNSIGNED)
      AND NOT EXISTS (
         SELECT 1 FROM bookings b JOIN menus m ON m.id=b.menu_id
         LEFT JOIN booking_teacher_assignments ba ON ba.booking_id=b.id
         LEFT JOIN stripe_payments sp ON sp.booking_id=b.id
         WHERE COALESCE(ba.teacher_id,$menuTeacher)=s.teacher_id AND
           (b.status IN ('confirmed','pending_review') OR
             (b.status='pending_payment' AND sp.expires_at>NOW()))
           AND b.starts_at<s.ends_at AND b.ends_at>s.starts_at
       ) $teacherFilter ORDER BY s.starts_at,t.name,s.id");
    $params=[$campaignId,$from.' 00:00:00',$until.' 00:00:00',$now,corporateMeetingCapacity()];
    if($teacherId!==null)$params[]=$teacherId;
    $q->execute($params);
    $available=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $slot){
        if(corporateAllowedInterval($slot['starts_at'],$slot['ends_at'])){
            $available[]=['id'=>$slot['id'],'time'=>substr($slot['starts_at'],11,5),
                'date'=>substr($slot['starts_at'],0,10),'teacher_id'=>(int)$slot['teacher_id'],'teacher_name'=>$slot['teacher_name']];
        }
    }
    return $available;
}
function corporateBookingRows(int $campaignId,?bool $deleted=null): array {
    $query='SELECT b.id,b.customer_name,b.customer_email,b.customer_phone,b.status,
        s.starts_at,s.ends_at,t.name AS teacher_name';
    $from=' FROM corporate_bookings b JOIN corporate_slots s ON s.id=b.slot_id JOIN teachers t ON t.id=b.teacher_id';
    if($deleted===null){
        $query.=$from.' WHERE b.campaign_id=? ORDER BY s.starts_at,b.id';
    }else{
        adminBookingTrashTable();
        $query.=',trash.deleted_at'.$from."
            LEFT JOIN booking_admin_trash trash ON trash.booking_kind='tanseisha' AND trash.booking_id=b.id
            WHERE b.campaign_id=? AND trash.booking_id IS ".($deleted?'NOT NULL':'NULL');
        $query.=' ORDER BY '.($deleted?'trash.deleted_at DESC, ':'').'s.starts_at DESC,b.id DESC LIMIT 500';
    }
    $q=db()->prepare($query);
    $q->execute([$campaignId]);
    return $q->fetchAll();
}
function corporateHasUpcomingBooking(PDO $pdo,int $campaignId,string $email): bool {
    $q=$pdo->prepare("SELECT 1 FROM corporate_bookings b JOIN corporate_slots s ON s.id=b.slot_id
        LEFT JOIN booking_admin_trash trash ON trash.booking_kind='tanseisha' AND trash.booking_id=b.id
        WHERE b.campaign_id=? AND b.customer_email=? AND b.status='confirmed'
          AND s.ends_at>NOW() AND trash.booking_id IS NULL LIMIT 1");
    $q->execute([$campaignId,$email]);
    return $q->fetchColumn()!==false;
}
function corporateRoute(string $action,string $method): void {
    if($action==='corporateBookingList' && $method==='GET'){
        requireAdmin();
        $campaign=corporateCampaign();
        jsonOut(['bookings'=>$campaign?corporateBookingRows((int)$campaign['id'],($_GET['deleted']??'')==='1'):[]]);
    }
    if($action==='corporateRoster' && $method==='GET'){
        requireMasterAdmin();
        $campaign=corporateCampaign();
        $rows=[];
        if($campaign){
            $q=db()->prepare('SELECT id,email,display_name,active FROM corporate_invitees WHERE campaign_id=? ORDER BY id DESC LIMIT 400');
            $q->execute([(int)$campaign['id']]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        }
        jsonOut(['roster'=>$rows,'required'=>(int)($campaign['roster_required']??0)===1,
            'campaign_ready'=>(bool)$campaign]);
    }
    if($action==='corporateRosterImport' && $method==='POST'){
        requireMasterAdmin();checkCsrf();$v=body();
        $campaign=corporateCampaign();if(!$campaign)fail('先に企業案件を作成してください');
        $text=trim((string)($v['entries']??''));
        if($text===''||strlen($text)>50000)fail('名簿の入力は50KB以内で指定してください');
        $lines=preg_split('/\\r\\n|\\n|\\r/',$text);
        if(count($lines)>300)fail('1回の登録は300行までです');
        $users=[];$errors=[];
        foreach($lines as $i=>$line){
            if(trim($line)==='')continue;
            $cells=str_getcsv(trim($line));
            if(count($cells)<1||count($cells)>2){$errors[]=$i+1;continue;}
            // One row: email OR email,name. Never need to expose the roster to the public.
            $email=strtolower(trim((string)$cells[0]));
            $name=isset($cells[1])?trim((string)$cells[1]):'';
            if(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>254||mb_strlen($name)>100){$errors[]=$i+1;continue;}
            $users[$email]=$name;
        }
        if($errors)fail('形式を確認してください（行番号：'.implode(',',array_slice($errors,0,20)).'）。1行につきメールアドレス,氏名（任意）で入力します');
        if(!$users)fail('登録対象がありません');
        $stmt=db()->prepare('INSERT INTO corporate_invitees(campaign_id,email,display_name,active) VALUES(?,?,?,1)
             ON DUPLICATE KEY UPDATE display_name=VALUES(display_name),active=1');
        $db=db();$db->beginTransaction();
        try{
            foreach($users as $email=>$name)$stmt->execute([(int)$campaign['id'],$email,$name?:null]);
            $db->commit();
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
        jsonOut(['ok'=>true,'processed'=>count($users)]);
    }
    if($action==='corporateRosterStatus' && $method==='POST'){
        requireMasterAdmin();checkCsrf();$v=body();$campaign=corporateCampaign();
        if(!$campaign)fail('企業案件がありません');
        $id=(int)($v['id']??0);$active=!empty($v['active'])?1:0;
        if($id<1)fail('対象が不正です');
        $q=db()->prepare('UPDATE corporate_invitees SET active=? WHERE id=? AND campaign_id=?');
        $q->execute([$active,$id,(int)$campaign['id']]);
        jsonOut(['ok'=>true]);
    }
    if($action==='corporateRosterEnforcement' && $method==='POST'){
        requireMasterAdmin();checkCsrf();$v=body();$campaign=corporateCampaign();
        if(!$campaign)fail('企業案件がありません');
        $required=!empty($v['required'])?1:0;
        if($required===1){
            $q=db()->prepare('SELECT COUNT(*) FROM corporate_invitees WHERE campaign_id=? AND active=1');
            $q->execute([(int)$campaign['id']]);
            if((int)$q->fetchColumn()===0)fail('事前名簿が空です。先にメールアドレスを登録してください');
        }
        $q=db()->prepare('UPDATE corporate_campaigns SET roster_required=? WHERE id=?');
        $q->execute([$required,(int)$campaign['id']]);
        jsonOut(['ok'=>true,'required'=>(bool)$required]);
    }
    if($action==='corporateAccess' && $method==='POST'){
        checkCsrf();$v=body();$campaign=corporateCampaign();
        requireCorporateBookingIntake($campaign);
        $name=trim((string)($v['name']??''));
        $email=strtolower(trim((string)($v['email']??'')));
        $phone=trim((string)($v['phone']??''));
        if(mb_strlen($name)<1||mb_strlen($name)>100||!filter_var($email,FILTER_VALIDATE_EMAIL)||
           strlen($email)>254||strlen($phone)>40)fail('氏名・メールアドレス・会社携帯番号をご確認ください');
        if(empty($v['consent']))fail('個人情報の利用目的への同意が必要です');
        if(!corporateEmailVerified($campaign,$email))fail('メールアドレスの確認が必要です',403);
        if((int)($campaign['roster_required']??0)===1){
            $check=db()->prepare('SELECT id FROM corporate_invitees WHERE campaign_id=? AND email=? AND active=1 LIMIT 1');
            $check->execute([(int)$campaign['id'],$email]);
            if(!$check->fetchColumn())fail('このメールアドレスでは受付できません。ご案内されたメールアドレスをご確認ください',403);
        }
        // An email address identifies the customer record, but is not proof of ownership.
        // Store it only for the active company campaign; never expose records by email lookup.
        $q=db()->prepare('INSERT IGNORE INTO corporate_customers
           (campaign_id,email,name,phone) VALUES(?,?,?,?)');
        $q->execute([$campaign['id'],$email,$name,$phone]);
        $q=db()->prepare('SELECT id FROM corporate_customers WHERE campaign_id=? AND email=?');
        $q->execute([$campaign['id'],$email]);
        $_SESSION['corporate_customer_id']=(int)$q->fetchColumn();
        $_SESSION['corporate_campaign_id']=(int)$campaign['id'];
        $_SESSION['corporate_customer_email']=$email;
        jsonOut(['ok'=>true,'campaign_name'=>$campaign['name'],
            'teachers'=>corporateCampaignTeachers((int)$campaign['id'])]);
    }
    if($action==='corporatePortrait' && $method==='GET'){
        $campaign=corporateCampaign();
        if(!$campaign||(int)$campaign['published']!==1){http_response_code(404);exit;}
        $teacher=(int)($_GET['teacher_id']??0);
        $q=db()->prepare('SELECT a.mime,a.image_bytes FROM corporate_teachers ct
          JOIN teachers t ON t.id=ct.teacher_id AND t.active=1
          JOIN teacher_photo_assets a ON a.teacher_id=ct.teacher_id WHERE ct.campaign_id=? AND ct.teacher_id=? AND ct.enabled=1 LIMIT 1');
        $q->execute([$campaign['id'],$teacher]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row){http_response_code(404);exit;}
        header('Content-Type: '.$row['mime']);header('X-Content-Type-Options: nosniff');header('Cache-Control: public,max-age=3600');
        echo $row['image_bytes'];exit;
    }
    if($action==='corporateAvailabilityOverview' && $method==='GET'){
        header('Cache-Control: no-store');
        $campaign=corporateCampaign();
        requireCorporateBookingIntake($campaign);
        $month=(string)($_GET['month']??'');
        if(!dateValid($month.'-01'))fail('月を選択してください');
        $start=new DateTimeImmutable($month.'-01');
        $end=new DateTimeImmutable($campaign['ends_on']);
        $from=max($start->format('Y-m-d'),$campaign['starts_on']);
        $until=min($start->modify('+1 month')->format('Y-m-d'),$end->modify('+1 day')->format('Y-m-d'));
        jsonOut(['slots'=>$from<$until?corporateOpenSlots((int)$campaign['id'],$from,$until):[]]);
    }
    if($action==='corporateAvailability' && $method==='POST'){
        checkCsrf();$v=body();$campaign=corporateCampaign();
        requireCorporateBookingIntake($campaign);
        $teacher=(int)($v['teacher_id']??0);$date=(string)($v['date']??'');
        $q=db()->prepare('SELECT COUNT(*) FROM corporate_teachers WHERE campaign_id=? AND teacher_id=? AND enabled=1');
        $q->execute([$campaign['id'],$teacher]);if(!$q->fetchColumn())fail('この先生は対象外です',403);
        jsonOut(['slots'=>corporateAvailability((int)$campaign['id'],$teacher,$date)]);
    }
    if($action==='corporateBook' && $method==='POST'){
        checkCsrf();$v=body();$campaign=corporateCampaign();
        requireCorporateBookingIntake($campaign);
        if(time()-(int)($_SESSION['last_corporate_booking_at']??0)<60)fail('続けて予約する場合は1分後に再試行してください',429);
        $name=trim((string)($v['name']??''));$email=strtolower(trim((string)($v['email']??'')));
        $phone=trim((string)($v['phone']??''));
        if(mb_strlen($name)<1||mb_strlen($name)>100||!filter_var($email,FILTER_VALIDATE_EMAIL)||
           strlen($email)>254||strlen($phone)>40)fail('お客様情報を確認してください');
        if(empty($v['consent']))fail('個人情報の利用目的への同意が必要です');
        if(!corporateEmailVerified($campaign,$email))fail('メールアドレスの確認が必要です',403);
        if((int)($campaign['roster_required']??0)===1){
            $check=db()->prepare('SELECT id FROM corporate_invitees WHERE campaign_id=? AND email=? AND active=1 LIMIT 1');
            $check->execute([(int)$campaign['id'],$email]);
            if(!$check->fetchColumn())fail('事前名簿に登録されたメールアドレスをご確認ください',403);
        }
        $customerId=(int)($_SESSION['corporate_customer_id']??0);
        if($customerId<1||(int)($_SESSION['corporate_campaign_id']??0)!==(int)$campaign['id']
           ||($_SESSION['corporate_customer_email']??'')!==$email)
           fail('先にお客様情報を登録してください',401);
        $slotId=(int)($v['slot_id']??0);$teacher=(int)($v['teacher_id']??0);
        bookingTeacherAssignments();
        $pdo=db();$menuTeacher=menuTeacherExpression($pdo);corporateBookingMailTable($pdo);
        corporateScheduleBlocksTable($pdo);
        adminBookingTrashTable();
        bookingLock($pdo);$pdo->beginTransaction();
        try{
            $q=$pdo->prepare('SELECT s.id,s.teacher_id,s.starts_at,s.ends_at,s.booked_id
              FROM corporate_slots s JOIN corporate_teachers ct
              ON ct.campaign_id=s.campaign_id AND ct.teacher_id=s.teacher_id AND ct.enabled=1
              WHERE s.id=? AND s.campaign_id=? AND s.teacher_id=? FOR UPDATE');
            $q->execute([$slotId,$campaign['id'],$teacher]);$slot=$q->fetch(PDO::FETCH_ASSOC);
            if(!$slot||$slot['booked_id']!==null){throw new CorporateBookingConflict('この時間はすでに予約されています');}
            $now=(new DateTimeImmutable('now',new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
            if($slot['starts_at']<=$now||
               !corporateAllowedInterval($slot['starts_at'],$slot['ends_at'])){
                throw new CorporateBookingConflict('この時間は受付できません');
            }
            $blocks=corporateScheduleBlocks($pdo,(int)$campaign['id'],$teacher);
            if(corporateSlotIsBlocked($slot['starts_at'],$blocks)){
                throw new CorporateBookingConflict('この時間は受付を停止しました。別の枠をお選びください');
            }
            $occupied=$pdo->prepare('SELECT COUNT(*) FROM corporate_slots
                WHERE campaign_id=? AND booked_id IS NOT NULL AND starts_at<? AND ends_at>?');
            $occupied->execute([$campaign['id'],$slot['ends_at'],$slot['starts_at']]);
            if((int)$occupied->fetchColumn()>=corporateMeetingCapacity()){
                throw new CorporateBookingConflict('この時間は満席です。別の枠をお選びください');
            }
            // The same instructor may also be assigned to general paid consultations.
            $conflict=$pdo->prepare("SELECT COUNT(*) FROM bookings b JOIN menus m ON m.id=b.menu_id
              LEFT JOIN booking_teacher_assignments ba ON ba.booking_id=b.id
              LEFT JOIN stripe_payments sp ON sp.booking_id=b.id
              WHERE COALESCE(ba.teacher_id,$menuTeacher)=? AND
                (b.status IN ('confirmed','pending_review') OR
                 (b.status='pending_payment' AND sp.expires_at>NOW()))
                AND b.starts_at<? AND b.ends_at>?");
            $conflict->execute([$teacher,$slot['ends_at'],$slot['starts_at']]);
            if((int)$conflict->fetchColumn()>0){throw new CorporateBookingConflict('先生の別の予約と重複しています');}
            if(corporateHasUpcomingBooking($pdo,(int)$campaign['id'],$email)){
                throw new CorporateBookingConflict('このメールアドレスでは既に予約があります。変更は事務局へご連絡ください');
            }
            $insert=$pdo->prepare('INSERT INTO corporate_bookings
              (campaign_id,slot_id,teacher_id,customer_id,customer_name,customer_email,customer_phone)
              VALUES(?,?,?,?,?,?,?)');
            $insert->execute([$campaign['id'],$slotId,$teacher,$customerId,$name,$email,$phone]);
            $id=(int)$pdo->lastInsertId();
            $pdo->prepare('UPDATE corporate_slots SET booked_id=? WHERE id=? AND booked_id IS NULL')->execute([$id,$slotId]);
            corporateBookingMailQueue($pdo,$id,'confirmed');
            $pdo->commit();$_SESSION['last_corporate_booking_at']=time();
            bookingUnlock($pdo);
            jsonOut(['ok'=>true,'booking_id'=>$id,'date'=>substr($slot['starts_at'],0,10),'time'=>substr($slot['starts_at'],11,5),
                'confirmation_email_queued'=>corporateEmailReady()]);
        }catch(CorporateBookingConflict $e){
            if($pdo->inTransaction())$pdo->rollBack();
            bookingUnlock($pdo);
            fail($e->getMessage(),409);
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();bookingUnlock($pdo);throw $e;}
    }
    if($action==='corporateInvoiceCsv' && $method==='GET'){
        requireAdmin();
        $campaign=corporateCampaign();
        if(!$campaign)fail('企業案件は未設定です',404);
        $month=trim((string)($_GET['month']??''));
        if($month!=='' && !preg_match('/^20\d{2}-(?:0[1-9]|1[0-2])$/D',$month))
            fail('請求対象月はYYYY-MM形式で指定してください');
        $sql='SELECT b.id AS booking_id,s.starts_at,t.name AS teacher_name
            FROM corporate_bookings b
            JOIN corporate_slots s ON s.id=b.slot_id
            JOIN teachers t ON t.id=b.teacher_id
            WHERE b.campaign_id=? AND b.status="completed"';
        $args=[(int)$campaign['id']];
        if($month!==''){
            $sql.=' AND s.starts_at>=? AND s.starts_at<?';
            $begin=new DateTimeImmutable($month.'-01');
            $args[]=$begin->format('Y-m-d H:i:s');
            $args[]=$begin->modify('+1 month')->format('Y-m-d H:i:s');
        }
        $sql.=' ORDER BY s.starts_at,b.id';
        $q=db()->prepare($sql);$q->execute($args);
        $items=$q->fetchAll(PDO::FETCH_ASSOC);
        $unit=(int)$campaign['unit_price'];
        $out=fopen('php://temp','w+');
        fwrite($out,"\xEF\xBB\xBF"); // UTF-8 BOM for Excel
        fputcsv($out,['予約ID','相談日','相談開始時刻','担当講師','実施件数','単価（円）','金額（円）']);
        foreach($items as $item){
            $teacher=(string)$item['teacher_name'];
            if(preg_match('/^[\s]*[=+\-@]/u',$teacher))$teacher="'".$teacher;
            fputcsv($out,[(int)$item['booking_id'],substr($item['starts_at'],0,10),
                substr($item['starts_at'],11,5),$teacher,1,$unit,$unit]);
        }
        fputcsv($out,['合計','','','',count($items),'',count($items)*$unit]);
        rewind($out);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="tanseisha-invoice-'.$month.'.csv"');
        header('Cache-Control: no-store');
        fpassthru($out);fclose($out);exit;
    }
    if($action==='corporateAdmin' && $method==='GET'){
        requireAdmin();$campaign=corporateCampaign();
        $teachers=db()->query('SELECT id,name,active FROM teachers ORDER BY name')->fetchAll();
        $assigned=[];$slots=[];$bookings=[];$counts=[];
        if($campaign){
          $q=db()->prepare('SELECT teacher_id FROM corporate_teachers WHERE campaign_id=? AND enabled=1');
          $q->execute([$campaign['id']]);$assigned=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
          corporateScheduleBlocksTable(db());
          $q=db()->prepare('SELECT s.id,s.teacher_id,t.name AS teacher_name,s.starts_at,s.ends_at,s.booked_id,
             EXISTS (SELECT 1 FROM corporate_schedule_blocks bl
               WHERE bl.campaign_id=s.campaign_id AND bl.teacher_id=s.teacher_id
                 AND bl.starts_at IN (s.starts_at,CAST(DATE(s.starts_at) AS DATETIME))) AS blocked
             FROM corporate_slots s JOIN teachers t ON t.id=s.teacher_id WHERE s.campaign_id=? ORDER BY s.starts_at,t.name');
          $q->execute([$campaign['id']]);$slots=$q->fetchAll();
          foreach($slots as &$slot){
            $slot['outside_hours']=!corporateAllowedInterval($slot['starts_at'],$slot['ends_at']);
          }
          unset($slot);
          $bookings=corporateBookingRows((int)$campaign['id']);
          foreach(['confirmed','completed','cancelled','no_show'] as $status){
            $counts[$status]=count(array_filter($bookings,static fn($x)=>$x['status']===$status));
          }
        }
        jsonOut(['campaign'=>$campaign?[
           'name'=>$campaign['name'],'published'=>(bool)$campaign['published'],'unit_price'=>(int)$campaign['unit_price'],
           'starts_on'=>$campaign['starts_on'],'ends_on'=>$campaign['ends_on']]:null,
           'teachers'=>$teachers,'assigned'=>$assigned,'slots'=>$slots,'bookings'=>$bookings,
           'publication_blockers'=>corporateAuthorized($campaign)?[]:corporatePublicationBlockers($campaign),
           'intake_started'=>corporateBookingIntakeStarted(),
           'intake_opens_on'=>CORPORATE_BOOKING_OPENS_ON,
           'publication_review_required'=>$campaign && !corporatePublicationReviewRecorded((int)$campaign['id']) &&
               (setting('CORPORATE_TLS_APPROVED')!=='yes'||setting('CORPORATE_PRIVACY_APPROVED')!=='yes'),
           'can_manage_publication'=>isMasterAdmin(),
           'slot_times'=>$campaign?corporateSlotTimes($campaign['starts_on'],$campaign['ends_on']):[],
           'counts'=>$counts,'completed_total_jpy'=>($counts['completed']??0)*(int)$campaign['unit_price']]);
    }
    if($action==='corporateSetup' && $method==='POST'){
        requireMasterAdmin();checkCsrf();$v=body();
        $name=trim((string)($v['name']??'丹青社 キャリア相談'));
        if(mb_strlen($name)<2||mb_strlen($name)>150)fail('案件名を確認してください');
        $ids=$v['teacher_ids']??[];
        if(!is_array($ids)||count($ids)>10||count($ids)!==count(array_unique($ids)))fail('講師は最大10名選択してください');
        $ids=array_values(array_unique(array_map('intval',$ids)));
        if(count($ids)>0){
          $marks=implode(',',array_fill(0,count($ids),'?'));
          $q=db()->prepare("SELECT COUNT(*) FROM teachers WHERE id IN ($marks) AND active=1");$q->execute($ids);
          if((int)$q->fetchColumn()!==count($ids))fail('先生の登録状態を確認してください');
        }
        $pdo=db();$pdo->beginTransaction();
        try{
          $campaign=corporateCampaign();
          if(!$campaign){
            $pdo->prepare('INSERT INTO corporate_campaigns(code,name,access_code_hash,starts_on,ends_on,unit_price,published)
              VALUES("tanseisha",?,?, "2026-12-20","2027-02-28",8000,0)')
              ->execute([$name,password_hash(bin2hex(random_bytes(32)),PASSWORD_DEFAULT)]);
            $campaign=corporateCampaign();
          }else{
            $pdo->prepare('UPDATE corporate_campaigns SET name=? WHERE id=?')
              ->execute([$name,$campaign['id']]);
          }
          $pdo->prepare('UPDATE corporate_teachers SET enabled=0 WHERE campaign_id=?')->execute([$campaign['id']]);
          foreach($ids as $id){
             $pdo->prepare('INSERT INTO corporate_teachers(campaign_id,teacher_id,enabled) VALUES(?,?,1)
               ON DUPLICATE KEY UPDATE enabled=1')->execute([$campaign['id'],$id]);
          }
          $pdo->commit();jsonOut(['ok'=>true]);
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
    if($action==='corporatePublicationReview' && $method==='POST'){
        requireMasterAdmin();checkCsrf();
        $campaign=corporateCampaign();
        if(!$campaign)fail('先に案件を登録してください');
        if(($_SERVER['HTTPS']??'')!=='on')fail('HTTPSで管理画面を開いてください',409);
        if((body()['privacy_confirmed']??false)!==true)fail('個人情報の取り扱いを確認してください');
        $q=db()->prepare('INSERT INTO settings (`key`,`value`) VALUES (?,NOW()) ON DUPLICATE KEY UPDATE `value`=NOW()');
        $q->execute(['corporate_publication_review_'.(int)$campaign['id']]);
        jsonOut(['ok'=>true]);
    }
    if($action==='corporatePublish' && $method==='POST'){
        requireMasterAdmin();checkCsrf();$v=body();$campaign=corporateCampaign();
        if(!$campaign)fail('先に案件と講師を登録してください');
        $publish=!empty($v['published'])?1:0;
        if($publish){
          $blockers=corporatePublicationBlockers($campaign);
          if($blockers)fail(implode('。',$blockers),409);
        }
        db()->prepare('UPDATE corporate_campaigns SET published=? WHERE id=?')->execute([$publish,$campaign['id']]);
        jsonOut(['ok'=>true]);
    }
    if($action==='corporateGenerateSlots' && $method==='POST'){
        requireAdmin();checkCsrf();$v=body();$campaign=corporateCampaign();if(!$campaign)fail('先に案件を登録してください');
        $from=(string)($v['from']??'');
        $until=(string)($v['until']??'')?:$from;
        if(!dateValid($from)||!dateValid($until)||$from>$until||
           $from<$campaign['starts_on']||$until>$campaign['ends_on'])fail('案件期間内で登録日を選択してください');
        $teachers=$v['teacher_ids']??[$v['teacher_id']??0];
        if(!is_array($teachers)||!$teachers||count($teachers)>10)fail('対象の先生を選んでください');
        foreach($teachers as $teacher){
            if(filter_var($teacher,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])===false)fail('対象の先生を選んでください');
        }
        $teachers=array_values(array_unique(array_map('intval',$teachers)));
        $hours=null;
        if(($v['all_hours']??false)!==true){
            $selected=$v['hours']??[];
            if(!is_array($selected)||!$selected||count($selected)>12)fail('時間枠を選択してください');
            foreach($selected as $hour){
                if(filter_var($hour,FILTER_VALIDATE_INT,['options'=>['min_range'=>8,'max_range'=>19]])===false)fail('時間枠を選択してください');
            }
            $hours=array_values(array_unique(array_map('intval',$selected)));
        }
        $plan=corporateSlotTimes($from,$until,$hours);
        $pdo=db();$pdo->beginTransaction();$created=0;$total=0;
        try{
            $markers=implode(',',array_fill(0,count($teachers),'?'));
            $q=$pdo->prepare("SELECT COUNT(*) FROM corporate_teachers ct JOIN teachers t ON t.id=ct.teacher_id
                WHERE ct.campaign_id=? AND ct.enabled=1 AND t.active=1 AND t.id IN ($markers)");
            $q->execute([$campaign['id'],...$teachers]);
            if((int)$q->fetchColumn()!==count($teachers)){
                $pdo->rollBack();
                fail('案件で有効な担当講師を選択してください');
            }
            $create=$pdo->prepare('INSERT IGNORE INTO corporate_slots(campaign_id,teacher_id,starts_at,ends_at) VALUES(?,?,?,?)');
            foreach($plan as $date=>$slots){
                foreach($slots as $slot){
                    $start=$date.' '.$slot['time'].':00';
                    $end=sprintf('%s %02d:00:00',$date,$slot['id']+1);
                    foreach($teachers as $teacher){
                        $create->execute([$campaign['id'],$teacher,$start,$end]);
                        $created+=$create->rowCount();
                        $total++;
                    }
                }
            }
            $pdo->commit();
        }catch(Throwable $e){
            if($pdo->inTransaction())$pdo->rollBack();
            throw $e;
        }
        jsonOut(['ok'=>true,'created'=>$created,'existing'=>$total-$created]);
    }
    if($action==='corporateSlotDelete' && $method==='POST'){
        requireAdmin();checkCsrf();$v=body();$campaign=corporateCampaign();
        if(!$campaign)fail('案件がありません',404);
        $slot=(int)($v['id']??0);if($slot<1)fail('枠が不正です');
        $q=db()->prepare('DELETE FROM corporate_slots WHERE id=? AND campaign_id=? AND booked_id IS NULL');
        $q->execute([$slot,$campaign['id']]);
        if($q->rowCount()!==1)fail('予約済み、または存在しない枠は削除できません',409);
        jsonOut(['ok'=>true]);
    }
    if($action==='corporateBookingStatus' && $method==='POST'){
       requireAdmin();checkCsrf();$v=body();
       $id=(int)($v['id']??0);$status=(string)($v['status']??'');
       if($id<1||!in_array($status,['confirmed','completed','cancelled','no_show'],true))fail('予約状態が不正です');
       $pdo=db();
       if($status==='cancelled')corporateBookingMailTable($pdo);
       $pdo->beginTransaction();
       try{
          $q=$pdo->prepare('SELECT b.status,b.slot_id,s.ends_at FROM corporate_bookings b
               JOIN corporate_slots s ON s.id=b.slot_id WHERE b.id=? FOR UPDATE');
          $q->execute([$id]);$current=$q->fetch();
          if(!$current){$pdo->rollBack();fail('予約がありません',404);}
          if(in_array($status,['completed','no_show'],true)){
              $now=(new DateTimeImmutable('now',new DateTimeZone('Asia/Tokyo')))->format('Y-m-d H:i:s');
              if($current['ends_at']>$now){
                  $pdo->rollBack();fail('相談時間が終了するまでは実施済み・欠席に変更できません',409);
              }
          }
          if($current['status']==='completed' && $status!=='completed'){$pdo->rollBack();fail('請求確定済みの予約は変更できません');}
          if($current['status']==='cancelled'&&$status!=='cancelled'){$pdo->rollBack();fail('取消済みの予約は新規で取り直してください');}
          $pdo->prepare('UPDATE corporate_bookings SET status=?,completed_at=IF(?="completed",NOW(),NULL) WHERE id=?')
            ->execute([$status,$status,$id]);
          if($status==='cancelled')$pdo->prepare('UPDATE corporate_slots SET booked_id=NULL WHERE id=? AND booked_id=?')
            ->execute([$current['slot_id'],$id]);
          $newCancellation=$status==='cancelled'&&$current['status']!=='cancelled';
          if($newCancellation)corporateBookingMailQueue($pdo,$id,'cancelled');
          $pdo->commit();
       }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
       jsonOut(['ok'=>true,'cancellation_email_queued'=>$newCancellation,'notification_email_ready'=>corporateEmailReady()]);
    }
}
