<?php
declare(strict_types=1);
/**
 * Optional email ownership check for corporate attendees.
 * Enable with CORPORATE_EMAIL_VERIFICATION=required plus Mailgun env settings.
 * Does not activate any campaign and does not send mail unless configured.
 */
function corporateEmailVerificationRequired(): bool {
    return setting('CORPORATE_EMAIL_VERIFICATION','off')==='required';
}
function corporateEmailReady(): bool {
    return corporateEmailConfig()!==null;
}
function corporateEmailEnvironmentConfig(): array {
    return ['key'=>setting('CORPORATE_MAILGUN_API_KEY'),'domain'=>setting('CORPORATE_MAILGUN_DOMAIN'),
        'from'=>setting('CORPORATE_MAIL_FROM'),'region'=>setting('CORPORATE_MAILGUN_REGION','us')];
}
function corporateEmailConfigValid(array $config): bool {
    return is_string($config['key']??null)&&preg_match('/^[\x21-\x7e]{1,250}$/D',$config['key'])===1&&
        is_string($config['domain']??null)&&preg_match('/^[a-z0-9.-]{3,253}$/iD',$config['domain'])===1&&
        is_string($config['from']??null)&&filter_var($config['from'],FILTER_VALIDATE_EMAIL)!==false&&
        in_array($config['region']??null,['us','eu'],true);
}
function corporateEmailConfigPath(): string {
    return dirname(__DIR__).'/storage/corporate-mail.json';
}
function corporateEmailConfig(): ?array {
    $environment=corporateEmailEnvironmentConfig();
    if(corporateEmailConfigValid($environment))return $environment;
    $path=corporateEmailConfigPath();
    if(!is_readable($path))return null;
    $json=file_get_contents($path,false,null,0,3000);
    $local=is_string($json)?json_decode($json,true):null;
    return is_array($local)&&corporateEmailConfigValid($local)?$local:null;
}
function corporateEmailVerified(array $campaign,string $email): bool {
    return !corporateEmailVerificationRequired() ||
      (!empty($campaign['id']) &&
       (int)($_SESSION['corporate_email_verified_campaign']??0)===(int)$campaign['id'] &&
       (string)($_SESSION['corporate_email_verified']??'')===$email &&
       (int)($_SESSION['corporate_email_verified_until']??0)>=time());
}
function corporateEmailDeliver(string $address,string $subject,string $message,bool $track=true): bool {
    $config=corporateEmailConfig();
    if(!$config)return false;
    $domain=$config['domain'];
    $region=$config['region']==='eu'?'api.eu.mailgun.net':'api.mailgun.net';
    $fields=['from'=>$config['from'],'to'=>$address,'subject'=>$subject,'text'=>$message];
    if(!$track)$fields['o:tracking']='no';
    $ch=curl_init('https://'.$region.'/v3/'.$domain.'/messages');
    curl_setopt_array($ch,[
        CURLOPT_POST=>true,
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_CONNECTTIMEOUT=>5,
        CURLOPT_TIMEOUT=>12,
        CURLOPT_USERPWD=>'api:'.$config['key'],
        CURLOPT_POSTFIELDS=>http_build_query($fields),
    ]);
    $response=curl_exec($ch);
    $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $response!==false&&$status>=200&&$status<300;
}
function corporateEmailSend(string $address,string $code): bool {
    return corporateEmailDeliver(
        $address,'【ハナマルキャリア】メールアドレス確認コード',
        "丹青社向けキャリア相談の確認コード：{$code}\n\n有効期限：10分\n\nお心当たりがない場合は、このメールを破棄してください。\n"
    );
}
function corporateEmailRoute(string $action,string $method): void {
    if($action==='corporateEmailPolicy' && $method==='GET'){
        jsonOut(['verification_required'=>corporateEmailVerificationRequired()]);
    }
    if($action==='corporateEmailStatus' && $method==='GET'){
        requireMasterAdmin();
        jsonOut(['verification_required'=>corporateEmailVerificationRequired(),
            'delivery_ready'=>corporateEmailReady()]);
    }
    if($action==='corporateEmailSendCode' && $method==='POST'){
        checkCsrf();
        if(!corporateEmailVerificationRequired())fail('メール確認は現在不要です',409);
        if(!corporateEmailReady())fail('確認メールの送信設定が未完了です。管理者にご連絡ください',503);
        $v=body();
        $campaign=corporateCampaign();
        requireCorporateBookingIntake($campaign);
        $email=strtolower(trim((string)($v['email']??'')));
        if(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>254)fail('メールアドレスをご確認ください');
        if((int)($campaign['roster_required']??0)===1){
            $q=db()->prepare('SELECT COUNT(*) FROM corporate_invitees WHERE campaign_id=? AND email=? AND active=1');
            $q->execute([(int)$campaign['id'],$email]);
            if(!$q->fetchColumn())fail('このメールアドレスは対象者名簿に登録されていません',403);
        }
        if(time()-(int)($_SESSION['corporate_email_last_sent']??0)<60)
            fail('確認コードの再送は1分後に行ってください',429);
        $code=(string)random_int(100000,999999);
        $nonce=bin2hex(random_bytes(16));
        $hash=hash_hmac('sha256',$code,$nonce);
        // Do not store the plaintext OTP in the database or client browser.
        if(!corporateEmailSend($email,$code))fail('確認メールを送信できません。管理者にご連絡ください',503);
        $_SESSION['corporate_email_pending']=[
            'campaign_id'=>(int)$campaign['id'],'email'=>$email,
            'nonce'=>$nonce,'hash'=>$hash,'expires'=>time()+600,'attempts'=>0
        ];
        $_SESSION['corporate_email_last_sent']=time();
        unset($_SESSION['corporate_email_verified'],$_SESSION['corporate_email_verified_campaign'],
            $_SESSION['corporate_email_verified_until']);
        jsonOut(['ok'=>true,'expires_in_seconds'=>600]);
    }
    if($action==='corporateEmailVerifyCode' && $method==='POST'){
        checkCsrf();$v=body();
        $code=trim((string)($v['code']??''));
        $pending=$_SESSION['corporate_email_pending']??null;
        if(!is_array($pending)||(int)($pending['expires']??0)<time())fail('確認コードの有効期限が切れています。再送してください',410);
        if((int)($pending['attempts']??0)>=5)fail('確認回数の上限です。確認コードを再送してください',429);
        $_SESSION['corporate_email_pending']['attempts']++;
        if(!preg_match('/^\d{6}$/D',$code) ||
           !hash_equals((string)$pending['hash'],hash_hmac('sha256',$code,(string)$pending['nonce'])))
            fail('確認コードが正しくありません',401);
        session_regenerate_id(true);
        $_SESSION['corporate_email_verified']=$pending['email'];
        $_SESSION['corporate_email_verified_campaign']=$pending['campaign_id'];
        $_SESSION['corporate_email_verified_until']=time()+1800;
        unset($_SESSION['corporate_email_pending']);
        jsonOut(['ok'=>true]);
    }
}
