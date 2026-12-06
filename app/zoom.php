<?php
declare(strict_types=1);
/**
 * Zoom Server-to-Server OAuth, one company-owned host.
 * Never expose credentials, OAuth tokens, start_url, or participant join URLs in logs.
 * Booking jobs use the configured host and keep participant links separate from host links.
 */
function zoomConfigured(array $env): bool {
    foreach(['ZOOM_ACCOUNT_ID','ZOOM_CLIENT_ID','ZOOM_CLIENT_SECRET','ZOOM_HOST_EMAIL'] as $key){
        if(trim((string)($env[$key]??''))==='')return false;
    }
    return filter_var($env['ZOOM_HOST_EMAIL'],FILTER_VALIDATE_EMAIL)!==false;
}
function corporateMeetingCapacity(): int {
    return max(1,(int)setting('ZOOM_MAX_CONCURRENT_MEETINGS','1'));
}
function corporateZoomHost(PDO $pdo,array $env): string {
    return (string)($pdo->query("SELECT `value` FROM settings WHERE `key`='corporate_zoom_host'")->fetchColumn()
        ?:($env['ZOOM_HOST_EMAIL']??''));
}
function zoomMeetingTopic(string $teacher,string $startsAt,int $bookingId): string {
    $d=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$startsAt,new DateTimeZone('Asia/Tokyo'));
    if(!$d || $d->format('Y-m-d H:i:s')!==$startsAt)throw new InvalidArgumentException('Invalid meeting start');
    $teacher=trim(preg_replace('/[\x00-\x1F\x7F]/u',' ', $teacher)??'');
    if($teacher==='')$teacher='担当講師';
    return '丹青社カウンセリング #'.$bookingId.'｜'.mb_substr($teacher,0,60).'｜'.$d->format('m月d日 H:i');
}
function zoomAccessToken(array $env,?array &$scopes=null): string {
    if(!zoomConfigured($env))throw new RuntimeException('Zoom API configuration missing');
    $url='https://zoom.us/oauth/token?grant_type=account_credentials&account_id='.rawurlencode($env['ZOOM_ACCOUNT_ID']);
    $ch=curl_init($url);
    if($ch===false)throw new RuntimeException('Zoom OAuth connection failed');
    curl_setopt_array($ch,[
        CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>'',
        CURLOPT_USERPWD=>$env['ZOOM_CLIENT_ID'].':'.$env['ZOOM_CLIENT_SECRET'],
        CURLOPT_HTTPAUTH=>CURLAUTH_BASIC,CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,CURLOPT_SSL_VERIFYPEER=>true,
    ]);
    $body=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    curl_close($ch);
    $json=is_string($body)?json_decode($body,true):null;
    if($status!==200||!is_array($json)||empty($json['access_token']))
        throw new RuntimeException('Zoom OAuth failed (HTTP '.$status.')');
    $scopes=explode(' ',trim((string)($json['scope']??'')));
    return (string)$json['access_token'];
}
function zoomApi(string $token,string $method,string $path,?array $data=null,array $query=[]): array {
    if(!in_array($method,['GET','POST','DELETE'],true) ||
       !preg_match('~^/users/[^/?]+/meetings$|^/meetings/[0-9]+$~D',$path))
        throw new InvalidArgumentException('Unsupported Zoom endpoint');
    $url='https://api.zoom.us/v2'.$path;
    if($query)$url.='?'.http_build_query($query,'','&',PHP_QUERY_RFC3986);
    $ch=curl_init($url);
    if($ch===false)throw new RuntimeException('Zoom API connection failed');
    $opts=[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20,CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Content-Type: application/json']];
    if($data!==null)$opts[CURLOPT_POSTFIELDS]=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    curl_setopt_array($ch,$opts);
    $body=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    curl_close($ch);
    if($method==='DELETE'&&$status===404)return [];
    if($body===false||$status<200||$status>=300)
        throw new RuntimeException('Zoom meeting API failed (HTTP '.$status.')',$body===false?0:$status);
    if($status===204)return [];
    $json=json_decode($body,true);
    if(!is_array($json))throw new RuntimeException('Zoom meeting API returned invalid JSON');
    return $json;
}
function zoomCreateMeeting(string $token,string $host,string $teacher,string $startsAt,int $bookingId): array {
    $d=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$startsAt,new DateTimeZone('Asia/Tokyo'));
    if(!$d||$d->format('Y-m-d H:i:s')!==$startsAt)throw new InvalidArgumentException('Invalid meeting start');
    $data=[
        'topic'=>zoomMeetingTopic($teacher,$startsAt,$bookingId),
        'type'=>2,
        'start_time'=>$d->format('Y-m-d\TH:i:s'),
        'timezone'=>'Asia/Tokyo',
        'duration'=>50,
        'settings'=>[
            'use_pmi'=>false,
            'waiting_room'=>true,
            'join_before_host'=>false,
            'approval_type'=>2,
            'meeting_authentication'=>false
        ],
    ];
    return zoomMeetingParticipantDetails(zoomApi($token,'POST','/users/'.rawurlencode($host).'/meetings',$data));
}
function zoomMeetingParticipantDetails(array $meeting): array {
    $id=(string)($meeting['id']??'');
    $url=(string)($meeting['join_url']??'');
    if(!preg_match('/^[0-9]{8,20}$/D',$id)||
        !preg_match('~^https://(?:[a-z0-9-]+\.)*(?:zoom\.us|zoom\.com)/j/[0-9]+(?:\?[^\s]*)?$~iD',$url)){
        throw new RuntimeException('Zoom meeting participant link missing');
    }
    return ['meeting_id'=>$id,'join_url'=>$url];
}

