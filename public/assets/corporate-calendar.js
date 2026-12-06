'use strict';

(() => {
    window.refreshCorporateCalendar = async () => {
        const root = document.getElementById('corporateCalendarSettings');
        if (!root) return;
        try {
            const settings = await api('corporateCalendarStatus');
            const ready = Boolean(settings.calendar_id && settings.service_account);
            const status = ready ? '自動登録の設定あり' : (settings.calendar_id
                ? '自動登録は停止中です。サービスアカウントの鍵が未設定です。'
                : '自動登録するGoogleカレンダーを設定してください。');
            root.innerHTML = '<p>' + status + '</p>' +
                (!settings.worker_running ? '<p class="error">同期処理の稼働を確認できません。</p>' : '') +
                (settings.service_account ? '<p class="muted">サービスアカウント：' + esc(settings.service_account) + '</p>' : '') +
                (settings.last_synced ? '<p class="muted">最終同期：' + esc(settings.last_synced) + '</p>' : '') +
                (settings.last_error ? '<p class="error">未同期の予約があります。' + esc(settings.last_error) + '</p>' : '') +
                '<form id="corporateCalendarForm" method="post" autocomplete="off">' +
                '<label>カレンダーID<input name="calendar_id" type="text" maxlength="254" required value="' + esc(settings.calendar_id) + '"></label>' +
                (settings.can_save_key ? '<details><summary>サービスアカウントの鍵を設定</summary>' +
                    '<label>サービスアカウントのJSON<textarea name="service_account_json" autocomplete="off" spellcheck="false" maxlength="24576" rows="3" placeholder="Google Cloudの鍵JSONを貼り付け"></textarea></label>' +
                    '<p class="muted">サービスアカウントを対象カレンダーに追加し、予定を変更できる権限を付けてください。</p></details>' : '') +
                '<button type="submit">連携設定を保存</button> ' +
                '<button type="button" id="corporateCalendarCheck" class="secondary" ' + (ready ? '' : 'disabled') + '>接続を確認</button>' +
                '</form><p id="corporateCalendarMessage" role="status"></p>';
            const form = document.getElementById('corporateCalendarForm');
            const result = document.getElementById('corporateCalendarMessage');
            form.onsubmit = async event => {
                event.preventDefault();
                const button = form.querySelector('[type=submit]');
                button.disabled = true;
                try {
                    await api('corporateCalendarSave', {}, Object.fromEntries(new FormData(form)));
                    if (form.elements.service_account_json) form.elements.service_account_json.value = '';
                    await window.refreshCorporateCalendar();
                    document.getElementById('corporateCalendarMessage').textContent = '連携設定を保存しました。';
                } catch (err) {
                    result.textContent = err.message;
                } finally {
                    button.disabled = false;
                }
            };
            document.getElementById('corporateCalendarCheck').onclick = async event => {
                event.target.disabled = true;
                try {
                    await api('corporateCalendarCheck', {}, {});
                    result.textContent = 'Googleカレンダーに接続でき、予定を変更する権限も確認できました。';
                } catch (err) {
                    result.textContent = err.message;
                } finally {
                    event.target.disabled = false;
                }
            };
        } catch (err) {
            root.textContent = err.message;
        }
    };
})();
