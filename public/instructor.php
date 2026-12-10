<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/corporate-policy.php';
?><!doctype html>
<html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>先生専用・予約枠とプロフィール | ハナマルキャリア</title>
<link rel="icon" href="/?action=favicon&amp;kind=admin">
<link rel="stylesheet" href="/assets/corporate.css?v=20261206-profile">
</head><body>
<header><a class="brand" href="/">ハナマルキャリア</a><span>先生専用・予約枠とプロフィール</span></header>
<main>
<section class="intro"><h1>先生の予約枠とプロフィール</h1>
<p>ログインすると、相談を受け付ける時間と予約ページに掲載するプロフィールを更新できます。</p>
</section>
<section class="panel teacher-auth" id="teacherRequestArea" hidden>
<h2>仮パスワードを受け取る</h2>
<p class="hint">初回の設定やパスワードの再設定に使います。事務局に登録したメールアドレスを入力してください。</p>
<form id="teacherRequestForm">
<label>メールアドレス<input type="email" name="email" inputmode="email" autocomplete="email" autocapitalize="none" spellcheck="false" maxlength="254" required></label>
<div class="teacher-auth-actions">
<button type="submit">仮パスワードを送る</button>
<button type="button" class="secondary" id="teacherOpenLogin">ログインへ戻る</button>
</div>
<p id="teacherRequestStatus" role="alert"></p>
</form>
</section>
<section class="panel teacher-auth" id="teacherLoginArea" hidden>
<h2>先生ログイン</h2>
<p class="hint">仮パスワードを受け取った方は、メールに記載のパスワードでログインしてください。</p>
<p class="teacher-auth-notice" id="teacherRequestConfirmation" role="status" hidden></p>
<form id="teacherLoginForm">
<label>メールアドレス・ログインID<input name="login_id" type="text" inputmode="email" autocomplete="username" autocapitalize="none" spellcheck="false" maxlength="254" required></label>
<label>パスワード<input type="password" name="password" autocomplete="current-password" required></label>
<div class="teacher-auth-actions">
<button type="submit">ログイン</button>
<button type="button" class="secondary" id="teacherOpenRequest">パスワードを忘れた方</button>
<button type="button" class="secondary" id="teacherOpenFirstRequest">初めての方</button>
</div>
<p id="teacherLoginStatus" role="alert"></p>
</form></section>
<section class="panel teacher-auth" id="teacherPasswordArea" hidden>
<h2>新しいパスワードの設定</h2><p class="hint">次回のログインから使うパスワードを、12文字以上で設定してください。</p>
<form id="teacherPasswordForm">
<label>新しいパスワード<input type="password" name="password" autocomplete="new-password" minlength="12" maxlength="72" required></label>
<label>新しいパスワード（確認用）<input type="password" name="confirmation" autocomplete="new-password" minlength="12" maxlength="72" required></label>
<button type="submit">設定してスケジュールを開く</button>
<button class="secondary" id="teacherPasswordCancel" type="button">ログインへ戻る</button>
<p id="teacherPasswordStatus" role="alert"></p></form>
</section>
<section class="panel" id="teacherScheduleArea" hidden>
<div class="teacher-bar"><h2 id="teacherWelcome"></h2>
<div class="teacher-day-actions">
<button id="teacherProfileToggle" type="button" aria-expanded="false" aria-controls="teacherProfileEditor" hidden>プロフィールを編集</button>
<button id="teacherLogout" type="button" class="secondary">ログアウト</button>
</div></div>
<p id="teacherLogoutStatus" role="status"></p>
<section class="teacher-profile-editor" id="teacherProfileEditor" aria-labelledby="teacherProfileTitle" hidden>
<h3 id="teacherProfileTitle">掲載プロフィール</h3>
<p class="hint">保存した内容は、丹青社の予約ページの先生紹介に掲載されます。</p>
<p id="teacherProfileStatus" role="status"></p>
<form id="teacherProfileForm" hidden>
<label>紹介文<textarea name="summary" rows="4" maxlength="1500"></textarea></label>
<label>資格<textarea name="qualifications_text" rows="4" maxlength="8000" aria-describedby="teacherQualificationHint"></textarea></label>
<p class="hint" id="teacherQualificationHint">資格は1行に1つずつ入力してください。</p>
<p class="hint" id="teacherLinkedQualifications" hidden></p>
<label>経歴<textarea name="career" rows="5" maxlength="15000"></textarea></label>
<label>担当研修・専門分野<textarea name="training" rows="3" maxlength="8000"></textarea></label>
<label>利用者へのメッセージ<textarea name="message" rows="4" maxlength="8000"></textarea></label>
<button type="submit">プロフィールを保存</button>
<p id="teacherProfileSaveStatus" role="status"></p>
</form>
<form id="teacherProfilePhotoForm" enctype="multipart/form-data" hidden>
<img id="teacherProfilePhoto" alt="掲載中のプロフィール写真" hidden>
<label>プロフィール写真<input type="file" name="photo" accept="image/jpeg,image/png,image/webp" aria-describedby="teacherProfilePhotoHint" required></label>
<p id="teacherProfilePhotoHint" class="hint">JPEG・PNG・WebP、5MBまで。</p>
<button type="submit">写真を保存</button>
<p id="teacherProfilePhotoStatus" role="status"></p>
</form>
</section>
<p class="hint">丹青社 キャリア相談。1枠60分（相談50分・入れ替え10分）です。</p>
<p class="hint"><?= CORPORATE_HOURS_NOTICE ?></p>
<p id="teacherScheduleNotice" role="status" hidden></p>
<div id="teacherScheduleControls" hidden>
<div class="teacher-schedule-layout">
<div class="teacher-calendar" aria-label="先生の空き枠カレンダー">
<div class="teacher-calendar-toolbar">
<button id="teacherCalendarPrev" type="button" class="secondary" aria-label="前の月">前月</button>
<strong id="teacherCalendarMonth"></strong>
<button id="teacherCalendarNext" type="button" class="secondary" aria-label="次の月">翌月</button>
</div>
<div id="teacherCalendarGrid" class="teacher-calendar-grid"></div>
</div>
<section id="teacherDayEditor" class="teacher-day-editor" aria-labelledby="teacherSelectedDate">
<div class="teacher-bar">
<h3 id="teacherSelectedDate"></h3>
<div class="teacher-day-actions">
<button type="button" id="teacherDayToggle" class="secondary"></button>
<button type="button" id="teacherDayAdd" aria-expanded="false" aria-controls="teacherDayAddForm">＋空き枠を追加</button>
</div>
</div>
<p class="hint" id="teacherDayHint"></p>
<form id="teacherDayAddForm" class="teacher-day-add-form" hidden>
<fieldset id="teacherDayAddFields">
<legend>未登録の開始時間</legend>
<div id="teacherDayAddHours" class="teacher-checkboxes"></div>
</fieldset>
<div class="teacher-day-actions">
<button type="submit" id="teacherDayAddSave" disabled>選んだ時間を追加</button>
<button type="button" id="teacherDayAddCancel" class="secondary">閉じる</button>
</div>
</form>
<div id="teacherTimeChoices" class="teacher-time-choices"></div>
<p id="teacherSlotStatus" role="status"></p>
</section>
</div>
<details id="teacherBatchSettings" class="teacher-batch-settings">
<summary>曜日と時間を指定して一括登録</summary>
<form id="teacherBatchForm">
<label>期間の開始日<input type="date" name="from" required></label>
<label>期間の終了日<input type="date" name="until" required></label>
<fieldset><legend>受付する曜日</legend><div class="teacher-checkboxes">
<label><input type="checkbox" name="days" value="1"> 月</label><label><input type="checkbox" name="days" value="2"> 火</label><label><input type="checkbox" name="days" value="3"> 水</label><label><input type="checkbox" name="days" value="4"> 木</label><label><input type="checkbox" name="days" value="5"> 金</label><label><input type="checkbox" name="days" value="6"> 土</label><label><input type="checkbox" name="days" value="0"> 日</label>
</div></fieldset>
<fieldset><legend>受付する開始時間</legend><div class="teacher-checkboxes">
<label><input type="checkbox" name="hours" value="8"> 08:00</label><label><input type="checkbox" name="hours" value="9"> 09:00</label><label><input type="checkbox" name="hours" value="10"> 10:00</label><label><input type="checkbox" name="hours" value="11"> 11:00</label><label><input type="checkbox" name="hours" value="12"> 12:00</label><label><input type="checkbox" name="hours" value="13"> 13:00</label><label><input type="checkbox" name="hours" value="14"> 14:00</label><label><input type="checkbox" name="hours" value="15"> 15:00</label><label><input type="checkbox" name="hours" value="16"> 16:00</label><label><input type="checkbox" name="hours" value="17"> 17:00</label><label><input type="checkbox" name="hours" value="18"> 18:00</label><label><input type="checkbox" name="hours" value="19"> 19:00</label>
</div></fieldset>
<button type="submit">該当する空き枠を一括登録</button><p id="teacherBatchStatus" role="status"></p>
</form>
</details>
</div>
</section>
</main>
<script src="/assets/instructor.js?v=20261210-recovery" defer></script></body></html>
