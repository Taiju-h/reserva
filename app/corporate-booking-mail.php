<?php
declare(strict_types=1);

function corporateBookingMailTable(PDO $pdo): void {
    static $ready=false;
    if($ready)return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS corporate_booking_mail (
        booking_id BIGINT UNSIGNED NOT NULL,
        notice ENUM('confirmed','cancelled') NOT NULL,
        sent_to TEXT NOT NULL,
        finished_at DATETIME NULL,
        retry_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY(booking_id,notice), KEY idx_corporate_booking_mail_pending(finished_at,retry_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $ready=true;
}

function corporateBookingMailQueue(PDO $pdo,int $bookingId,string $notice): void {
    $q=$pdo->prepare("INSERT INTO corporate_booking_mail(booking_id,notice,sent_to) VALUES(?,?,'[]')
        ON DUPLICATE KEY UPDATE booking_id=booking_id");
    $q->execute([$bookingId,$notice]);
}

function corporateBookingMailAddresses(string $value): array {
    return array_values(array_unique(preg_split('/[\s,;]+/',strtolower(trim($value)),-1,PREG_SPLIT_NO_EMPTY)?:[]));
}

function corporateBookingMailRecipients(array $booking,array $admins): array {
    $recipients=[strtolower($booking['customer_email'])=>'customer'];
    if(filter_var($booking['teacher_email'],FILTER_VALIDATE_EMAIL))$recipients+=[strtolower($booking['teacher_email'])=>'teacher'];
    foreach($admins as $address)$recipients+=[$address=>'admin'];
    return $recipients;
}

function corporateBookingMailMessage(array $booking,string $recipient): array {
    $cancelled=$booking['notice']==='cancelled';
    [$subjectSuffix,$summary]=match($booking['notice']) {
        'cancelled'=>['キャンセル確認','予約を取り消しました。'],
        'reminder'=>['ご予約日時のお知らせ','ご予約日時をお知らせします。'],
        default=>['予約確認','予約が確定しました。'],
    };
    $subject='【ハナマルキャリア】丹青社 キャリア相談の'.$subjectSuffix;
    $details="予約番号：{$booking['booking_id']}\n担当講師：{$booking['teacher_name']}\n相談日時：".
        substr($booking['starts_at'],0,16)."（日本時間）\n相談時間：50分\n";
    if(!$cancelled&&!empty($booking['zoom_join_url']))$details.="\nZoom参加URL：\n{$booking['zoom_join_url']}\n";
    $base=rtrim(setting('APP_URL','https://hanamaru.uzero.style'),'/');
    if($recipient==='customer'){
        $text="{$booking['customer_name']} 様\n\n丹青社 キャリア相談の{$summary}\n\n".$details;
        if(!$cancelled)$text.="利用者のお支払い：ありません\n\n".CORPORATE_CHANGE_NOTICE."\n".CORPORATE_REPEAT_NOTICE."\n";
        return [$subject,$text."\n事務局へのお問い合わせ：".$base.CORPORATE_OFFICE_CONTACT_PATH."\n"];
    }
    $text="丹青社 キャリア相談の{$summary}\n\nお申し込み者：{$booking['customer_name']} 様\n".$details;
    if($recipient==='admin')$text.="\n丹青社の予約一覧：{$base}/admin?page=bookings&view=tanseisha\n";
    return [$subject,$text];
}

function sendQueuedCorporateBookingMail(PDO $pdo,?callable $deliver=null): void {
    if(!corporateEmailReady())return;
    $deliver??='corporateEmailDeliver';
    if(!(int)$pdo->query("SELECT GET_LOCK('hanamaru-corporate-booking-mail',0)")->fetchColumn())return;
    try{
        corporateBookingMailTable($pdo);
        $pdo->exec("INSERT INTO corporate_booking_mail(booking_id,notice,sent_to)
            SELECT b.id,'confirmed','[]' FROM corporate_bookings b
            JOIN corporate_campaigns c ON c.id=b.campaign_id AND c.code='tanseisha'
            JOIN corporate_slots s ON s.id=b.slot_id
            LEFT JOIN booking_admin_trash trash ON trash.booking_kind='tanseisha' AND trash.booking_id=b.id
            LEFT JOIN corporate_booking_mail m ON m.booking_id=b.id AND m.notice='confirmed'
            WHERE b.status='confirmed' AND s.starts_at>NOW() AND trash.booking_id IS NULL AND m.booking_id IS NULL
            ON DUPLICATE KEY UPDATE sent_to=corporate_booking_mail.sent_to");
        $admins=corporateBookingMailAddresses((string)$pdo->query("SELECT `value` FROM settings WHERE `key`='corporate_mail_admin_addresses'")->fetchColumn());
        $jobs=$pdo->query("SELECT m.booking_id,m.notice,m.sent_to,b.customer_email,b.customer_name,z.join_url AS zoom_join_url,
                s.starts_at,t.name AS teacher_name,COALESCE(address.`value`,'') AS teacher_email
            FROM corporate_booking_mail m JOIN corporate_bookings b ON b.id=m.booking_id
            JOIN teachers t ON t.id=b.teacher_id JOIN corporate_slots s ON s.id=b.slot_id
            LEFT JOIN settings address ON address.`key`=CONCAT('corporate_mail_teacher_',b.teacher_id)
            LEFT JOIN booking_admin_trash trash ON trash.booking_kind='tanseisha' AND trash.booking_id=b.id
            LEFT JOIN corporate_booking_zoom z ON z.booking_id=b.id
            WHERE m.finished_at IS NULL AND m.retry_at<=NOW()
              AND (m.notice='cancelled' OR (trash.booking_id IS NULL AND
                (b.status='cancelled' OR (s.starts_at>NOW() AND z.join_url IS NOT NULL))))
            ORDER BY m.retry_at,m.booking_id LIMIT 5")->fetchAll();
        $record=$pdo->prepare('UPDATE corporate_booking_mail SET sent_to=? WHERE booking_id=? AND notice=?');
        $finish=$pdo->prepare('UPDATE corporate_booking_mail SET finished_at=NOW() WHERE booking_id=? AND notice=?');
        $retry=$pdo->prepare('UPDATE corporate_booking_mail SET retry_at=NOW()+INTERVAL 2 MINUTE WHERE booking_id=? AND notice=?');
        $currentStatus=$pdo->prepare("SELECT b.status,trash.booking_id AS deleted FROM corporate_bookings b
            LEFT JOIN booking_admin_trash trash ON trash.booking_kind='tanseisha' AND trash.booking_id=b.id WHERE b.id=?");
        $deadline=microtime(true)+20;
        foreach($jobs as $job){
            if(microtime(true)>=$deadline)break;
            $key=[$job['booking_id'],$job['notice']];
            $sent=json_decode($job['sent_to'],true)?:[];
            $complete=$admins!==[]&&filter_var($job['teacher_email'],FILTER_VALIDATE_EMAIL)!==false;
            try{
                foreach(corporateBookingMailRecipients($job,$admins) as $address=>$recipient){
                    if($job['notice']==='confirmed'){
                        $currentStatus->execute([$job['booking_id']]);
                        $current=$currentStatus->fetch();
                        if(!$current||$current['status']==='cancelled'){$complete=true;break;}
                        if($current['deleted']!==null){$complete=false;break;}
                    }
                    $hash=hash('sha256',$address);
                    if(in_array($hash,$sent,true))continue;
                    if(microtime(true)>=$deadline){$complete=false;break;}
                    [$subject,$message]=corporateBookingMailMessage($job,$recipient);
                    if(!$deliver($address,$subject,$message)){$complete=false;continue;}
                    $sent[]=$hash;
                    $record->execute([json_encode($sent,JSON_THROW_ON_ERROR),...$key]);
                }
            }catch(Throwable $e){
                $complete=false;
                error_log('[corporate] booking notification send failed for booking #'.(int)$job['booking_id']);
            }
            ($complete?$finish:$retry)->execute($key);
        }
    }finally{
        $pdo->query("SELECT RELEASE_LOCK('hanamaru-corporate-booking-mail')");
    }
}

function corporateBookingMailTeachers(PDO $pdo): array {
    return $pdo->query("SELECT t.id,t.name,COALESCE(s.`value`,'') AS email
        FROM corporate_campaigns c JOIN corporate_teachers ct ON ct.campaign_id=c.id AND ct.enabled=1
        JOIN teachers t ON t.id=ct.teacher_id AND t.active=1
        LEFT JOIN settings s ON s.`key`=CONCAT('corporate_mail_teacher_',t.id)
        WHERE c.code='tanseisha' ORDER BY t.name")->fetchAll();
}

function corporateBookingMailRoute(string $action,string $method): void {
    if($action==='corporateBookingMailSettings'&&$method==='GET'){
        requireMasterAdmin();
        $pdo=db();$config=corporateEmailConfig();
        corporateBookingMailTable($pdo);
        $admins=(string)$pdo->query("SELECT `value` FROM settings WHERE `key`='corporate_mail_admin_addresses'")->fetchColumn();
        jsonOut(['teachers'=>corporateBookingMailTeachers($pdo),'admin_addresses'=>$admins,
            'configured'=>$config!==null,'managed_by_env'=>corporateEmailConfigValid(corporateEmailEnvironmentConfig()),
            'from'=>$config['from']??'','from_name'=>CORPORATE_EMAIL_SENDER_NAME,
            'method'=>$config['method']??'smtp','sendmail_available'=>corporateEmailSendmailAvailable(),
            'host'=>$config['host']??'','port'=>$config['port']??587,'encryption'=>$config['encryption']??'starttls',
            'username'=>$config['username']??'','has_password'=>!empty($config['password']),
            'pending'=>(int)$pdo->query('SELECT COUNT(*) FROM corporate_booking_mail WHERE finished_at IS NULL')->fetchColumn()]);
    }
    if($action==='corporateBookingMailRecipientsSave'&&$method==='POST'){
        requireMasterAdmin();checkCsrf();
        $data=body();
        $admins=corporateBookingMailAddresses(is_string($data['admin_addresses']??null)?$data['admin_addresses']:'');
        $teachers=$data['teachers']??null;
        if(count($admins)>15||!is_array($teachers))fail('通知先メールアドレスをご確認ください');
        $pdo=db();
        $allowed=array_map('intval',array_column(corporateBookingMailTeachers($pdo),'id'));
        $settings=['corporate_mail_admin_addresses'=>implode("\n",$admins)];
        foreach($admins as $address)if(!filter_var($address,FILTER_VALIDATE_EMAIL))fail('管理者のメールアドレスをご確認ください');
        foreach($teachers as $id=>$address){
            if(!preg_match('/^[1-9][0-9]*$/D',(string)$id)||!in_array((int)$id,$allowed,true)||!is_string($address))fail('担当講師をご確認ください');
            $address=trim($address);
            if($address!==''&&!filter_var($address,FILTER_VALIDATE_EMAIL))fail('先生のメールアドレスをご確認ください');
            $settings['corporate_mail_teacher_'.(int)$id]=$address;
        }
        $q=$pdo->prepare('INSERT INTO settings (`key`,`value`) VALUES(?,?) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`)');
        $pdo->beginTransaction();
        try{
            foreach($settings as $key=>$value)$q->execute([$key,$value]);
            $pdo->commit();
        }catch(Throwable $e){$pdo->rollBack();throw $e;}
        jsonOut(['ok'=>true]);
    }
    if($action==='corporateBookingMailSenderSave'&&$method==='POST'){
        requireMasterAdmin();checkCsrf();
        if(($_SERVER['HTTPS']??'')!=='on')fail('HTTPSで管理画面を開いてください',409);
        if(corporateEmailConfigValid(corporateEmailEnvironmentConfig()))fail('送信設定はサーバー側で管理されています',409);
        $input=body();$config=[];
        foreach(['method','from','host','port','encryption','username'] as $name){
            $config[$name]=is_string($input[$name]??null)?trim($input[$name]):'';
        }
        $config['password']=is_string($input['password']??null)?$input['password']:'';
        if($config['method']==='smtp'&&$config['password']===''&&$config['username']!==''){
            $current=corporateEmailConfig();
            $sameServer=array_intersect_key($config,array_flip(['method','host','port','encryption','username']));
            if($current&&$sameServer===array_intersect_key($current,$sameServer))$config['password']=$current['password'];
        }
        if($config['method']==='sendmail')$config=array_intersect_key($config,['method'=>true,'from'=>true]);
        if(!corporateEmailConfigValid($config))fail('送信方式・送信元・SMTP設定をご確認ください');
        $diagnostics=null;
        if($config['method']==='smtp'&&!corporateEmailSmtp($config,[CURLOPT_CUSTOMREQUEST=>'NOOP'],$diagnostics)){
            $codes=$diagnostics===null?'':sprintf('（cURL %d、SMTP %d）',$diagnostics['curl'],$diagnostics['smtp']);
            fail('SMTPサーバーに接続できません。ホスト名・暗号化方式・認証情報をご確認ください'.$codes,409);
        }
        $file=corporateEmailConfigPath();
        if(!is_writable(dirname($file)))fail('サーバーの送信設定を保存できません',503);
        $temporary=tempnam(dirname($file),'mail-');
        if($temporary===false)fail('サーバーの送信設定を保存できません',503);
        try{
            $content=json_encode($config,JSON_THROW_ON_ERROR);
            $saved=chmod($temporary,0600)&&file_put_contents($temporary,$content)===strlen($content)&&rename($temporary,$file);
        }finally{if(is_file($temporary))unlink($temporary);}
        if(!$saved)fail('サーバーの送信設定を保存できません',503);
        jsonOut(['ok'=>true]);
    }
}
