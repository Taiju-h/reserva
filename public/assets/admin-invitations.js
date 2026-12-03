'use strict';

(() => {
    const form = $('adminInviteForm');
    const status = $('adminInviteStatus');
    const draft = $('adminInviteDraft');
    const table = $('adminInvitationsTable');
    const statuses = {pending: '登録待ち', registered: '登録済み', expired: '期限切れ', revoked: '取消済み'};
    let busy = false;

    window.refreshAdminInvitations = async () => {
        const {invitations} = await api('adminInvitations');
        table.innerHTML = invitations.length ? '<table><thead><tr><th>メールアドレス</th><th>状態</th><th>操作</th></tr></thead><tbody>' +
            invitations.map(row => {
                const registered = row.status === 'registered';
                const pending = row.status === 'pending';
                const detail = registered ? row.login_id : pending ? row.expires_at + ' まで' : '';
                const state = statuses[row.status] + (detail ? '（' + detail + '）' : '');
                const resend = registered ? '' : '<button type="button" class="secondary" data-resend="' + esc(row.email) + '">再送</button>';
                const revoke = pending ? ' <button type="button" class="secondary" data-revoke="' + Number(row.id) + '">取り消す</button>' : '';
                return '<tr><td>' + esc(row.email) + '</td><td>' + esc(state) + '</td><td>' + resend + revoke + '</td></tr>';
            }).join('') + '</tbody></table>' : '<p class="muted">招待はまだありません。</p>';
    };

    async function changeInvitation(action, fields, button) {
        if (busy) return;
        busy = true;
        button.disabled = true;
        draft.hidden = true;
        draft.removeAttribute('href');
        status.textContent = '処理中です…';
        try {
            const result = await api(action, {}, fields);
            if (result.draft) {
                const {email, subject, message} = result.draft;
                draft.href = 'mailto:' + encodeURIComponent(email).replace('%40', '@') +
                    '?subject=' + encodeURIComponent(subject) + '&body=' + encodeURIComponent(message);
                draft.hidden = false;
                status.textContent = (result.mail_ready ? 'サイトから送信できませんでした。' : 'サイトのメール送信設定が未設定です。') +
                    'メールアプリを開いて招待メールを送ってください。';
            } else {
                status.textContent = result.sent ? '招待メールの送信を受け付けました。' : '招待を取り消しました。';
            }
            if (action === 'adminInvitationSend') form.reset();
            await window.refreshAdminInvitations().catch(() => {
                status.textContent += ' 招待一覧の更新に失敗しました。';
            });
        } catch (err) {
            error('adminInviteStatus', err);
        } finally {
            busy = false;
            button.disabled = false;
        }
    }

    form.onsubmit = event => {
        event.preventDefault();
        changeInvitation('adminInvitationSend', {email: form.elements.email.value}, event.submitter || form.querySelector('button'));
    };
    table.onclick = event => {
        const button = event.target.closest('button');
        if (!button || busy) return;
        if (button.dataset.resend && confirm('招待を再送しますか？ 以前の招待リンクは無効になります。')) {
            changeInvitation('adminInvitationSend', {email: button.dataset.resend, resend: true}, button);
        }
        if (button.dataset.revoke && confirm('この招待を取り消しますか？')) {
            changeInvitation('adminInvitationRevoke', {id: Number(button.dataset.revoke)}, button);
        }
    };
})();