function zoomFindBookingMeeting(string $token,string $host,int $bookingId): ?array {
    $path='/users/'.rawurlencode($host).'/meetings';
    $query=['type'=>'scheduled','page_size'=>100];
    do{
        $result=zoomApi($token,'GET',$path,null,$query);
        if(!is_array($result['meetings']??null))throw new RuntimeException('Zoom meeting list unavailable');
        foreach($result['meetings'] as $meeting){
            if(str_starts_with((string)($meeting['topic']??''),'丹青社カウンセリング #'.$bookingId.'｜')){
                return zoomMeetingParticipantDetails($meeting);
            }
        }
        $query['next_page_token']=(string)($result['next_page_token']??'');
    }while($query['next_page_token']!=='');
    return null;
}

function zoomDeleteMeeting(string $token,string $meetingId): void {
    if(!preg_match('/^[0-9]{8,20}$/D',$meetingId))throw new InvalidArgumentException('Invalid Zoom meeting ID');
    zoomApi($token,'DELETE','/meetings/'.$meetingId);
}

/**
 * Admin-only diagnostic; never returns secrets, token, meeting links or start_url.
 * Credentials remain in the server-side .env.
 */
function zoomAdminRoute(string $action,string $method): void {
    global $env;
    if($action==='corporateZoomHost'&&$method==='POST'){
        requireMasterAdmin();checkCsrf();
        $data=body();
        $host=$data['host_email']??'';
        if(!is_string($host)||!filter_var($host,FILTER_VALIDATE_EMAIL))fail('Zoomのホストメールアドレスをご確認ください');
        try{
            $token=zoomAccessToken($env);
            zoomApi($token,'GET','/users/'.rawurlencode($host).'/meetings',null,['type'=>'scheduled','page_size'=>1]);
        }catch(RuntimeException $error){
            if($error->getCode()===404)fail('このメールアドレスのユーザーは、現在のZoom APIアカウントで見つかりませんでした',404);
            fail('Zoomホストを確認できませんでした。'.$error->getMessage(),409);
        }
        if(!empty($data['save'])){
            $pdo=db();
            corporateZoomBookingTable($pdo);
            if(!(int)$pdo->query("SELECT GET_LOCK('hanamaru-corporate-zoom',3)")->fetchColumn())fail('Zoom会議を同期中です。少し待ってから保存してください',409);
            try{
                if($host!==corporateZoomHost($pdo,$env)){
                    $ambiguous=$pdo->query('SELECT 1 FROM corporate_booking_zoom WHERE creation_attempted=1 AND meeting_id IS NULL AND cancelled_at IS NULL LIMIT 1')->fetchColumn();
                    if($ambiguous)fail('結果を確認できていない会議があるため、現在のホストを先に確認してください',409);
                    $save=$pdo->prepare("INSERT INTO settings (`key`,`value`) VALUES ('corporate_zoom_host',?) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`)");
                    $save->execute([$host]);
                    $pdo->exec('UPDATE corporate_booking_zoom SET retry_at=NULL,last_error=NULL WHERE creation_attempted=0 AND meeting_id IS NULL');
                }
            }finally{
                $pdo->query("SELECT RELEASE_LOCK('hanamaru-corporate-zoom')");
            }
        }
        jsonOut(['ok'=>true]);
    }
    if($action!=='zoomConfigStatus' || $method!=='GET')return;
    requireMasterAdmin();
    $configured=zoomConfigured($env);
    $pdo=db();
    $host=corporateZoomHost($pdo,$env);
    $max=corporateMeetingCapacity();
    $summary=corporateZoomBookingStatus($pdo);
    [$previewSubject,$previewBody]=corporateBookingMailMessage([
        'booking_id'=>'見本','notice'=>'confirmed','teacher_name'=>'担当講師','customer_name'=>'相談者',
        'starts_at'=>'2026-12-20 10:00:00','zoom_join_url'=>'予約確定後に発行される参加URL',
    ],'customer');
    $result=['configured'=>$configured,'host_email'=>$host,
        'max_concurrent_meetings'=>$max,'api_implemented'=>true,
        'booking_integration_enabled'=>$configured,'bookings'=>$summary,
        'preview_subject'=>$previewSubject,'preview_body'=>$previewBody];
    if(($_GET['probe']??'')==='1'){
        if(!$configured){$result['connection']='not_configured';}
        else {
            try{
                $token=zoomAccessToken($env,$scopes);
                $result['connection']='authenticated';
                $result['can_create']=array_intersect($scopes,['meeting:write:admin','meeting:write:meeting:admin','meeting:write:meeting','meeting:write'])!==[];
                $result['has_list_scope']=array_intersect($scopes,['meeting:read:admin','meeting:read:list_meetings:admin','meeting:read:list_meetings','meeting:read'])!==[];
                try{
                    zoomApi($token,'GET','/users/'.rawurlencode($host).'/meetings',null,['type'=>'scheduled','page_size'=>1]);
                    $result['can_list']=true;
                }catch(RuntimeException $e){
                    $result['can_list']=false;
                    $result['list_status']=$e->getCode();
                }
            }catch(Throwable $e){
                error_log('[zoom] admin connection check failed');
                $result['connection']='failed';
            }
        }
    }
    jsonOut($result);
}
