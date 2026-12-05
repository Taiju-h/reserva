<?php
declare(strict_types=1);

const CORPORATE_BOOKING_OPENS_ON='2026-12-07';
const CORPORATE_OFFICE_CONTACT_PATH='/?inquiry=tanseisha#contact';
const CORPORATE_CHANGE_NOTICE='キャンセル・日程変更は相談日の8日前まで承ります。7日前以降は、事務局へご相談ください。';
const CORPORATE_REPEAT_NOTICE='3回目以降のご相談を希望される場合は、事前に丹青社の人事へご相談ください。';

function corporateBookingIntakeStarted(?DateTimeImmutable $now=null): bool {
    $zone=new DateTimeZone('Asia/Tokyo');
    return ($now??new DateTimeImmutable('now',$zone))>=new DateTimeImmutable(CORPORATE_BOOKING_OPENS_ON,$zone);
}

/**
 * Single source of truth for 丹青社 time rules. Pure logic, no DB, safe to unit-test.
 * All times are local Asia/Tokyo, one slot = 60 minutes (50 + 10).
 */
function corporateAllowedStart(string $date,string $time,bool $includeAdditionalHours=false): bool {
    $dt=DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('Asia/Tokyo'));
    if(!$dt || $dt->format('Y-m-d')!==$date)return false;
    if($date<'2026-12-20'||$date>'2027-02-28')return false;
    if($date>='2026-12-28'&&$date<='2027-01-03')return false;
    if(!preg_match('/^(?:0[89]|1\d):00$/D',$time))return false;
    $weekDay=(int)$dt->format('w');
    $hour=(int)substr($time,0,2);
    $holidays=['2027-01-11','2027-02-11','2027-02-23'];
    if($weekDay===0||$weekDay===6||in_array($date,$holidays,true)){
        return $hour>=9&&$hour<=19;
    }
    return $includeAdditionalHours||$hour===8||$hour===18||$hour===19;
}
function corporateAllowedInterval(string $start,string $end,bool $includeAdditionalHours=false): bool {
    $tz=new DateTimeZone('Asia/Tokyo');
    $begin=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$start,$tz);
    $finish=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$end,$tz);
    if(!$begin||!$finish||$begin->format('Y-m-d H:i:s')!==$start||
       $finish->format('Y-m-d H:i:s')!==$end)return false;
    return corporateAllowedStart($begin->format('Y-m-d'),$begin->format('H:i'),$includeAdditionalHours)
       && $finish->getTimestamp()-$begin->getTimestamp()===3600;
}
function corporateSlotTimes(string $startsOn,string $endsOn,?array $hours=null,bool $includeAdditionalHours=false): array {
    $zone=new DateTimeZone('Asia/Tokyo');
    $start=new DateTimeImmutable($startsOn,$zone);
    $end=new DateTimeImmutable($endsOn,$zone);
    $hours=$hours??range(8,19);
    $slots=[];
    foreach(new DatePeriod($start,new DateInterval('P1D'),$end,DatePeriod::INCLUDE_END_DATE) as $day){
        $date=$day->format('Y-m-d');
        foreach($hours as $hour){
            $time=sprintf('%02d:00',$hour);
            if(corporateAllowedStart($date,$time,$includeAdditionalHours))$slots[$date][]=['id'=>$hour,'time'=>$time];
        }
    }
    return $slots;
}
