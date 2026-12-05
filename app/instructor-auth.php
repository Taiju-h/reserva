<?php
declare(strict_types=1);

final class InstructorAccountError extends RuntimeException {}

function instructorEmailDb(): PDO {
    $pdo = db();
    static $ready = false;
    if (!$ready) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS teacher_email_logins (
            teacher_id BIGINT UNSIGNED PRIMARY KEY,
            email VARCHAR(254) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL UNIQUE,
            temporary_hash VARCHAR(255) NULL,
            temporary_expires_at DATETIME NULL,
            issued_at DATETIME NULL,
            failed_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            failed_until DATETIME NULL,
            FOREIGN KEY(teacher_id) REFERENCES teachers(id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $ready = true;
    }
    return $pdo;
}

function instructorAccountTransaction(int $id, callable $work): mixed {
    $pdo = instructorEmailDb();
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT id,name,active FROM teachers WHERE id=? FOR UPDATE');
        $q->execute([$id]);
        $result = $work($pdo, $q->fetch() ?: null);
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function instructorSession(): ?array {
    $id = (int)($_SESSION['teacher_user_id'] ?? 0);
    $version = (int)($_SESSION['teacher_version'] ?? 0);
    if ($id < 1 || $version < 1) return null;
    $q = db()->prepare('SELECT a.teacher_id,a.version,t.name FROM teacher_logins a
        JOIN teachers t ON t.id=a.teacher_id WHERE a.teacher_id=? AND a.version=?
          AND a.active=1 AND t.active=1');
    $q->execute([$id, $version]);
    return $q->fetch() ?: null;
}

function instructorRequire(): array {
    $teacher = instructorSession();
    if (!$teacher) fail('先生のログインが必要です', 401);
    return $teacher;
}

function instructorSetSession(array $account): void {
    session_regenerate_id(true);
    unset($_SESSION['instructor_password_setup'], $_SESSION['instructor_failures'], $_SESSION['instructor_failed_at']);
    $_SESSION['teacher_user_id'] = (int)$account['teacher_id'];
    $_SESSION['teacher_version'] = (int)$account['version'];
}

function instructorPendingSetup(): ?array {
    $pending = $_SESSION['instructor_password_setup'] ?? null;
    if (!$pending) return null;
    $q = instructorEmailDb()->prepare('SELECT e.temporary_hash FROM teacher_email_logins e
        JOIN teachers t ON t.id=e.teacher_id AND t.active=1
        WHERE e.teacher_id=? AND e.temporary_expires_at>NOW()');
    $q->execute([$pending['id']]);
    $hash = $q->fetchColumn();
    if ($pending['until'] > time() && is_string($hash) && hash_equals($pending['hash'], $hash)) return $pending;
    unset($_SESSION['instructor_password_setup']);
    return null;
}

function instructorRegisteredEmailTeacher(PDO $pdo, string $email): int {
    $q = $pdo->prepare("SELECT t.id,a.active AS login_active,e.teacher_id AS email_owner,
        e.temporary_hash IS NOT NULL AS has_invitation
        FROM corporate_campaigns c
        JOIN corporate_teachers ct ON ct.campaign_id=c.id AND ct.enabled=1
        JOIN teachers t ON t.id=ct.teacher_id AND t.active=1
        LEFT JOIN teacher_logins a ON a.teacher_id=t.id
        LEFT JOIN teacher_email_logins e ON e.teacher_id=t.id
        LEFT JOIN settings s ON s.`key`=CONCAT('corporate_mail_teacher_',t.id)
        WHERE c.code='tanseisha' AND BINARY LOWER(TRIM(COALESCE(e.email,s.`value`)))=BINARY ?
        LIMIT 2");
    $q->execute([$email]);
    $matches = $q->fetchAll();
    if (count($matches) !== 1) return 0;
    $teacher = $matches[0];
    if ($teacher['login_active'] !== null) {
        return $teacher['login_active'] ? (int)$teacher['id'] : 0;
    }
    return !$teacher['email_owner'] || $teacher['has_invitation'] ? (int)$teacher['id'] : 0;
}

function instructorIssuePassword(int $id, string $email, bool $selfService = false): void {
    if (!instructorAssigned(corporateCampaign(), $id)) {
        throw new InstructorAccountError('案件の担当講師に指定してから発行してください', 403);
    }
    if (!corporateEmailReady()) throw new InstructorAccountError('メール送信の設定を確認してください', 503);
    instructorAccountTransaction($id, static function (PDO $pdo, ?array $teacher) use ($id, $email, $selfService): void {
        if (empty($teacher['active'])) throw new InstructorAccountError('有効な先生を指定してください', 404);
        if ($selfService && instructorRegisteredEmailTeacher($pdo, $email) !== $id) {
            throw new InstructorAccountError('発行対象のメールアドレスではありません', 403);
        }
        $minutes = $selfService ? 5 : 1;
        $q = $pdo->prepare("SELECT issued_at>NOW()-INTERVAL {$minutes} MINUTE
            FROM teacher_email_logins WHERE teacher_id=?");
        $q->execute([$id]);
        if ($q->fetchColumn()) throw new InstructorAccountError("仮パスワードを再発行できるのは{$minutes}分後です", 429);

        $q = $pdo->prepare('SELECT teacher_id FROM teacher_email_logins WHERE email=?');
        $q->execute([$email]);
        $owner = $q->fetchColumn();
        if ($owner && (int)$owner !== $id) throw new InstructorAccountError('このメールアドレスは別の先生に登録済みです', 409);

        $password = bin2hex(random_bytes(12));
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $q = $pdo->prepare('SELECT teacher_id FROM teacher_email_logins WHERE teacher_id=?');
        $q->execute([$id]);
        if ($q->fetchColumn()) {
            $resetFailures = $selfService ? '' : ',failed_attempts=0,failed_until=NULL';
            $q = $pdo->prepare('UPDATE teacher_email_logins SET email=?,temporary_hash=?,
                temporary_expires_at=NOW()+INTERVAL 24 HOUR,issued_at=NOW()'.$resetFailures.' WHERE teacher_id=?');
            $q->execute([$email, $hash, $id]);
        } else {
            $q = $pdo->prepare('INSERT INTO teacher_email_logins (teacher_id,email,temporary_hash,temporary_expires_at,issued_at)
                VALUES(?,?,?,NOW()+INTERVAL 24 HOUR,NOW())');
            $q->execute([$id, $email, $hash]);
        }
        $url = rtrim(setting('APP_URL', 'https://hanamaru.uzero.style'), '/').'/instructor';
        $message = "{$teacher['name']} 先生\n\n先生専用のスケジュール登録ページをご案内します。\n\n".
            "ログインページ：{$url}\nメールアドレス：{$email}\n仮パスワード：{$password}\n\n".
            "仮パスワードは発行から24時間有効です。ログインしたら、ご自身のパスワードを設定してください。\n".
            "入力した空き枠は、先生専用画面から追加・停止できます。\n\n".
            "心当たりがない場合は、事務局へご連絡ください。\n";
        if (!corporateEmailDeliver($email, '【ハナマルキャリア】先生専用ページの仮パスワード', $message)) {
            throw new InstructorAccountError('メールを送信できませんでした。送信設定をご確認ください', 503);
        }
    });
}

function instructorRequestPassword(string $email): void {
    // Suppress repeated clicks and keep the same reply for all submitted addresses.
    if (time() - (int)($_SESSION['instructor_password_request_at'] ?? 0) < 15) return;
    $_SESSION['instructor_password_request_at'] = time();
    $id = instructorRegisteredEmailTeacher(instructorEmailDb(), $email);
    if (!$id) return;

    try {
        instructorIssuePassword($id, $email, true);
    } catch (InstructorAccountError $e) {
        if ($e->getCode() === 503) error_log('[reserva] Instructor self-service mail delivery failed.');
    } catch (PDOException $e) {
        // A concurrent registration may have bound the address to another account.
        if ((int)($e->errorInfo[1] ?? 0) !== 1062) throw $e;
    }
}

function instructorEmailAuthentication(string $address, string $password): array {
    $q = instructorEmailDb()->prepare('SELECT teacher_id FROM teacher_email_logins WHERE email=?');
    $q->execute([$address]);
    $id = (int)$q->fetchColumn();
    if (!$id) {
        password_verify($password, '$2y$12$PaBH1x.yGR37x3ZYzXNEFOp3ZBg1DVALFLrSHCBVaFJSXDQMNE4E2');
        return [];
    }

    return instructorAccountTransaction($id, static function (PDO $pdo, ?array $teacher) use ($id, $address, $password): array {
        if (empty($teacher['active'])) return [];
        $q = $pdo->prepare('SELECT e.temporary_hash,e.temporary_expires_at>NOW() AS temporary_valid,
            IF(e.failed_until>NOW(),e.failed_attempts,0) AS recent_failures,
            a.password_hash,a.active,a.version
            FROM teacher_email_logins e LEFT JOIN teacher_logins a ON a.teacher_id=e.teacher_id
            WHERE e.teacher_id=? AND e.email=?');
        $q->execute([$id, $address]);
        $account = $q->fetch();
        if (!$account) return [];
        if ((int)$account['recent_failures'] >= 8) return ['locked' => true];

        $temporary = $account['temporary_valid'] && password_verify($password, $account['temporary_hash']);
        $permanent = !$temporary && $account['active'] && password_verify($password, $account['password_hash']);
        if (!$temporary && !$permanent) {
            $q = $pdo->prepare('UPDATE teacher_email_logins SET failed_attempts=?,
                failed_until=IF(failed_until>NOW(),failed_until,NOW()+INTERVAL 15 MINUTE) WHERE teacher_id=?');
            $q->execute([(int)$account['recent_failures'] + 1, $id]);
            return [];
        }
        $pdo->prepare('UPDATE teacher_email_logins SET failed_attempts=0,failed_until=NULL WHERE teacher_id=?')->execute([$id]);
        return ['teacher_id' => $id, 'version' => $account['version'],
            'setup_hash' => $temporary ? $account['temporary_hash'] : null];
    });
}

function instructorFinishPassword(string $password, array $pending): array {
    $id = (int)$pending['id'];
    return instructorAccountTransaction($id, static function (PDO $pdo, ?array $teacher) use ($id, $password, $pending): array {
        $q = $pdo->prepare('SELECT temporary_hash FROM teacher_email_logins WHERE teacher_id=? AND temporary_expires_at>NOW()');
        $q->execute([$id]);
        $hash = $q->fetchColumn();
        if (empty($teacher['active']) || !is_string($hash) || !hash_equals($pending['hash'], $hash)) {
            throw new InstructorAccountError('初回設定の期限が切れました。改めてログインしてください', 410);
        }
        if (password_verify($password, $hash)) {
            throw new InstructorAccountError('仮パスワードとは異なるパスワードを設定してください', 400);
        }

        $q = $pdo->prepare('SELECT version FROM teacher_logins WHERE teacher_id=?');
        $q->execute([$id]);
        $version = $q->fetchColumn();
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        if ($version) {
            $pdo->prepare('UPDATE teacher_logins SET password_hash=?,active=1,version=version+1 WHERE teacher_id=?')
                ->execute([$passwordHash, $id]);
        } else {
            $pdo->prepare('INSERT INTO teacher_logins(teacher_id,login_id,password_hash) VALUES(?,?,?)')
                ->execute([$id, 'email:'.$id, $passwordHash]);
        }
        $pdo->prepare('UPDATE teacher_email_logins SET temporary_hash=NULL,temporary_expires_at=NULL WHERE teacher_id=?')
            ->execute([$id]);
        return ['teacher_id' => $id, 'version' => (int)$version + 1];
    });
}

function instructorRevokeTemporary(PDO $pdo, int $id): void {
    $pdo->prepare('UPDATE teacher_email_logins SET temporary_hash=NULL,temporary_expires_at=NULL WHERE teacher_id=?')
        ->execute([$id]);
}

function instructorLegacyAccountSave(array $data): void {
    $id = (int)($data['teacher_id'] ?? 0);
    $login = strtolower(trim((string)($data['login_id'] ?? '')));
    $password = $data['password'] ?? '';
    $active = !empty($data['active']) ? 1 : 0;
    if ($id < 1 || !preg_match('/^[a-z0-9_.-]{3,100}$/D', $login)) fail('先生IDまたはログインIDが不正です');
    if (!is_string($password) || str_contains($password, "\0") ||
        ($password !== '' && (strlen($password) < 12 || strlen($password) > 72))) {
        fail('パスワードは12文字以上、72バイト以内にしてください');
    }

    instructorAccountTransaction($id, static function (PDO $pdo, ?array $teacher) use ($id, $login, $password, $active): void {
        if (empty($teacher['active'])) throw new InstructorAccountError('有効な先生を指定してください', 404);
        $q = $pdo->prepare('SELECT password_hash FROM teacher_logins WHERE teacher_id=?');
        $q->execute([$id]);
        $hash = $q->fetchColumn();
        if (!$hash && $password === '') throw new InstructorAccountError('新規登録では12文字以上のパスワードが必要です', 400);
        $updatedHash = $password === '' ? $hash : password_hash($password, PASSWORD_DEFAULT);
        if ($hash) {
            $pdo->prepare('UPDATE teacher_logins SET login_id=?,password_hash=?,active=?,version=version+1 WHERE teacher_id=?')
                ->execute([$login, $updatedHash, $active, $id]);
        } else {
            $pdo->prepare('INSERT INTO teacher_logins(teacher_id,login_id,password_hash,active) VALUES(?,?,?,?)')
                ->execute([$id, $login, $updatedHash, $active]);
        }
        if (!$active) instructorRevokeTemporary($pdo, $id);
    });
}

function instructorAuthRoute(string $action, string $method): void {
    if ($action === 'instructorSession' && $method === 'GET') {
        jsonOut(['csrf' => csrf(), 'authenticated' => instructorSession() !== null,
            'password_setup' => instructorPendingSetup() !== null]);
    }
    if ($action === 'instructorAccounts' && $method === 'GET') {
        requireMasterAdmin();
        $campaign = corporateCampaign();
        $q = instructorEmailDb()->prepare("SELECT t.id AS teacher_id,t.name,a.login_id,
            COALESCE(a.active,0) AS active,ct.enabled AS assigned,e.email,
            CASE WHEN e.temporary_hash IS NULL THEN NULL
                WHEN e.temporary_expires_at>NOW() THEN 'pending' ELSE 'expired' END AS invitation,
            e.temporary_expires_at,COALESCE(s.`value`,'') AS registered_email
            FROM teachers t LEFT JOIN teacher_logins a ON a.teacher_id=t.id
            LEFT JOIN teacher_email_logins e ON e.teacher_id=t.id
            LEFT JOIN corporate_teachers ct ON ct.teacher_id=t.id AND ct.campaign_id=?
            LEFT JOIN settings s ON s.`key`=CONCAT('corporate_mail_teacher_',t.id)
            WHERE t.active=1 AND (ct.enabled=1 OR a.teacher_id IS NOT NULL OR e.teacher_id IS NOT NULL)
            ORDER BY t.name,t.id");
        $q->execute([(int)($campaign['id'] ?? 0)]);
        jsonOut(['accounts' => $q->fetchAll(), 'mail_ready' => corporateEmailReady()]);
    }
    if ($method !== 'POST' || !in_array($action, [
        'instructorAccountSend', 'instructorAccountDisable', 'instructorAccountSave',
        'instructorLogin', 'instructorPasswordRequest', 'instructorPasswordSet', 'instructorLogout',
    ], true)) return;

    checkCsrf();
    $data = body();
    if ($action === 'instructorPasswordRequest') {
        $email = is_string($data['email'] ?? null) ? strtolower(trim($data['email'])) : '';
        if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) fail('メールアドレスをご確認ください');
        if (!corporateEmailReady()) fail('メール送信を利用できません。事務局へご確認ください', 503);
        instructorRequestPassword($email);
        jsonOut(['ok' => true]);
    }
    try {
        if (in_array($action, ['instructorAccountSend', 'instructorAccountDisable', 'instructorAccountSave'], true)) {
            requireMasterAdmin();
            $id = (int)($data['teacher_id'] ?? 0);
            if ($id < 1) fail('先生を選択してください');
            if ($action === 'instructorAccountSave') {
                instructorLegacyAccountSave($data);
            } elseif ($action === 'instructorAccountSend') {
                $email = is_string($data['email'] ?? null) ? strtolower(trim($data['email'])) : '';
                if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) fail('メールアドレスをご確認ください');
                instructorIssuePassword($id, $email);
            } else {
                instructorAccountTransaction($id, static function (PDO $pdo, ?array $teacher) use ($id): void {
                    if (!$teacher) throw new InstructorAccountError('先生が見つかりません', 404);
                    $pdo->prepare('UPDATE teacher_logins SET active=0,version=version+1 WHERE teacher_id=?')->execute([$id]);
                    instructorRevokeTemporary($pdo, $id);
                });
            }
            jsonOut(['ok' => true]);
        }
        if ($action === 'instructorLogout') {
            unset($_SESSION['teacher_user_id'], $_SESSION['teacher_version'], $_SESSION['instructor_password_setup']);
            session_regenerate_id(true);
            jsonOut(['ok' => true]);
        }
        if ($action === 'instructorPasswordSet') {
            $pending = instructorPendingSetup();
            if (!$pending) fail('初回設定の期限が切れました。改めてログインしてください', 410);
            $password = $data['password'] ?? null;
            if (!is_string($password) || str_contains($password, "\0") || strlen($password) > 72 ||
                mb_strlen($password) < 12) fail('パスワードは12文字以上、72バイト以内にしてください');
            if ($password !== ($data['confirmation'] ?? null)) fail('確認用のパスワードが一致していません');
            instructorSetSession(instructorFinishPassword($password, $pending));
            jsonOut(['ok' => true]);
        }

        $login = is_string($data['login_id'] ?? null) ? strtolower(trim($data['login_id'])) : '';
        $password = $data['password'] ?? null;
        if (!is_string($password) || $password === '' || strlen($password) > 200 || str_contains($password, "\0")) {
            fail('メールアドレスまたはパスワードが正しくありません', 401);
        }
        $attempt = (int)($_SESSION['instructor_failures'] ?? 0);
        $failedAt = (int)($_SESSION['instructor_failed_at'] ?? 0);
        $recentFailures = time() - $failedAt < 900 ? $attempt : 0;
        $locked = '認証試行が上限です。15分ほど空けてから再試行してください';
        if ($recentFailures >= 5) fail($locked, 429);
        $account = [];
        if (strlen($login) <= 254 && filter_var($login, FILTER_VALIDATE_EMAIL)) {
            if (strlen($password) <= 72) $account = instructorEmailAuthentication($login, $password);
        } elseif (preg_match('/^[a-z0-9_.-]{3,100}$/D', $login)) {
            $q = db()->prepare('SELECT a.teacher_id,a.password_hash,a.version FROM teacher_logins a
                JOIN teachers t ON t.id=a.teacher_id WHERE a.login_id=? AND a.active=1 AND t.active=1');
            $q->execute([$login]);
            $row = $q->fetch();
            if ($row && password_verify($password, $row['password_hash'])) $account = $row;
        }
        if (!empty($account['locked'])) fail($locked, 429);
        if (!$account) {
            $_SESSION['instructor_failures'] = $recentFailures + 1;
            $_SESSION['instructor_failed_at'] = time();
            fail('メールアドレスまたはパスワードが正しくありません。仮パスワードの期限は24時間です。', 401);
        }
        if (!empty($account['setup_hash'])) {
            session_regenerate_id(true);
            unset($_SESSION['teacher_user_id'], $_SESSION['teacher_version'],
                $_SESSION['instructor_failures'], $_SESSION['instructor_failed_at']);
            $_SESSION['instructor_password_setup'] = ['id' => $account['teacher_id'],
                'hash' => $account['setup_hash'], 'until' => time() + 900];
            jsonOut(['ok' => true, 'password_setup' => true]);
        }
        instructorSetSession($account);
        jsonOut(['ok' => true, 'password_setup' => false]);
    } catch (InstructorAccountError $e) {
        fail($e->getMessage(), $e->getCode());
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1] ?? 0) === 1062) {
            fail('このメールアドレスまたはログインIDは登録済みです', 409);
        }
        throw $e;
    }
}
