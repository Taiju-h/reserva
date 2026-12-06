<?php
declare(strict_types=1);

const GOOGLE_CALENDAR_EVENT_FORMAT_VERSION = 2;
const GOOGLE_CALENDAR_ZOOM_EVENT_FORMAT_VERSION = 3;

function googleCalendarId(PDO $pdo): string {
    $q=$pdo->query("SELECT `value` FROM settings WHERE `key`='corporate_calendar_id'");
    return (string)($q->fetchColumn()?:setting('GOOGLE_CALENDAR_ID'));
}

function googleCalendarCredentialPath(): string {
    return setting('GOOGLE_APPLICATION_CREDENTIALS')?:dirname(__DIR__).'/storage/google-calendar-service-account.json';
}

function googleCalendarParseAccount(string $json): ?array {
    if(strlen($json)>24576)return null;
    $account=json_decode($json,true);
    if(!is_array($account)||($account['type']??null)!=='service_account'||
        !is_string($account['client_email']??null)||!filter_var($account['client_email'],FILTER_VALIDATE_EMAIL)||
        !is_string($account['private_key']??null))return null;
    $key=openssl_pkey_get_private($account['private_key']);
    if(!$key||(openssl_pkey_get_details($key)['type']??null)!==OPENSSL_KEYTYPE_RSA)return null;
    return ['type'=>'service_account','client_email'=>$account['client_email'],'private_key'=>$account['private_key']];
}

function googleCalendarAccount(): ?array {
    $path=googleCalendarCredentialPath();
    if(!is_file($path)||!is_readable($path))return null;
    $value=file_get_contents($path,false,null,0,24577);
    return is_string($value)?googleCalendarParseAccount($value):null;
}

function googleCalendarHttp(string $method,string $url,array $headers,string $payload=''): array {
    $handle=curl_init($url);
    curl_setopt_array($handle,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,
        CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>12]);
    if($payload!=='')curl_setopt($handle,CURLOPT_POSTFIELDS,$payload);
    $response=curl_exec($handle);
    $status=(int)curl_getinfo($handle,CURLINFO_HTTP_CODE);
    curl_close($handle);
    if($response===false)throw new RuntimeException('Googleへの接続に失敗しました');
    return [$status,json_decode($response,true)];
}

function googleCalendarAccessToken(array $account): string {
    $base64url=static fn(string $value): string=>rtrim(strtr(base64_encode($value),'+/','-_'),'=');
    $endpoint='https://oauth2.googleapis.com/token';
    $issued=time();
    $unsigned=$base64url('{"alg":"RS256","typ":"JWT"}').'.'.$base64url(json_encode([
        'iss'=>$account['client_email'],'scope'=>'https://www.googleapis.com/auth/calendar.events',
        'aud'=>$endpoint,'iat'=>$issued,'exp'=>$issued+900,
    ],JSON_THROW_ON_ERROR));
    if(!openssl_sign($unsigned,$signature,$account['private_key'],OPENSSL_ALGO_SHA256)){
        throw new RuntimeException('Googleサービスアカウントの鍵で署名できません');
    }
    [$status,$body]=googleCalendarHttp('POST',$endpoint,['Content-Type: application/x-www-form-urlencoded'],http_build_query([
        'grant_type'=>'urn:ietf:params:oauth:grant-type:jwt-bearer','assertion'=>$unsigned.'.'.$base64url($signature),
    ]));
    if($status!==200||empty($body['access_token'])||!is_string($body['access_token'])){
        throw new RuntimeException('Googleサービスアカウント認証に失敗しました（HTTP '.$status.'）');
    }
    return $body['access_token'];
}

function googleCalendarEventsUrl(string $calendarId): string {
    return 'https://www.googleapis.com/calendar/v3/calendars/'.rawurlencode($calendarId).'/events';
}

