<?php
declare(strict_types=1);
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
?><!doctype html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>管理者アカウントの登録 | ハナマルキャリア</title>
<link rel="stylesheet" href="/assets/corporate.css?v=20261126">
<script src="/assets/admin-invitation-register.js?v=20261203" defer></script>
</head>
<body data-csrf="<?= htmlspecialchars(csrf(),ENT_QUOTES,'UTF-8') ?>">
<header><a href="/" class="brand">ハナマルキャリア</a></header>
<main>
<section class="panel">
<h1>管理者アカウントの登録</h1>
<p id="invitationStatus" role="status">招待リンクを確認しています。</p>
<noscript><p>登録するにはブラウザーのJavaScriptを有効にしてください。</p></noscript>
<form id="invitationRegistration" method="post" hidden>
<label>表示名 <input name="display_name" autocomplete="name" maxlength="80" required></label>
<label>ログインID（半角英数字・ハイフン・アンダーバー・ピリオドで3～50文字）
<input name="login_id" autocomplete="username" autocapitalize="none" spellcheck="false" minlength="3" maxlength="50" pattern="[A-Za-z0-9_.\-]+" required></label>
<label>パスワード（12文字以上、72バイト以内）
<input name="password" type="password" autocomplete="new-password" minlength="12" maxlength="72" required></label>
<label>パスワードの確認
<input name="confirm_password" type="password" autocomplete="new-password" minlength="12" maxlength="72" required></label>
<button type="submit">管理者アカウントを登録</button>
</form>
<p><a href="/admin">管理者ログインへ</a></p>
</section>
</main>
</body>
</html>
