'use strict';

const registration = document.getElementById('invitationRegistration');
const invitationStatus = document.getElementById('invitationStatus');
const invitationToken = location.hash.slice(1);

async function invitationRequest(action, fields = {}) {
    const response = await fetch('/?action=' + action, {
        method: 'POST',
        headers: {'Content-Type': 'application/json', 'X-CSRF-Token': document.body.dataset.csrf},
        body: JSON.stringify({token: invitationToken, ...fields})
    });
    const data = await response.json();
    if (!response.ok) {
        invitationStatus.textContent = data.error || '登録処理に失敗しました。';
        if (response.status === 410) {
            registration.reset();
            registration.hidden = true;
        }
        return false;
    }
    return true;
}

registration.onsubmit = async event => {
    event.preventDefault();
    const {display_name, login_id, password, confirm_password} = Object.fromEntries(new FormData(registration));
    if (password !== confirm_password) {
        invitationStatus.textContent = '確認用のパスワードが一致していません。';
        return;
    }
    const button = registration.querySelector('button');
    button.disabled = true;
    try {
        if (!await invitationRequest('adminInvitationAccept', {display_name, login_id, password})) return;
        registration.reset();
        registration.hidden = true;
        history.replaceState(null, '', location.pathname);
        invitationStatus.textContent = '登録が完了しました。設定したIDとパスワードでログインしてください。';
    } catch {
        invitationStatus.textContent = '通信に失敗しました。時間をおいてもう一度確認してください。';
    } finally {
        button.disabled = false;
    }
};

invitationRequest('adminInvitationCheck').then(valid => {
    if (!valid) return;
    invitationStatus.textContent = '管理画面で使うログインIDとパスワードを設定してください。';
    registration.hidden = false;
}).catch(() => {
    invitationStatus.textContent = '招待リンクを確認できませんでした。ページを読み込み直してください。';
});
