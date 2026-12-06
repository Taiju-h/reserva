<?php
declare(strict_types=1);
require_once __DIR__.'/instructor-auth.php';

function instructorSlots(int $campaignId,int $teacherId): array {
    $q=db()->prepare('SELECT s.id,s.starts_at,s.ends_at,
       IF(s.booked_id IS NULL,"空き","予約済み") AS state
       FROM corporate_slots s JOIN corporate_teachers ct ON ct.campaign_id=s.campaign_id
          AND ct.teacher_id=s.teacher_id AND ct.enabled=1
       WHERE s.campaign_id=? AND s.teacher_id=? AND s.starts_at>=NOW()
       ORDER BY s.starts_at LIMIT 1200');
    $q->execute([$campaignId,$teacherId]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}
function instructorAssigned(array $campaign,int $teacherId): bool {
    if(!$campaign)return false;
    $q=db()->prepare('SELECT 1 FROM corporate_teachers WHERE campaign_id=? AND teacher_id=? AND enabled=1');
    $q->execute([$campaign['id'],$teacherId]);
    return (bool)$q->fetchColumn();
}
function instructorScheduleSet(int $campaignId,int $teacherId,string $date,string $time,bool $open,bool $newOnly=false): int {
    $pdo=db();
    corporateScheduleBlocksTable($pdo);
    $start=$date.' '.($time===''?'00:00':$time).':00';
    $created=0;
    bookingLock($pdo);
    try{
        $pdo->beginTransaction();
        if($time!==''){
            $q=$pdo->prepare('SELECT booked_id FROM corporate_slots
                WHERE campaign_id=? AND teacher_id=? AND starts_at=? FOR UPDATE');
            $q->execute([$campaignId,$teacherId,$start]);
            $slot=$q->fetch();
            if($slot&&$slot['booked_id']!==null){
                throw new CorporateBookingConflict('予約済みの枠は変更できません');
            }
            if($open){
                $blocks=corporateScheduleBlocks($pdo,$campaignId,$teacherId);
                if(isset($blocks[$date.' 00:00:00'])){
                    throw new CorporateBookingConflict('この日の受付停止を解除してから追加してください');
                }
                if($newOnly&&$slot&&!isset($blocks[$start])){
                    throw new CorporateBookingConflict('登録済みの枠と重複しています');
                }
                if(!$slot){
                    $end=(new DateTimeImmutable($start,new DateTimeZone('Asia/Tokyo')))->modify('+1 hour')->format('Y-m-d H:i:s');
                    $overlap=$pdo->prepare('SELECT 1 FROM corporate_slots
                        WHERE teacher_id=? AND starts_at<? AND ends_at>? LIMIT 1');
                    $overlap->execute([$teacherId,$end,$start]);
                    if($overlap->fetchColumn()){
                        throw new CorporateBookingConflict('登録済みの枠と重複しています');
                    }
                    $q=$pdo->prepare('INSERT INTO corporate_slots(campaign_id,teacher_id,starts_at,ends_at)
                        VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE id=id');
                    $q->execute([$campaignId,$teacherId,$start,$end]);
                    $created=$q->rowCount();
                }
            }
        }
        $sql=$open?'DELETE FROM corporate_schedule_blocks WHERE campaign_id=? AND teacher_id=? AND starts_at=?':
            'INSERT INTO corporate_schedule_blocks(campaign_id,teacher_id,starts_at) VALUES(?,?,?)
                ON DUPLICATE KEY UPDATE starts_at=VALUES(starts_at)';
        $pdo->prepare($sql)->execute([$campaignId,$teacherId,$start]);
        $pdo->commit();
    }catch(Throwable $e){
        if($pdo->inTransaction())$pdo->rollBack();
        throw $e;
    }finally{
        bookingUnlock($pdo);
    }
    return $created;
}
function instructorProfileRoute(string $action,string $method): void {
    $actions=['instructorProfile'=>'GET','instructorProfilePhoto'=>'GET',
        'instructorProfileSave'=>'POST','instructorProfilePhotoUpload'=>'POST'];
    if(($actions[$action]??null)!==$method)return;

    $teacher=instructorRequire();
    $id=(int)$teacher['teacher_id'];
    if(!instructorAssigned(corporateCampaign(),$id))fail('この案件の担当講師に指定されていません',403);
    if($method==='POST')checkCsrf();

    if($action==='instructorProfileSave'){
        $fields=teacherPublicProfileFields();
        $values=body();
        if(array_diff_key($fields,$values))fail('プロフィールの入力内容をご確認ください');
        saveTeacherProfileFields($id,$values,$fields);
        jsonOut(['ok'=>true]);
    }
    if($action==='instructorProfilePhotoUpload'){
        saveTeacherProfilePhotoUpload($id);
        jsonOut(['ok'=>true]);
    }
    if($action==='instructorProfilePhoto'){
        $q=db()->prepare('SELECT mime,image_bytes FROM teacher_photo_assets WHERE teacher_id=?');
        $q->execute([$id]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if(!$row){http_response_code(404);exit;}
        header('Content-Type: '.$row['mime']);
        header('X-Content-Type-Options: nosniff');
        echo $row['image_bytes'];
        exit;
    }

    $q=db()->prepare('SELECT p.summary,p.career,p.qualifications_text,p.training,p.message,p.photo_path,
        a.teacher_id IS NOT NULL AS has_photo_asset
        FROM teachers t LEFT JOIN teacher_profiles p ON p.teacher_id=t.id
        LEFT JOIN teacher_photo_assets a ON a.teacher_id=t.id WHERE t.id=?');
    $q->execute([$id]);
    $profile=$q->fetch(PDO::FETCH_ASSOC)?:[];
    $path=(string)($profile['photo_path']??'');
    $photoUrl=!empty($profile['has_photo_asset'])?'/?action=instructorProfilePhoto':
        teacherPortraitUrl($id,$path,false);
    $q=db()->prepare('SELECT qm.name FROM teacher_qualifications tq
        JOIN qualification_master qm ON qm.id=tq.qualification_id WHERE tq.teacher_id=? ORDER BY qm.name');
    $q->execute([$id]);
    jsonOut(['profile'=>array_intersect_key($profile,teacherPublicProfileFields()),'photo_url'=>$photoUrl,
        'linked_qualifications'=>$q->fetchAll(PDO::FETCH_COLUMN)]);
}

function instructorRoute(string $action,string $method): void {
    if(!str_starts_with($action,'instructor'))return;
    header('Cache-Control: private, no-store');
    instructorAuthRoute($action,$method);
    instructorProfileRoute($action,$method);
    if($action==='instructorMySlots' && $method==='GET'){
        $teacher=instructorRequire();
        $campaign=corporateCampaign();
        $teacherId=(int)$teacher['teacher_id'];
        $assigned=instructorAssigned($campaign,$teacherId);
        $slots=[];$blocks=[];
        if($assigned){
            $pdo=db();corporateScheduleBlocksTable($pdo);
            $slots=instructorSlots((int)$campaign['id'],$teacherId);
            $blocks=array_keys(corporateScheduleBlocks($pdo,(int)$campaign['id'],$teacherId));
        }
        $now=new DateTimeImmutable('now',new DateTimeZone('Asia/Tokyo'));
        jsonOut(['teacher'=>['name'=>$teacher['name'],'id'=>$teacherId],
            'assigned'=>$assigned,'slots'=>$slots,'blocks'=>$blocks,'now'=>$now->format('Y-m-d H:i:s'),
            'slot_times'=>$assigned?corporateSlotTimes($campaign['starts_on'],$campaign['ends_on']):[]]);
    }
    if(in_array($action,['instructorScheduleSet','instructorSlotAdd'],true) && $method==='POST'){
        $teacher=instructorRequire();checkCsrf();$v=body();
        $campaign=corporateCampaign();if(!$campaign)fail('案件がまだ登録されていません',404);
        $teacherId=(int)$teacher['teacher_id'];
        if(!instructorAssigned($campaign,$teacherId))fail('この案件の担当講師に指定されていません',403);
        $newOnly=$action==='instructorSlotAdd';
        $date=$v['date']??'';$time=$v['time']??'';
        $open=$newOnly?true:($v['open']??null);
        if(!is_string($date)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)||
           !is_string($time)||!is_bool($open)||($newOnly&&$time==='')||
           !corporateAllowedStart($date,$time===''?'18:00':$time)||
           $date<$campaign['starts_on']||$date>$campaign['ends_on'])fail('この日時は受付対象外です');
        $now=new DateTimeImmutable('now',new DateTimeZone('Asia/Tokyo'));
        if($date<$now->format('Y-m-d')||($time!==''&&$date.' '.$time.':00'<=$now->format('Y-m-d H:i:s'))){
            fail('過去の日時は変更できません');
        }
        try{
            $created=instructorScheduleSet((int)$campaign['id'],$teacherId,$date,$time,$open,$newOnly);
        }catch(CorporateBookingConflict $e){fail($e->getMessage(),409);}
        jsonOut(['ok'=>true,'created'=>$created]);
    }
    if($action==='instructorSlotBatch' && $method==='POST'){
        $teacher=instructorRequire();checkCsrf();$v=body();
        $campaign=corporateCampaign();if(!$campaign)fail('企業案件が登録されていません',404);
        $teacherId=(int)$teacher['teacher_id'];
        if(!instructorAssigned($campaign,$teacherId))fail('この案件の担当講師ではありません',403);
        $from=(string)($v['from']??'');$until=(string)($v['until']??'');
        $hours=$v['hours']??[];$days=$v['days']??[];
        if(!dateValid($from)||!dateValid($until)||$from>$until||
           $from<$campaign['starts_on']||$until>$campaign['ends_on'])fail('案件期間内で指定してください');
        if(!is_array($hours)||!is_array($days)||!$hours||!$days)fail('曜日と時間帯を選択してください');
        $hours=array_values(array_unique(array_map('intval',$hours)));
        $days=array_values(array_unique(array_map('intval',$days)));
        foreach($hours as $hour)if($hour<8||$hour>19)fail('時間の指定が不正です');
        foreach($days as $day)if($day<0||$day>6)fail('曜日の指定が不正です');
        $tz=new DateTimeZone('Asia/Tokyo');
        $plan=corporateSlotTimes($from,$until,$hours);
        $now=(new DateTimeImmutable('now',$tz))->format('Y-m-d H:i:s');
        $pdo=db();corporateScheduleBlocksTable($pdo);
        $added=0;$count=0;$skipped=0;
        bookingLock($pdo);
        try{
            $pdo->beginTransaction();
            $blocks=corporateScheduleBlocks($pdo,(int)$campaign['id'],$teacherId);
            $insert=$pdo->prepare('INSERT INTO corporate_slots(campaign_id,teacher_id,starts_at,ends_at)
                VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE id=id');
            foreach($plan as $date=>$times){
                if(!in_array((int)(new DateTimeImmutable($date,$tz))->format('w'),$days,true))continue;
                foreach($times as $slot){
                    $startsAt=$date.' '.$slot['time'].':00';
                    if($startsAt<=$now)continue;
                    $count++;
                    if(corporateSlotIsBlocked($startsAt,$blocks)){$skipped++;continue;}
                    $endsAt=sprintf('%s %02d:00:00',$date,$slot['id']+1);
                    $insert->execute([$campaign['id'],$teacherId,$startsAt,$endsAt]);
                    $added+=$insert->rowCount();
                }
            }
            $pdo->commit();
        }catch(Throwable $e){
            if($pdo->inTransaction())$pdo->rollBack();
            throw $e;
        }finally{
            bookingUnlock($pdo);
        }
        jsonOut(['ok'=>true,'created'=>$added,'evaluated'=>$count,'blocked'=>$skipped]);
    }
    if($action==='instructorSlotDelete' && $method==='POST'){
        $teacher=instructorRequire();checkCsrf();$id=(int)(body()['id']??0);
        if($id<1)fail('枠を選択してください');
        $q=db()->prepare('DELETE FROM corporate_slots WHERE id=? AND teacher_id=?
           AND booked_id IS NULL AND starts_at>NOW()');
        $q->execute([$id,$teacher['teacher_id']]);
        if($q->rowCount()!==1)fail('予約済み、または削除できない枠です',409);
        jsonOut(['ok'=>true]);
    }
}