function googleCalendarSyncTable(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS corporate_calendar_sync (
        calendar_id VARCHAR(254) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        booking_id BIGINT UNSIGNED NOT NULL,
        synced_state VARCHAR(10) NULL,
        format_version TINYINT UNSIGNED NOT NULL DEFAULT 1,
        last_error VARCHAR(150) NULL,
        next_attempt_at DATETIME NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY(calendar_id,booking_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!$pdo->query("SHOW COLUMNS FROM corporate_calendar_sync WHERE Field='format_version'")->fetchColumn()) {
        $pdo->exec('ALTER TABLE corporate_calendar_sync ADD COLUMN format_version TINYINT UNSIGNED NOT NULL DEFAULT 1');
    }
}

function googleCalendarPending(PDO $pdo,string $calendarId): array {
    $q=$pdo->prepare("SELECT b.id,s.starts_at,s.ends_at,t.name AS teacher_name,b.customer_name,z.join_url AS zoom_join_url,
        CASE WHEN b.status='cancelled' OR trash.booking_id IS NOT NULL THEN 'cancelled' ELSE 'confirmed' END AS desired_state,
        sync.synced_state,sync.format_version,IF(z.join_url IS NULL,?,?) AS desired_format
        FROM corporate_bookings b
        JOIN corporate_campaigns c ON c.id=b.campaign_id
        JOIN corporate_slots s ON s.id=b.slot_id
        JOIN teachers t ON t.id=b.teacher_id
        LEFT JOIN booking_admin_trash trash ON trash.booking_kind='tanseisha' AND trash.booking_id=b.id
        LEFT JOIN corporate_booking_zoom z ON z.booking_id=b.id
        LEFT JOIN corporate_calendar_sync sync ON sync.calendar_id=? AND sync.booking_id=b.id
        WHERE c.code='tanseisha' AND (b.status IN ('confirmed','cancelled') OR trash.booking_id IS NOT NULL)
          AND (s.ends_at>NOW() OR sync.synced_state='confirmed')
          AND (sync.next_attempt_at IS NULL OR sync.next_attempt_at<=NOW())
        HAVING synced_state IS NULL OR desired_state<>synced_state OR
            (desired_state='confirmed' AND format_version<desired_format AND ends_at>NOW())
        ORDER BY b.id LIMIT 20");
    $q->execute([GOOGLE_CALENDAR_EVENT_FORMAT_VERSION,GOOGLE_CALENDAR_ZOOM_EVENT_FORMAT_VERSION,$calendarId]);
    return $q->fetchAll();
}

function googleCalendarEvent(array $booking): array {
    $cancelled=$booking['desired_state']==='cancelled';
    $timezone=new DateTimeZone('Asia/Tokyo');
    $customerName=trim(preg_replace('/\s+/u',' ',$booking['customer_name']));
    $description="担当講師：{$booking['teacher_name']}\n相談者：{$customerName}\n予約番号：{$booking['id']}";
    if(!$cancelled&&!empty($booking['zoom_join_url']))$description.="\nZoom参加URL：\n{$booking['zoom_join_url']}";
    return [
        'summary'=>($cancelled?'【取消】':'').'丹青社 キャリア相談｜'.$booking['teacher_name'].'先生／'.$customerName.'様 #'.$booking['id'],
        'description'=>$description,
        'start'=>['dateTime'=>(new DateTimeImmutable($booking['starts_at'],$timezone))->format(DATE_RFC3339),'timeZone'=>$timezone->getName()],
        'end'=>['dateTime'=>(new DateTimeImmutable($booking['ends_at'],$timezone))->format(DATE_RFC3339),'timeZone'=>$timezone->getName()],
        'transparency'=>$cancelled?'transparent':'opaque',
    ];
}

function googleCalendarWrite(string $calendarId,string $token,array $booking): void {
    $base=googleCalendarEventsUrl($calendarId);
    $eventId='h'.hash('sha256','hanamaru-tanseisha-'.$booking['id'].'-'.$booking['starts_at']);
    $headers=['Authorization: Bearer '.$token,'Content-Type: application/json'];
    $event=googleCalendarEvent($booking);
    $query='?sendUpdates=none';
    if($booking['desired_state']==='confirmed'){
        [$status]=googleCalendarHttp('POST',$base.$query,$headers,json_encode(['id'=>$eventId]+$event,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
        if($status>=200&&$status<300)return;
        if($status!==409)throw new RuntimeException('Googleカレンダーの登録に失敗しました（HTTP '.$status.'）');
    }
    [$status]=googleCalendarHttp('PATCH',$base.'/'.$eventId.$query,$headers,json_encode($event,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    if($status>=200&&$status<300)return;
    if($booking['desired_state']==='cancelled'&&in_array($status,[404,410],true))return;
    throw new RuntimeException('Googleカレンダーの更新に失敗しました（HTTP '.$status.'）');
}

function googleCalendarRoute(string $action,string $method): void {
    if($action==='corporateCalendarStatus'&&$method==='GET'){
        requireMasterAdmin();
        $pdo=db();$account=googleCalendarAccount();$id=googleCalendarId($pdo);
        $workerRunning=(bool)$pdo->query("SELECT 1 FROM settings WHERE `key`='corporate_calendar_worker_seen'
            AND CAST(`value` AS DATETIME)>=NOW()-INTERVAL 10 MINUTE")->fetchColumn();
        $lastError=null;$lastSynced=null;
        if($id!==''&&$pdo->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='corporate_calendar_sync'")->fetchColumn()){
            $q=$pdo->prepare('SELECT MAX(CASE WHEN last_error IS NULL THEN updated_at END) AS last_synced,
                MAX(last_error) AS last_error FROM corporate_calendar_sync WHERE calendar_id=?');
            $q->execute([$id]);$status=$q->fetch();
            $lastError=$status['last_error'];$lastSynced=$status['last_synced'];
        }
        jsonOut(['calendar_id'=>$id,'service_account'=>$account['client_email']??null,'last_error'=>$lastError,'last_synced'=>$lastSynced,
            'worker_running'=>$workerRunning,'can_save_key'=>!setting('GOOGLE_APPLICATION_CREDENTIALS')]);
    }
    if($action==='corporateCalendarSave'&&$method==='POST'){
        requireMasterAdmin();checkCsrf();
        if(($_SERVER['HTTPS']??'')!=='on')fail('HTTPSで管理画面を開いてください',409);
        $data=body();$id=is_string($data['calendar_id']??null)?trim($data['calendar_id']):'';
        if(strlen($id)>254||!preg_match('/^[a-z0-9_.@#+%\-]+@[a-z0-9.\-]+$/iD',$id))fail('GoogleカレンダーIDをご確認ください');
        $json=$data['service_account_json']??'';
        if(!is_string($json))fail('サービスアカウントのJSONをご確認ください');
        if(trim($json)!==''){
            if(setting('GOOGLE_APPLICATION_CREDENTIALS'))fail('鍵ファイルはサーバーの設定から更新してください',409);
            $account=googleCalendarParseAccount($json);
            if(!$account)fail('サービスアカウントのJSONをご確認ください');
            $path=googleCalendarCredentialPath();
            if(!is_writable(dirname($path)))fail('サーバーの鍵保存先に書き込めません',503);
            $temporary=tempnam(dirname($path),'calendar-');
            if($temporary===false)fail('鍵ファイルを作成できません',503);
            try{
                $payload=json_encode($account,JSON_THROW_ON_ERROR);
                if(!chmod($temporary,0600)||file_put_contents($temporary,$payload)!==strlen($payload)||!rename($temporary,$path)){
                    throw new RuntimeException('鍵ファイルを保存できません');
                }
            }finally{
                if(is_file($temporary))unlink($temporary);
            }
        }
        $q=db()->prepare("INSERT INTO settings (`key`,`value`) VALUES ('corporate_calendar_id',?) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`)");
        $q->execute([$id]);
        jsonOut(['ok'=>true]);
    }
    if($action==='corporateCalendarCheck'&&$method==='POST'){
        requireMasterAdmin();checkCsrf();
        $id=googleCalendarId(db());$account=googleCalendarAccount();
        if($id===''||!$account)fail('カレンダーIDとサービスアカウントの鍵を設定してください',409);
        try{
            $token=googleCalendarAccessToken($account);
            [$status,$data]=googleCalendarHttp('GET',googleCalendarEventsUrl($id).'?maxResults=1&fields=accessRole',['Authorization: Bearer '.$token]);
            if($status!==200)fail('Googleカレンダーへ接続できません（HTTP '.$status.'）。サービスアカウントの共有設定をご確認ください',409);
            if(!in_array($data['accessRole']??null,['writer','writerWithoutPrivateAccess','owner'],true)){
                fail('サービスアカウントに、そのカレンダーの予定を変更できる権限を付けてください',409);
            }
        }catch(RuntimeException $e){fail($e->getMessage(),409);}
        jsonOut(['ok'=>true]);
    }
}
