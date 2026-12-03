<?php
declare(strict_types=1);

function adminInvitationDb(): PDO {
    $pdo=db();
    if($pdo->query("SELECT 1 FROM information_schema.TABLES
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='admin_invitations'")->fetchColumn())return $pdo;
    $pdo->exec('CREATE TABLE IF NOT EXISTS admin_invitations (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(254) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL UNIQUE,
        token_hash BINARY(32) NULL UNIQUE,
        issued_at DATETIME NULL,
        expires_at DATETIME NULL,
        admin_user_id BIGINT UNSIGNED NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    return $pdo;
}

function adminInvitationIssue(string $email,bool $resend): string {
    $token=bin2hex(random_bytes(32));
    $pdo=adminInvitationDb();
    $pdo->beginTransaction();
    try{
        $q=$pdo->prepare('INSERT INTO admin_invitations(email) VALUES(?) ON DUPLICATE KEY UPDATE id=id');
        $q->execute([$email]);
        $q=$pdo->prepare('SELECT id,admin_user_id,token_hash IS NOT NULL AND expires_at>NOW() AS pending
            FROM admin_invitations WHERE email=? FOR UPDATE');
        $q->execute([$email]);
        $invite=$q->fetch();
        if($invite['admin_user_id']!==null || (!$resend && $invite['pending'])){
            $pdo->rollBack();
            fail($invite['admin_user_id']!==null?'このメールアドレスは登録済みです':'招待済みです。招待一覧から再送してください',409);
        }
        $q=$pdo->prepare('UPDATE admin_invitations SET email=?,token_hash=?,issued_at=NOW(),
            expires_at=DATE_ADD(NOW(), INTERVAL 48 HOUR) WHERE id=?');
        $q->execute([$email,hash('sha256',$token,true),$invite['id']]);
        $pdo->commit();
    }catch(Throwable $e){
        if($pdo->inTransaction())$pdo->rollBack();
        throw $e;
    }
    return $token;
}

function adminInvitationsRoute(string $action,string $method): void {
    if($action==='adminInvitations' && $method==='GET'){
        requireMasterAdmin();
        $rows=adminInvitationDb()->query("SELECT i.id,i.email,i.expires_at,u.login_id,
            CASE WHEN i.admin_user_id IS NOT NULL THEN 'registered'
                 WHEN i.token_hash IS NULL THEN 'revoked'
                 WHEN i.expires_at<=NOW() THEN 'expired' ELSE 'pending' END AS status
            FROM admin_invitations i LEFT JOIN admin_users u ON u.id=i.admin_user_id
            ORDER BY i.issued_at DESC,i.id DESC")->fetchAll();
        jsonOut(['invitations'=>$rows]);
    }
    if($action==='adminInvitationSend' && $method==='POST'){
        requireMasterAdmin();
        checkCsrf();
        $data=body();
        $email=is_string($data['email']??null)?trim($data['email']):'';
        if(strlen($email)>254||!filter_var($email,FILTER_VALIDATE_EMAIL))fail('メールアドレスをご確認ください');
        $token=adminInvitationIssue($email,($data['resend']??false)===true);
        $baseUrl=rtrim(setting('APP_URL','https://hanamaru.uzero.style'),'/');
        $url=$baseUrl.'/admin/invite#'.$token;
        $subject='【ハナマルキャリア】管理者アカウントのご招待';
        $message="ハナマルキャリアの予約管理画面に招待されました。\n\n".
            "次のリンクから、表示名・ログインID・パスワードを登録してください。\n{$url}\n\n".
            "リンクは発行から48時間有効で、1回だけ使えます。\nお心当たりがない場合は、このメールを破棄してください。\n";
        $mailReady=corporateEmailReady();
        if($mailReady && corporateEmailDeliver($email,$subject,$message,false))jsonOut(['sent'=>true]);
        jsonOut(['sent'=>false,'mail_ready'=>$mailReady,'draft'=>[
            'email'=>$email,'subject'=>$subject,'message'=>$message,
        ]]);
    }
    if($action==='adminInvitationRevoke' && $method==='POST'){
        requireMasterAdmin();
        checkCsrf();
        $id=(int)(body()['id']??0);
        $q=adminInvitationDb()->prepare('UPDATE admin_invitations SET token_hash=NULL
            WHERE id=? AND token_hash IS NOT NULL AND expires_at>NOW()');
        $q->execute([$id]);
        if($q->rowCount()!==1)fail('この招待は既に無効、または登録済みです',409);
        jsonOut(['ok'=>true]);
    }
    if(in_array($action,['adminInvitationCheck','adminInvitationAccept'],true) && $method==='POST'){
        checkCsrf();
        $data=body();
        $token=$data['token']??'';
        $invalid='招待リンクが無効か、有効期限が切れています。管理者に再発行をご依頼ください。';
        if(!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token))fail($invalid,410);
        $hash=hash('sha256',$token,true);
        $pdo=adminInvitationDb();
        $q=$pdo->prepare('SELECT id FROM admin_invitations WHERE token_hash=? AND expires_at>NOW()');
        $q->execute([$hash]);
        $id=(int)$q->fetchColumn();
        if(!$id)fail($invalid,410);
        if($action==='adminInvitationCheck')jsonOut(['ok'=>true]);
        [$login,$name]=adminUserDetails($data);
        $password=$data['password']??'';
        if(!is_string($password)||str_contains($password,"\0")||mb_strlen($password)<12||strlen($password)>72){
            fail('パスワードは12文字以上、72バイト以内にしてください');
        }
        $passwordHash=password_hash($password,PASSWORD_DEFAULT);
        $pdo->beginTransaction();
        try{
            $q=$pdo->prepare('SELECT token_hash,expires_at>NOW() AS valid FROM admin_invitations WHERE id=? FOR UPDATE');
            $q->execute([$id]);
            $invite=$q->fetch();
            if(!$invite || !$invite['valid'] || !hash_equals((string)$invite['token_hash'],$hash)){
                $pdo->rollBack();
                fail($invalid,410);
            }
            $userId=adminUserInsert($pdo,$login,$name,$passwordHash);
            $q=$pdo->prepare('UPDATE admin_invitations SET token_hash=NULL,admin_user_id=? WHERE id=?');
            $q->execute([$userId,$id]);
            $pdo->commit();
        }catch(Throwable $e){
            if($pdo->inTransaction())$pdo->rollBack();
            if($e instanceof PDOException && (int)($e->errorInfo[1]??0)===1062)fail('そのログインIDは既に登録されています',409);
            throw $e;
        }
        jsonOut(['ok'=>true],201);
    }
}
