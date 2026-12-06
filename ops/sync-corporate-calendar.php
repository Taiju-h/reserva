<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli')exit(1);
$root=dirname(__DIR__);
require $root.'/app/google-calendar.php';
require $root.'/app/zoom.php';
require $root.'/app/corporate-booking-zoom.php';
require $root.'/app/corporate-policy.php';
require $root.'/app/corporate-email.php';
require $root.'/app/corporate-booking-mail.php';
require $root.'/app/corporate-booking-reminders.php';
require $root.'/app/corporate-schedule-reminders.php';

function setting(string $key,string $fallback=''): string {
    global $environment;
    return $environment[$key]??$fallback;
}

function syncCorporateCalendar(PDO $pdo): void {
    static $tableReady=false;
    $pdo->exec("INSERT INTO settings (`key`,`value`) VALUES ('corporate_calendar_worker_seen',NOW()) ON DUPLICATE KEY UPDATE `value`=NOW()");
    $calendarId=googleCalendarId($pdo);
    $account=googleCalendarAccount();
    if($calendarId===''||!$account)return;
    if(!(int)$pdo->query("SELECT GET_LOCK('hanamaru-corporate-calendar',0)")->fetchColumn())return;
    try{
        if(!$tableReady){googleCalendarSyncTable($pdo);$tableReady=true;}
        $bookings=googleCalendarPending($pdo,$calendarId);
        if(!$bookings)return;
        $authError=null;$token='';
        try{$token=googleCalendarAccessToken($account);}
        catch(RuntimeException $e){$authError=$e->getMessage();}
        $success=$pdo->prepare('INSERT INTO corporate_calendar_sync(calendar_id,booking_id,synced_state,format_version)
            VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE synced_state=VALUES(synced_state),format_version=VALUES(format_version),
            last_error=NULL,next_attempt_at=NULL,updated_at=NOW()');
        $failure=$pdo->prepare('INSERT INTO corporate_calendar_sync(calendar_id,booking_id,last_error,next_attempt_at)
            VALUES(?,?,?,NOW()+INTERVAL 2 MINUTE) ON DUPLICATE KEY UPDATE last_error=VALUES(last_error),next_attempt_at=VALUES(next_attempt_at)');
        foreach($bookings as $booking){
            $error=$authError;
            if(!$error){
                try{googleCalendarWrite($calendarId,$token,$booking);}
                catch(RuntimeException $e){$error=$e->getMessage();}
            }
            if($error)$failure->execute([$calendarId,$booking['id'],$error]);
            else $success->execute([$calendarId,$booking['id'],$booking['desired_state'],$booking['desired_format']]);
        }
    }finally{
        $pdo->query("SELECT RELEASE_LOCK('hanamaru-corporate-calendar')");
    }
}

do{
    try{
        $environment=[];
        foreach(file($root.'/.env',FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES)?:[] as $line){
            $line=trim($line);
            if($line===''||str_starts_with($line,'#')||!str_contains($line,'='))continue;
            [$key,$value]=explode('=',$line,2);
            $environment[trim($key)]=trim($value," \t\n\r\0\x0B\"'");
        }
        $pdo=new PDO('mysql:host='.setting('DB_HOST','mysql').';port='.(int)setting('DB_PORT','3306').
            ';dbname='.setting('DB_DATABASE','hanamaru').';charset=utf8mb4',setting('DB_USERNAME','hanamaru'),setting('DB_PASSWORD'),[
                PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>5,
            ]);
        $pdo->exec("SET time_zone='+09:00'");
        corporateZoomBookingTable($pdo);
        try{
            syncCorporateZoomBookings($pdo,$environment);
        }catch(Throwable $e){
            error_log('[corporate-zoom] Sync worker could not complete a cycle ('.get_class($e).')');
        }
        try{
            sendQueuedCorporateBookingMail($pdo);
            sendDueCorporateBookingReminders($pdo);
            corporateScheduleReminders($pdo);
        }
        finally{syncCorporateCalendar($pdo);}
        $pdo=null;
    }catch(Throwable $e){
        error_log('[corporate-calendar] Sync worker could not complete a cycle ('.get_class($e).')');
        if(!in_array('--watch',$argv,true))exit(1);
    }
    if(!in_array('--watch',$argv,true))break;
    sleep(20);
}while(true);
