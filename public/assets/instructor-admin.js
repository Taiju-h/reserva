'use strict';

(() => {
    const $ = id => document.getElementById(id);
    const escape = value => String(value ?? '').replace(/[&<>"']/g,
        character => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[character]));

    async function refresh(selectedId = 0, message = '') {
        const host = $('instructorAdminRoot');
        if (!host) return;
        try {
            const {accounts, mail_ready: mailReady} = await api('instructorAccounts');
            const assigned = accounts.filter(account => Number(account.assigned));
            const options = assigned.map(account =>
                '<option value="' + Number(account.teacher_id) + '">' + escape(account.name) + '</option>'
            ).join('');
            const rows = accounts.map(account => {
                const status = account.invitation === 'pending' ? '初回設定待ち' :
                    account.invitation === 'expired' ? '仮パスワード期限切れ' :
                    Number(account.active) ? '利用可能' : account.email || account.login_id ? '停止中' : '未発行';
                const canDisable = Number(account.active) || account.invitation === 'pending';
                const address = account.email || account.registered_email || '未登録';
                return '<tr><td>' + escape(account.name) + '</td><td>' + escape(address) + '</td><td>' +
                    status + '</td><td>' + (canDisable ? '<button type="button" class="secondary" data-disable="' +
                        Number(account.teacher_id) + '">利用停止</button>' : '') + '</td></tr>';
            }).join('');

            host.innerHTML = '<h3>先生専用ページのログイン発行</h3>' +
                '<p class="muted">仮パスワードは24時間有効です。先生が初回ログイン時にご自身のパスワードを設定します。</p>' +
                '<p><a href="/instructor" target="_blank" rel="noopener noreferrer">先生専用ページを開く</a></p>' +
                (mailReady ? '' : '<p class="error">仮パスワードを送るには、メール送信の設定が必要です。</p>') +
                (assigned.length ? '<form id="instructorCredentials">' +
                    '<label>担当講師<select name="teacher_id" required><option value="">選択してください</option>' +
                    options + '</select></label><label>送信先メールアドレス' +
                    '<input type="email" name="email" maxlength="254" autocomplete="off" required></label>' +
                    '<button type="submit"' + (mailReady ? '' : ' disabled') + '>仮パスワードをメールで送る</button></form>'
                    : '<p class="muted">担当講師を登録すると、仮パスワードを発行できます。</p>') +
                '<p id="instructorCredentialResult" role="status"></p>' +
                (accounts.length ? '<div class="scroll"><table><thead><tr><th>先生</th><th>メール</th><th>状態</th>' +
                    '<th>操作</th></tr></thead><tbody>' + rows + '</tbody></table></div>' : '');

            const result = $('instructorCredentialResult');
            result.textContent = message;
            const form = $('instructorCredentials');
            const setBusy = busy => {
                if (form) form.querySelector('button').disabled = busy || !mailReady;
                host.querySelectorAll('[data-disable]').forEach(button => { button.disabled = busy; });
            };
            if (form) {
                const select = form.elements.teacher_id;
                const email = form.elements.email;
                const selected = () => assigned.find(account => Number(account.teacher_id) === Number(select.value));
                select.onchange = () => {
                    const account = selected();
                    email.value = account?.email || account?.registered_email || '';
                    result.textContent = '';
                };
                if (assigned.some(account => Number(account.teacher_id) === selectedId)) {
                    select.value = String(selectedId);
                    select.onchange();
                    result.textContent = message;
                }

                form.onsubmit = async event => {
                    event.preventDefault();
                    const account = selected();
                    const address = email.value.trim();
                    if (!account || !window.confirm(account.name + '先生の仮パスワードを ' + address + ' に送りますか？')) return;
                    result.textContent = '送信中…';
                    setBusy(true);
                    try {
                        await api('instructorAccountSend', {}, {teacher_id: Number(account.teacher_id), email: address});
                        await refresh(Number(account.teacher_id), address + ' に仮パスワードを送信しました。');
                    } catch (error) {
                        result.textContent = error.message;
                        setBusy(false);
                    }
                };
            }

            host.querySelectorAll('[data-disable]').forEach(button => {
                button.onclick = async () => {
                    const account = accounts.find(item => Number(item.teacher_id) === Number(button.dataset.disable));
                    if (!account || !window.confirm(account.name + '先生のログインを停止しますか？')) return;
                    setBusy(true);
                    try {
                        await api('instructorAccountDisable', {}, {teacher_id: Number(account.teacher_id)});
                        await refresh(Number(account.teacher_id), account.name + '先生のログインを停止しました。');
                    } catch (error) {
                        result.textContent = error.message;
                        setBusy(false);
                    }
                };
            });
        } catch (error) {
            host.innerHTML = error.message?.includes('マスター') ? '' :
                '<p class="muted">先生のログイン情報を取得できませんでした。' + escape(error.message) + '</p>';
        }
    }

    window.refreshInstructorAdmin = refresh;
})();
