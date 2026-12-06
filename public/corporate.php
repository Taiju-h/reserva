<?php
// Dedicated company-funded pilot page. No Stripe and no public menu shortcuts.
declare(strict_types=1);
if(!isset($corporateAcceptingReservations)){
    header('Location: /tanseisha',true,302);
    exit;
}
?><!doctype html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>丹青社 キャリア相談 | ハナマルキャリア</title>
<link rel="icon" href="/?action=favicon&amp;kind=public">
<link rel="stylesheet" href="/assets/corporate.css?v=20261206-availability">
</head>
<body>
<header><a href="/" class="brand">ハナマルキャリア</a><span>丹青社 キャリア相談</span></header>
<main>
<section class="intro">
<p class="eyebrow">丹青社 専用窓口</p>
<h1>キャリア相談</h1>
<p>相談実施期間は2026年12月20日〜2027年2月28日です（12月28日〜1月3日はお休み）。</p>
<p>ご相談は1回50分です。利用者の方にお支払いは発生しません。</p>
<p><?= CORPORATE_HOURS_NOTICE ?></p>
</section>
<?php if(!$corporateAcceptingReservations): ?>
<section class="panel" aria-labelledby="reservationOpeningStatus">
<?php if($corporateOpeningScheduled??false): ?>
<h2 id="reservationOpeningStatus">予約受付は<?= (new DateTimeImmutable(CORPORATE_BOOKING_OPENS_ON))->format('n月j日') ?>から</h2>
<p>受付開始後に、このページからご予約いただけます。</p>
<?php else: ?>
<h2 id="reservationOpeningStatus">予約受付は準備中です</h2>
<p>受付開始のご案内をお待ちください。</p>
<?php endif; ?>
</section>
<?php else: ?>
<details id="availabilityOverview" class="panel availability-overview">
<summary>全講師の予約可能日を見る</summary>
<label for="availabilityMonth">表示する月</label>
<select id="availabilityMonth">
<?php
$firstMonth=new DateTimeImmutable(substr($campaign['starts_on'],0,7).'-01');
$lastMonth=new DateTimeImmutable(substr($campaign['ends_on'],0,7).'-01');
foreach(new DatePeriod($firstMonth,new DateInterval('P1M'),$lastMonth,DatePeriod::INCLUDE_END_DATE) as $month): ?>
<option value="<?= $month->format('Y-m') ?>"><?= $month->format('Y年n月') ?></option>
<?php endforeach; ?>
</select>
<p id="availabilityOverviewStatus" role="status"></p>
<div id="availabilityDays" class="availability-days"></div>
</details>
<div class="stepbar"><span id="step1label" class="active">1. お客様情報</span><span id="step2label">2. 先生を選ぶ</span><span id="step3label">3. 日時を選ぶ</span></div>
<section id="step1" class="panel">
<h2>はじめにお客様情報をご入力ください</h2>
<p>この予約は丹青社向け専用です。</p>
<p id="availabilitySelection" class="hint" role="status" hidden></p>
<form id="identity" method="post">
<label>お名前（フルネーム） <input name="name" autocomplete="name" maxlength="100" required></label>
<label>メールアドレス <input name="email" type="email" autocomplete="email" maxlength="254" required></label>
<label>会社携帯番号（任意） <input name="phone" type="tel" autocomplete="off" maxlength="40"></label>
<div class="privacy">入力された情報は予約の確認・管理、相談の実施連絡、会社への利用実績の集計に利用します。相談内容や健康情報は入力しないでください。会社への請求は実施済み件数で集計します。</div>
<label class="agree"><input name="consent" type="checkbox" value="1" required> 個人情報の利用目的を確認し同意します。</label>
<button type="submit">入力内容を確認して先生を選ぶ</button>
<p id="identityError" role="alert"></p>
</form>
</section>
<section id="emailVerification" class="panel" hidden>
<h2>メールアドレスを確認してください</h2>
<p id="verificationDestination"></p>
<p>入力したメールアドレスに6桁の確認コードを送りました。有効期限は10分です。</p>
<form id="verificationForm">
<label>6桁の確認コード<input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required></label>
<button type="submit">確認して先生を選ぶ</button>
<p id="verificationError" role="alert"></p>
</form>
<button id="verificationBack" type="button" class="secondary">メールアドレスを修正する</button>
</section>
<section id="step2" class="panel" hidden>
<h2>相談する先生を選んでください</h2>
<p>先生の顔写真・プロフィールをご確認ください。空きがなければ別の先生も選べます。</p>
<div id="teacherCards" class="teachers"></div>
<dialog id="teacherProfileDialog" class="teacher-profile-dialog" aria-labelledby="teacherProfileTitle">
<div class="teacher-profile-dialog-heading">
<h2 id="teacherProfileTitle"></h2>
<form method="dialog"><button type="submit" class="secondary" autofocus>閉じる</button></form>
</div>
<div id="teacherProfileBody" class="teacher-profile-dialog-body" role="region" aria-label="プロフィールの詳細" tabindex="0"></div>
</dialog>
<button id="backToIdentity" type="button" class="secondary">お客様情報を編集</button>
</section>
<section id="step3" class="panel" hidden>
<h2 id="selectedTeacherLabel">相談日・時刻を選択</h2>
<label class="date">相談希望日 <input id="consultDate" type="date" min="2026-12-20" max="2027-02-28"></label>
<p class="hint">先生が登録した空き枠からお選びください。</p>
<div id="consultSlots" class="slots"></div>
<div id="chosenSlot" class="summary" hidden></div>
<button id="confirmBooking" type="button" disabled>無料で予約を確定する</button>
<button id="backToTeachers" class="secondary" type="button">別の先生を探す</button>
<p id="bookingMessage" role="alert"></p>
</section>
<section id="complete" class="panel" hidden>
<h2>予約を受け付けました</h2>
<p id="confirmation"></p>
<p>変更・キャンセルのお問い合わせには、予約番号をお知らせください。</p>
</section>
<?php endif; ?>
<section class="panel" aria-labelledby="corporateOfficeHeading">
<h2 id="corporateOfficeHeading">変更・キャンセル、継続相談について</h2>
<p><?= CORPORATE_CHANGE_NOTICE ?></p>
<?php if(corporateEmailReady()): ?>
<p>予約確定時と、事務局でキャンセルが確定したときに、登録したメールアドレスへご案内を送ります。</p>
<?php else: ?>
<p>予約番号は、予約完了画面でご確認ください。事務局へのご連絡の際は予約番号をお知らせください。</p>
<?php endif; ?>
<p><?= CORPORATE_REPEAT_NOTICE ?></p>
<p><a href="<?= CORPORATE_OFFICE_CONTACT_PATH ?>">事務局へのお問い合わせ</a></p>
</section>
</main>
<?php if($corporateAcceptingReservations): ?>
<script src="/assets/corporate.js?v=20261206-availability" defer></script>
<?php endif; ?>
</body></html>
