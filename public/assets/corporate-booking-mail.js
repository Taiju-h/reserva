'use strict';

(() => {
    window.refreshCorporateBookingMail = async (message = '') => {
        const root = $('corporateBookingMailSettings');
        if (!root) return;
        try {
            const settings = await api('corporateBookingMailSettings');
            const missing = settings.teachers.filter(teacher => !teacher.email).length;
            root.innerHTML = '<p>予約確定・キャンセル確定の通知を、予約者・担当講師・管理者へ個別に送ります。</p>' +
                '<p>送信元：' + (settings.configured ? esc(settings.from) : '未設定') +
                ' ／ 未登録の担当講師：' + missing + '名 ／ 通知待ち：' + Number(settings.pending) + '件</p>' +
                '<form id="corporateBookingMailRecipients" method="post">' +
                '<label>管理者の通知先（複数の場合は改行）<textarea name="admin_addresses" rows="2" maxlength="3900">' + esc(settings.admin_addresses) + '</textarea></label>' +
                '<fieldset><legend>担当講師の通知先</legend>' + settings.teachers.map(teacher =>
                    '<label>' + esc(teacher.name) + '<input type="email" data-teacher="' + Number(teacher.id) + '" maxlength="254" value="' + esc(teacher.email) + '"></label>'
                ).join('') + '</fieldset><button type="submit">通知先を保存</button></form>' +
                (settings.managed_by_env ? '' : '<details><summary>送信元を設定（Mailgun）</summary>' +
                    '<form id="corporateBookingMailSender" method="post" autocomplete="off">' +
                    '<label>送信元メールアドレス<input name="from" type="email" required maxlength="254" value="' + esc(settings.from) + '"></label>' +
                    '<label>送信ドメイン<input name="domain" required maxlength="253" value="' + esc(settings.domain) + '"></label>' +
                    '<label>リージョン<select name="region"><option value="us"' + (settings.region === 'us' ? ' selected' : '') + '>US</option>' +
                    '<option value="eu"' + (settings.region === 'eu' ? ' selected' : '') + '>EU</option></select></label>' +
                    '<label>APIキー' + (settings.configured ? '（変更時のみ）' : '') + '<input name="key" type="password" autocomplete="new-password" maxlength="250" ' +
                    (settings.configured ? '' : 'required') + '></label><button type="submit">送信元を保存</button></form></details>') +
                '<p id="corporateBookingMailMessage" role="status">' + esc(message) + '</p>';
            const recipients = $('corporateBookingMailRecipients');
            const sender = $('corporateBookingMailSender');
            async function save(form, action, payload, success) {
                const button = form.querySelector('[type=submit]');
                button.disabled = true;
                try {
                    await api(action, {}, payload);
                    if (form === sender) sender.elements.key.value = '';
                    await window.refreshCorporateBookingMail(success);
                } catch (err) {
                    $('corporateBookingMailMessage').textContent = err.message;
                } finally {
                    button.disabled = false;
                }
            }
            recipients.onsubmit = event => {
                event.preventDefault();
                const teachers = Object.fromEntries([...recipients.querySelectorAll('[data-teacher]')].map(input => [input.dataset.teacher, input.value]));
                save(recipients, 'corporateBookingMailRecipientsSave', {admin_addresses: recipients.elements.admin_addresses.value, teachers}, '通知先を保存しました。');
            };
            if (sender) sender.onsubmit = event => {
                event.preventDefault();
                save(sender, 'corporateBookingMailSenderSave', Object.fromEntries(new FormData(sender)), '送信元を保存しました。');
            };
        } catch (err) {
            root.textContent = err.message;
        }
    };
})();
