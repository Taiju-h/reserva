'use strict';

(() => {
    const $ = id => document.getElementById(id);
    const grid = $('teacherCalendarGrid');
    const editor = $('teacherDayEditor');
    const timeChoices = $('teacherTimeChoices');
    const dayToggle = $('teacherDayToggle');
    const dayAdd = $('teacherDayAdd');
    const dayAddForm = $('teacherDayAddForm');
    const dayAddHours = $('teacherDayAddHours');
    const dayAddSave = $('teacherDayAddSave');
    const dayAddCancel = $('teacherDayAddCancel');
    const batch = $('teacherBatchForm');
    const status = $('teacherSlotStatus');
    const requestForm = $('teacherRequestForm');
    const loginForm = $('teacherLoginForm');
    const passwordForm = $('teacherPasswordForm');
    const profileToggle = $('teacherProfileToggle');
    const profileEditor = $('teacherProfileEditor');
    const profileForm = $('teacherProfileForm');
    const profilePhotoForm = $('teacherProfilePhotoForm');
    let profileRequest = 0;
    const dateFormat = new Intl.DateTimeFormat('ja-JP', {
        timeZone: 'Asia/Tokyo', month: 'long', day: 'numeric', weekday: 'short',
    });

    let csrf = '';
    let month = '';
    let selected = '';
    let now = '';
    let plan = {};
    let dates = [];
    let slots = new Map();
    let blocks = new Set();
    let saving = false;

    const stamp = (date, time) => date + ' ' + time + ':00';
    const blockedDay = date => blocks.has(stamp(date, '00:00'));
    const labelDate = date => dateFormat.format(new Date(date + 'T12:00:00+09:00'));
    const dayTimes = date => (plan[date] || []).filter(slot => stamp(date, slot.time) > now);

    function slotState(date, time) {
        const key = stamp(date, time);
        if (slots.get(key)?.state === '予約済み') return 'booked';
        if (blockedDay(date) || blocks.has(key)) return 'paused';
        return slots.has(key) ? 'open' : 'new';
    }

    function closeDayAdd() {
        dayAddForm.hidden = true;
        dayAddForm.reset();
        dayAdd.setAttribute('aria-expanded', 'false');
    }

    function renderDayAdd(times) {
        const available = times.filter(({time}) => slotState(selected, time) === 'new');
        dayAdd.disabled = saving || !available.length;
        if (!available.length) closeDayAdd();
        if (dayAddForm.hidden) return;

        const checked = new Set([...dayAddHours.querySelectorAll('input:checked')].map(input => Number(input.value)));
        dayAddHours.innerHTML = available.map(({id, time}) => '<label><input type="checkbox" name="hours" value="' +
            id + '"' + (checked.has(id) ? ' checked' : '') + '> ' + time + '</label>').join('');
        $('teacherDayAddFields').disabled = saving;
        dayAddCancel.disabled = saving;
        dayAddSave.disabled = saving || !dayAddHours.querySelector('input:checked');
    }

    function renderCalendar() {
        const [year, number] = month.split('-').map(Number);
        const offset = new Date(Date.UTC(year, number - 1, 1)).getUTCDay();
        const last = new Date(Date.UTC(year, number, 0)).getUTCDate();
        $('teacherCalendarMonth').textContent = year + '年' + number + '月';
        let html = [...'日月火水木金土'].map(day => '<div class="teacher-day-head">' + day + '</div>').join('');
        html += '<div aria-hidden="true"></div>'.repeat(offset);

        for (let day = 1; day <= last; day++) {
            const date = month + '-' + String(day).padStart(2, '0');
            const times = dayTimes(date);
            const states = times.map(slot => slotState(date, slot.time));
            const open = states.filter(state => state === 'open').length;
            const booked = states.filter(state => state === 'booked').length;
            const paused = blockedDay(date);
            const summary = [paused ? '停止中' : open ? '空き ' + open : '', booked ? '予約 ' + booked : '']
                .filter(Boolean).join(' / ');
            html += '<button type="button" class="teacher-cal-day" data-day="' + date + '" aria-label="' +
                labelDate(date) + (summary ? ' ' + summary : '') + '" aria-pressed="' + (date === selected) + '"' +
                (paused ? ' data-paused' : '') + (times.length ? '' : ' disabled') +
                '><strong>' + day + '</strong><span>' + summary + '</span></button>';
        }

        grid.innerHTML = html;
        $('teacherCalendarPrev').disabled = month <= dates[0].slice(0, 7);
        $('teacherCalendarNext').disabled = month >= dates.at(-1).slice(0, 7);
    }

    function renderDay() {
        const times = dayTimes(selected);
        editor.hidden = !times.length;
        if (editor.hidden) {
            closeDayAdd();
            return;
        }

        const paused = blockedDay(selected);
        $('teacherSelectedDate').textContent = labelDate(selected);
        dayToggle.textContent = paused ? 'この日の受付を再開' : 'この日の受付を止める';
        dayToggle.dataset.open = String(paused);
        dayToggle.disabled = saving;
        const registered = times.filter(({time}) => slots.has(stamp(selected, time)));
        $('teacherDayHint').textContent = paused
            ? 'この日は受付を停止中です。確定済みの予約は残っています。'
            : registered.length ? '登録済みの枠は、時間を押すと停止・再開できます。' : 'この日の登録済みの枠はありません。';
        renderDayAdd(times);

        const labels = {booked: '予約済み', paused: '停止中', open: '受付中'};
        const actions = {paused: '再開', open: '停止'};
        timeChoices.innerHTML = registered.map(({time}) => {
            const state = slotState(selected, time);
            const unavailable = saving || state === 'booked' || paused;
            return '<button type="button" class="teacher-time" data-time="' + time + '" data-state="' + state +
                '" data-open="' + (state !== 'open') + '" aria-label="' + time + ' ' +
                (unavailable ? labels[state] : labels[state] + ' ' + actions[state]) +
                '"' + (unavailable ? ' disabled' : '') + '><strong>' + time + '</strong><span>' +
                labels[state] + '</span><span class="teacher-time-action">' +
                (unavailable ? '' : actions[state]) + '</span></button>';
        }).join('');
    }

    function moveMonth(by) {
        if (saving) return;
        closeDayAdd();
        const [year, number] = month.split('-').map(Number);
        const next = new Date(Date.UTC(year, number - 1 + by, 1));
        month = next.toISOString().slice(0, 7);
        selected = dates.find(date => date.startsWith(month)) || '';
        status.textContent = '';
        renderCalendar();
        renderDay();
    }

    async function api(action, data = null) {
        const options = {credentials: 'same-origin', cache: 'no-store'};
        if (data !== null) {
            options.method = 'POST';
            options.headers = {'X-CSRF-Token': csrf};
            if (data instanceof FormData) {
                options.body = data;
            } else {
                options.headers['Content-Type'] = 'application/json';
                options.body = JSON.stringify(data);
            }
        }
        const response = await fetch('/?action=' + encodeURIComponent(action), options);
        const body = await response.json();
        if (!response.ok) {
            const error = Error(body.error || '操作に失敗しました');
            error.status = response.status;
            throw error;
        }
        return body;
    }

    function showView(view) {
        $('teacherRequestArea').hidden = view !== 'request';
        $('teacherLoginArea').hidden = view !== 'login';
        $('teacherPasswordArea').hidden = view !== 'password';
        $('teacherScheduleArea').hidden = view !== 'schedule';
        if (view !== 'schedule') {
            closeProfile();
            profileForm.reset();
            profilePhotoForm.reset();
            setProfilePhoto(null);
        }
    }

    async function refresh() {
        const data = await api('instructorMySlots');
        $('teacherWelcome').textContent = data.teacher.name + '先生';
        profileToggle.hidden = !data.assigned;
        if (!data.assigned) closeProfile();
        showView('schedule');
        now = data.now;
        plan = data.slot_times;
        slots = new Map(data.slots.map(slot => [slot.starts_at, slot]));
        for (const slot of data.slots) {
            if (slot.state !== '予約済み' || !slot.starts_at.endsWith(':00')) continue;
            const date = slot.starts_at.slice(0, 10);
            const time = slot.starts_at.slice(11, 16);
            const times = plan[date];
            if (times && !times.some(item => item.time === time)) {
                times.push({time});
                times.sort((left, right) => left.time.localeCompare(right.time));
            }
        }
        dates = Object.keys(plan).filter(date => dayTimes(date).length > 0);
        blocks = new Set(data.blocks);

        const notice = $('teacherScheduleNotice');
        const controls = $('teacherScheduleControls');
        controls.hidden = !data.assigned || !dates.length;
        notice.hidden = !controls.hidden;
        if (controls.hidden) {
            notice.textContent = data.assigned ? '現在、設定できる日程はありません。' :
                '丹青社の担当講師に登録されていません。事務局にご確認ください。';
            return;
        }

        const first = dates[0];
        const last = dates.at(-1);
        if (!month || month < first.slice(0, 7) || month > last.slice(0, 7)) month = first.slice(0, 7);
        if (!dates.includes(selected)) selected = dates.find(date => date.startsWith(month)) || '';
        for (const [name, fallback] of [['from', first], ['until', last]]) {
            const input = batch.elements[name];
            input.min = first;
            input.max = last;
            if (!input.value || input.value < first || input.value > last) input.value = fallback;
        }
        renderCalendar();
        renderDay();
    }

    async function saveTime(time, open) {
        if (saving || !selected) return;
        saving = true;
        status.textContent = '';
        renderDay();
        try {
            await api('instructorScheduleSet', {date: selected, time, open});
            await refresh();
            status.textContent = open ? '受付できるようにしました。' : '受付を停止しました。';
        } catch (err) {
            status.textContent = err.message;
        } finally {
            saving = false;
            renderDay();
            if (time) timeChoices.querySelector('[data-time="' + time + '"]')?.focus();
            else dayToggle.focus();
        }
    }

    $('teacherCalendarPrev').onclick = () => moveMonth(-1);
    $('teacherCalendarNext').onclick = () => moveMonth(1);
    grid.onclick = event => {
        const button = event.target.closest('[data-day]');
        if (saving || !button || button.disabled) return;
        if (selected !== button.dataset.day) closeDayAdd();
        selected = button.dataset.day;
        status.textContent = '';
        renderCalendar();
        renderDay();
        grid.querySelector('[aria-pressed="true"]')?.focus({preventScroll: true});
        if (matchMedia('(max-width: 680px)').matches) editor.scrollIntoView({block: 'nearest'});
    };
    timeChoices.onclick = event => {
        const button = event.target.closest('[data-time]');
        if (button && !button.disabled) saveTime(button.dataset.time, button.dataset.open === 'true');
    };
    dayToggle.onclick = () => saveTime('', dayToggle.dataset.open === 'true');
    dayAdd.onclick = () => {
        if (!dayAddForm.hidden) {
            closeDayAdd();
            return;
        }
        status.textContent = '';
        dayAddForm.hidden = false;
        dayAdd.setAttribute('aria-expanded', 'true');
        renderDayAdd(dayTimes(selected));
        dayAddHours.querySelector('input')?.focus();
    };
    dayAddCancel.onclick = () => {
        closeDayAdd();
        dayAdd.focus();
    };
    dayAddHours.onchange = () => {
        dayAddSave.disabled = !dayAddHours.querySelector('input:checked');
    };
    dayAddForm.onsubmit = async event => {
        event.preventDefault();
        if (saving || dayAddForm.hidden) return;
        const hours = new FormData(dayAddForm).getAll('hours').map(Number);
        if (!hours.length) return;
        const date = selected;
        const weekday = new Date(date + 'T12:00:00Z').getUTCDay();
        let message = '';
        saving = true;
        status.textContent = '';
        renderDay();
        try {
            const result = await api('instructorSlotBatch', {from: date, until: date, days: [weekday], hours});
            message = batchMessage(result);
            closeDayAdd();
            await refresh();
            status.textContent = message;
        } catch (err) {
            status.textContent = message ? message + ' 表示を更新できませんでした。再読み込みしてください。' : err.message;
        } finally {
            saving = false;
            renderDay();
            if (dayAddForm.hidden) (dayAdd.disabled ? dayToggle : dayAdd).focus();
            else dayAddSave.focus();
        }
    };

    $('teacherOpenLogin').onclick = () => {
        const email = requestForm.elements.email.value.trim();
        if (email) loginForm.elements.login_id.value = email;
        showView('login');
        loginForm.elements[loginForm.elements.login_id.value ? 'password' : 'login_id'].focus();
    };

    function openPasswordRequest() {
        const login = loginForm.elements.login_id.value.trim();
        if (login.includes('@')) requestForm.elements.email.value = login;
        loginForm.elements.password.value = '';
        $('teacherRequestConfirmation').hidden = true;
        $('teacherRequestStatus').textContent = '';
        showView('request');
        requestForm.elements.email.focus();
    }

    $('teacherOpenRequest').onclick = openPasswordRequest;
    $('teacherOpenFirstRequest').onclick = openPasswordRequest;

    requestForm.onsubmit = async event => {
        event.preventDefault();
        const button = requestForm.querySelector('button[type="submit"]');
        const message = $('teacherRequestStatus');
        const email = requestForm.elements.email.value.trim();
        button.disabled = true;
        message.textContent = '';
        try {
            await api('instructorPasswordRequest', {email});
            loginForm.elements.login_id.value = email;
            $('teacherLoginStatus').textContent = '';
            const confirmation = $('teacherRequestConfirmation');
            confirmation.textContent = '登録済みのメールアドレスには仮パスワードが届きます。数分待っても届かない場合は、迷惑メールフォルダもご確認ください。';
            confirmation.hidden = false;
            showView('login');
            loginForm.elements.password.focus();
        } catch (err) {
            message.textContent = err.message;
        } finally {
            button.disabled = false;
        }
    };

    loginForm.onsubmit = async event => {
        event.preventDefault();
        const button = loginForm.querySelector('button');
        const message = $('teacherLoginStatus');
        button.disabled = true;
        message.textContent = '';
        try {
            const result = await api('instructorLogin', Object.fromEntries(new FormData(loginForm)));
            loginForm.reset();
            if (result.password_setup) {
                $('teacherPasswordStatus').textContent = '';
                showView('password');
                passwordForm.elements.password.focus();
            } else {
                await refresh();
            }
        } catch (err) {
            message.textContent = err.message;
        } finally {
            button.disabled = false;
        }
    };

    passwordForm.onsubmit = async event => {
        event.preventDefault();
        const button = passwordForm.querySelector('button[type="submit"]');
        const message = $('teacherPasswordStatus');
        button.disabled = true;
        message.textContent = '';
        try {
            await api('instructorPasswordSet', Object.fromEntries(new FormData(passwordForm)));
            passwordForm.reset();
            await refresh();
        } catch (err) {
            if (err.status === 410) {
                showView('login');
                $('teacherLoginStatus').textContent = err.message;
            } else {
                message.textContent = err.message;
            }
        } finally {
            button.disabled = false;
        }
    };

    async function logout(message, next = () => location.reload()) {
        message.textContent = '';
        try {
            await api('instructorLogout', {});
            next();
        } catch (err) {
            message.textContent = err.message;
        }
    }

    $('teacherPasswordCancel').onclick = () => logout($('teacherPasswordStatus'), () => {
        passwordForm.reset();
        showView('login');
        loginForm.elements.login_id.focus();
    });

    function batchMessage(result) {
        return result.created + '件の空き枠を追加しました。' +
            (result.blocked ? '受付停止中の' + result.blocked + '件は追加対象外です。' : '');
    }

    batch.onsubmit = async event => {
        event.preventDefault();
        if (saving) return;
        const button = batch.querySelector('button[type=submit]');
        const message = $('teacherBatchStatus');
        const values = new FormData(batch);
        const days = values.getAll('days').map(Number);
        const hours = values.getAll('hours').map(Number);
        if (!days.length || !hours.length) {
            message.textContent = '曜日と開始時間を選択してください。';
            return;
        }
        button.disabled = true;
        message.textContent = '';
        try {
            const result = await api('instructorSlotBatch', {
                from: values.get('from'), until: values.get('until'), days, hours,
            });
            await refresh();
            message.textContent = batchMessage(result);
        } catch (err) {
            message.textContent = err.message;
        } finally {
            button.disabled = false;
        }
    };

    function closeProfile() {
        profileRequest++;
        profileEditor.hidden = true;
        profileToggle.setAttribute('aria-expanded', 'false');
    }

    function setProfilePhoto(url) {
        const photo = $('teacherProfilePhoto');
        photo.hidden = !url;
        if (url) photo.src = url;
        else photo.removeAttribute('src');
    }

    profileToggle.onclick = async () => {
        if (!profileEditor.hidden) {
            closeProfile();
            return;
        }
        profileEditor.hidden = false;
        profileToggle.setAttribute('aria-expanded', 'true');
        profileForm.hidden = profilePhotoForm.hidden = true;
        const request = ++profileRequest;
        const status = $('teacherProfileStatus');
        status.textContent = 'プロフィールを読み込んでいます…';
        try {
            const data = await api('instructorProfile');
            if (request !== profileRequest) return;
            for (const field of profileForm.querySelectorAll('textarea')) {
                field.value = data.profile[field.name] ?? '';
            }
            const linked = $('teacherLinkedQualifications');
            linked.hidden = !data.linked_qualifications.length;
            linked.textContent = '事務局で登録済みの資格　' + data.linked_qualifications.join('、');
            setProfilePhoto(data.photo_url);
            profilePhotoForm.reset();
            $('teacherProfileSaveStatus').textContent = $('teacherProfilePhotoStatus').textContent = '';
            status.textContent = '';
            profileForm.hidden = profilePhotoForm.hidden = false;
        } catch (err) {
            if (request === profileRequest) status.textContent = err.message;
        }
    };

    profileForm.onsubmit = async event => {
        event.preventDefault();
        const button = profileForm.querySelector('button[type=submit]');
        const status = $('teacherProfileSaveStatus');
        button.disabled = true;
        status.textContent = '';
        try {
            await api('instructorProfileSave', Object.fromEntries(new FormData(profileForm)));
            status.textContent = 'プロフィールを保存しました。';
        } catch (err) {
            status.textContent = err.message;
        } finally {
            button.disabled = false;
        }
    };

    profilePhotoForm.onsubmit = async event => {
        event.preventDefault();
        const button = profilePhotoForm.querySelector('button[type=submit]');
        const status = $('teacherProfilePhotoStatus');
        button.disabled = true;
        status.textContent = '';
        try {
            await api('instructorProfilePhotoUpload', new FormData(profilePhotoForm));
            setProfilePhoto('/?action=instructorProfilePhoto&v=' + Date.now());
            profilePhotoForm.reset();
            status.textContent = '写真を保存しました。';
        } catch (err) {
            status.textContent = err.message;
        } finally {
            button.disabled = false;
        }
    };

    $('teacherLogout').onclick = () => logout($('teacherLogoutStatus'));

    (async () => {
        try {
            const session = await api('instructorSession');
            csrf = session.csrf;
            if (session.password_setup) showView('password');
            else if (session.authenticated) await refresh();
            else showView('login');
        } catch {
            showView('login');
            $('teacherLoginStatus').textContent = '画面を読み込めませんでした。再読み込みしてください。';
        }
    })();
})();
