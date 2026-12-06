<?php
declare(strict_types=1);
const CORPORATE_EMAIL_SENDER_NAME = 'ハナマルキャリア相談事務局';

/**
 * Optional email ownership check for corporate attendees.
 * Enable with CORPORATE_EMAIL_VERIFICATION=required and a configured mail transport.
 * Does not activate any campaign and does not send mail unless configured.
 */
function corporateEmailVerificationRequired(): bool {
    return setting('CORPORATE_EMAIL_VERIFICATION','off')==='required';
}
function corporateEmailReady(): bool {
    return corporateEmailConfig()!==null;
}
function corporateEmailEnvironmentConfig(): array {
    return [
        'method'=>setting('CORPORATE_MAIL_METHOD','sendmail'),
        'from'=>setting('CORPORATE_MAIL_FROM'),
        'host'=>setting('CORPORATE_SMTP_HOST'),
        'port'=>setting('CORPORATE_SMTP_PORT','587'),
        'encryption'=>setting('CORPORATE_SMTP_ENCRYPTION','starttls'),
        'username'=>setting('CORPORATE_SMTP_USERNAME'),
        'password'=>setting('CORPORATE_SMTP_PASSWORD'),
    ];
}
function corporateEmailConfigValid(array $config): bool {
    if(!is_string($config['from']??null)||!filter_var($config['from'],FILTER_VALIDATE_EMAIL))return false;
    if(($config['method']??'')==='sendmail')return corporateEmailSendmailAvailable();
    return ($config['method']??'')==='smtp'&&
        is_string($config['host']??null)&&filter_var($config['host'],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME)!==false&&
        filter_var($config['port']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>65535]])!==false&&
        in_array($config['encryption']??null,['starttls','tls'],true)&&
        is_string($config['username']??null)&&is_string($config['password']??null)&&
        strlen($config['username'])<=254&&strlen($config['password'])<=512&&
        !preg_match('/[\x00-\x1f\x7f]/',$config['username'].$config['password'])&&
        (($config['username']==='')===($config['password']===''));
}
function corporateEmailSendmailAvailable(): bool {
    return corporateEmailNativeSendmailAvailable()||corporateEmailHostSocket()!==null;
}
function corporateEmailNativeSendmailAvailable(): bool {
    if(!function_exists('mail'))return false;
    return preg_match('/^\s*(\/[^\s]+)(?:\s|$)/',(string)ini_get('sendmail_path'),$match)===1&&is_executable($match[1]);
}
function corporateEmailHostSocket(): ?string {
    $path='/run/hanamaru-mail/smtp.sock';
    return @filetype($path)==='socket'?$path:null;
}
function corporateEmailConfigPath(): string {
    return dirname(__DIR__).'/storage/corporate-mail.json';
}
function corporateEmailConfig(): ?array {
    $environment=corporateEmailEnvironmentConfig();
    if(corporateEmailConfigValid($environment))return $environment;
    $path=corporateEmailConfigPath();
    if(is_readable($path)){
        $json=file_get_contents($path,false,null,0,3000);
        $local=is_string($json)?json_decode($json,true):null;
        if(is_array($local)&&corporateEmailConfigValid($local))return $local;
    }
    $from=getenv('HANAMARU_HOST_MAIL_FROM');
    return corporateEmailHostSocket()!==null&&filter_var($from,FILTER_VALIDATE_EMAIL)
        ?['method'=>'sendmail','from'=>$from]:null;
}
function corporateEmailVerified(array $campaign,string $email): bool {
    return !corporateEmailVerificationRequired() ||
      (!empty($campaign['id']) &&
       (int)($_SESSION['corporate_email_verified_campaign']??0)===(int)$campaign['id'] &&
       (string)($_SESSION['corporate_email_verified']??'')===$email &&
       (int)($_SESSION['corporate_email_verified_until']??0)>=time());
}
function corporateEmailSmtp(array $config,array $request,?array &$diagnostics=null): bool {
    $options=[CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>12,CURLOPT_RETURNTRANSFER=>true];
    if($config['method']==='sendmail'){
        $socket=corporateEmailHostSocket();
        if($socket===null)return false;
        $url='smtp://localhost';
        $options+=[CURLOPT_UNIX_SOCKET_PATH=>$socket,CURLOPT_PROXY=>''];
    }else{
        $scheme=$config['encryption']==='tls'?'smtps':'smtp';
        $url=$scheme.'://'.$config['host'].':'.(int)$config['port'];
        $options+=[CURLOPT_USE_SSL=>CURLUSESSL_ALL,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2];
        if($config['username']!=='')$options+=[CURLOPT_USERNAME=>$config['username'],CURLOPT_PASSWORD=>$config['password']];
    }
    $ch=curl_init($url);
    if($ch===false)return false;
    try{
        if(curl_setopt_array($ch,$options+$request)&&curl_exec($ch)!==false)return true;
        $diagnostics=['curl'=>curl_errno($ch),'smtp'=>(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE)];
        return false;
    }finally{curl_close($ch);}
}
function corporateEmailFromHeader(string $address): string {
    $sender=mb_encode_mimeheader(CORPORATE_EMAIL_SENDER_NAME,'UTF-8','B',"\r\n",6);
    return $sender.' <'.$address.'>';
}
function corporateEmailDeliver(string $address,string $subject,string $message,array $bcc=[]): bool {
    $config=corporateEmailConfig();
    if(!$config||!filter_var($address,FILTER_VALIDATE_EMAIL))return false;
    $recipients=[$address];
    foreach($bcc as $copy){
        if(!is_string($copy)||!filter_var($copy,FILTER_VALIDATE_EMAIL))return false;
        if(!in_array(strtolower($copy),array_map('strtolower',$recipients),true))$recipients[]=$copy;
    }
    $from=$config['from'];
    $subject=mb_encode_mimeheader(str_replace(["\r","\n"],' ',$subject),'UTF-8','B',"\r\n");
    $body=chunk_split(base64_encode($message),76,"\r\n");
    $headers=['From'=>corporateEmailFromHeader($from),'MIME-Version'=>'1.0','Content-Type'=>'text/plain; charset=UTF-8','Content-Transfer-Encoding'=>'base64'];
    if($config['method']==='sendmail'&&corporateEmailNativeSendmailAvailable()){
        if(count($recipients)>1)$headers['Bcc']=implode(', ',array_slice($recipients,1));
        return mail($address,$subject,$body,$headers,'-f'.escapeshellarg($from));
    }

    $headers+=['To'=>$address,'Subject'=>$subject,'Date'=>gmdate(DATE_RFC2822),
        'Message-ID'=>'<'.bin2hex(random_bytes(16)).'@'.substr(strrchr($from,'@'),1).'>'];
    $data='';
    foreach($headers as $name=>$value)$data.="{$name}: {$value}\r\n";
    $data.="\r\n".$body;
    $stream=fopen('php://temp','w+b');
    if($stream===false)return false;
    try{
        if(fwrite($stream,$data)!==strlen($data)||!rewind($stream))return false;
        return corporateEmailSmtp($config,[CURLOPT_UPLOAD=>true,CURLOPT_INFILE=>$stream,
            CURLOPT_INFILESIZE=>strlen($data),CURLOPT_MAIL_FROM=>'<'.$from.'>',
            CURLOPT_MAIL_RCPT=>array_map(static fn($email)=>'<'.$email.'>',$recipients)]);
    }finally{
        fclose($stream);
    }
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
