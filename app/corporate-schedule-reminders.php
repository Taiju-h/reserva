<?php
declare(strict_types=1);

function corporateScheduleReminders(PDO $pdo,?DateTimeImmutable $now=null,?callable $deliver=null): void {
    if(getenv('HANAMARU_SCHEDULE_REMINDERS')!=='yes')return;
    $transport=corporateEmailConfig();
    if(!$transport||($transport['method']==='sendmail'&&!is_file(dirname(__DIR__).'/storage/host-mail-relay-verified')))return;
    $zone=new DateTimeZone('Asia/Tokyo');
    $now=($now??new DateTimeImmutable('now',$zone))->setTimezone($zone);
    $day=$now->format('Y-m-d');
    $start=getenv('HANAMARU_SCHEDULE_REMINDERS_START_ON');
    if($now->format('H:i')<'11:30'||($start!==false&&$day<$start))return;
    $campaign=$pdo->query("SELECT id FROM corporate_campaigns
        WHERE code='tanseisha' AND published=1 AND ends_on>=CURRENT_DATE")->fetchColumn();
    if(!$campaign)return;
    $admins=corporateBookingMailAddresses((string)$pdo->query(
        "SELECT `value` FROM settings WHERE `key`='corporate_mail_admin_addresses'")->fetchColumn());
    $bcc=array_values(array_filter($admins,static fn($address)=>filter_var($address,FILTER_VALIDATE_EMAIL)));
    if(count($bcc)<2)return;
    if(!(int)$pdo->query("SELECT GET_LOCK('hanamaru-schedule-reminders',0)")->fetchColumn())return;
    try{
        $pdo->exec('CREATE TABLE IF NOT EXISTS corporate_schedule_reminders (
            campaign_id BIGINT UNSIGNED NOT NULL, reminder_day DATE NOT NULL, teacher_id BIGINT UNSIGNED NOT NULL,
            retry_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, submitted_at DATETIME NULL, skipped_at DATETIME NULL,
            PRIMARY KEY(campaign_id,reminder_day,teacher_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $marker='corporate_mail_schedule_reminders_'.(int)$campaign;
        $setting=$pdo->prepare('SELECT `value` FROM settings WHERE `key`=?');
        $setting->execute([$marker]);
        if($setting->fetchColumn()!==$day){
            $pdo->beginTransaction();
            try{
                $seed=$pdo->prepare('INSERT IGNORE INTO corporate_schedule_reminders(campaign_id,reminder_day,teacher_id)
                    SELECT ct.campaign_id,?,t.id FROM corporate_teachers ct JOIN teachers t ON t.id=ct.teacher_id
                    WHERE ct.campaign_id=? AND ct.enabled=1 AND t.active=1
                    AND NOT EXISTS (SELECT 1 FROM corporate_slots s
                        WHERE s.campaign_id=ct.campaign_id AND s.teacher_id=t.id AND s.starts_at>NOW())');
                $seed->execute([$day,$campaign]);
                $pdo->prepare('INSERT INTO settings (`key`,`value`) VALUES(?,?)
                    ON DUPLICATE KEY UPDATE `value`=VALUES(`value`)')->execute([$marker,$day]);
                $pdo->commit();
            }catch(Throwable $e){
                $pdo->rollBack();
                throw $e;
            }
        }
        $pending=$pdo->prepare('SELECT r.teacher_id,t.name,s.`value` AS email,
            ct.enabled AND t.active AND NOT EXISTS (SELECT 1 FROM corporate_slots x
                WHERE x.campaign_id=r.campaign_id AND x.teacher_id=r.teacher_id AND x.starts_at>NOW()) AS due
            FROM corporate_schedule_reminders r JOIN teachers t ON t.id=r.teacher_id
            JOIN corporate_teachers ct ON ct.campaign_id=r.campaign_id AND ct.teacher_id=r.teacher_id
            LEFT JOIN settings s ON s.`key`=CONCAT("corporate_mail_teacher_",t.id)
            WHERE r.campaign_id=? AND r.reminder_day=? AND r.submitted_at IS NULL
              AND r.skipped_at IS NULL AND r.retry_at<=NOW() ORDER BY r.teacher_id LIMIT 5');
        $pending->execute([$campaign,$day]);
        $deliver??='corporateEmailDeliver';
        $base=rtrim(setting('APP_URL','https://hanamaru.uzero.style'),'/');
        $deadline=microtime(true)+18;
        foreach($pending->fetchAll() as $job){
            if(microtime(true)>=$deadline)break;
            $email=trim((string)$job['email']);
            $update='retry_at=NOW()+INTERVAL 5 MINUTE';
            if(!$job['due']){
                $update='skipped_at=NOW()';
            }elseif(filter_var($email,FILTER_VALIDATE_EMAIL)){
                $message="{$job['name']} 先生\n\n丹青社のキャリア相談について、対応可能な日時のご登録をお願いします。\n\n".
                    "先生専用ページ：{$base}/instructor\n\n".
                    "ログイン後、日付を選んで「＋空き枠を追加」を押し、対応できる時刻を選んでください。\n".
                    "初めての方は、登録済みのメールアドレスに仮パスワードを発行できます。\n".
                    "ほかの先生と同じ日時も登録できます。ご都合に合わせてご登録ください。\n\n羽田\n";
                if($deliver($email,'【ハナマルキャリア】丹青社の相談枠のご登録をお願いします',$message,$bcc)){
                    $update='submitted_at=NOW()';
                }
            }
            $pdo->prepare("UPDATE corporate_schedule_reminders SET {$update}
                WHERE campaign_id=? AND reminder_day=? AND teacher_id=?")->execute([$campaign,$day,$job['teacher_id']]);
        }
    }finally{
        $pdo->query("SELECT RELEASE_LOCK('hanamaru-schedule-reminders')");
    }
}
