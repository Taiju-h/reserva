'use strict';

(() => {
    const {standard, daily} = JSON.parse(document.getElementById('instructorDemoPlan').textContent);
    const stamp = (date, time) => date + ' ' + time + ':00';
    const slots = new Map([
        [stamp('2026-12-20', '09:00'), '空き'],
        [stamp('2026-12-20', '10:00'), '予約済み'],
        [stamp('2026-12-21', '18:00'), '空き'],
    ]);
    const blocks = new Set([stamp('2026-12-21', '00:00')]);
    const dayIsBlocked = date => blocks.has(stamp(date, '00:00'));

    window.instructorDemo = (action, payload) => {
        switch (action) {
        case 'instructorMySlots':
            return {
                teacher: {name: 'サンプル講師'},
                assigned: true,
                slots: Array.from(slots, ([starts_at, state]) => ({starts_at, state})),
                blocks: Array.from(blocks),
                slot_times: daily,
                now: '2026-12-19 12:00:00',
            };
        case 'instructorScheduleSet': {
            const {date, time, open} = payload;
            const key = stamp(date, time || '00:00');
            if (slots.get(key) === '予約済み') throw Error('予約済みの枠は変更できません');
            if (!open) blocks.add(key);
            else {
                if (time && dayIsBlocked(date)) throw Error('この日の受付停止を解除してから追加してください');
                blocks.delete(key);
                if (time) slots.set(key, '空き');
            }
            return {ok: true};
        }
        case 'instructorSlotBatch': {
            const {from, until, days, hours} = payload;
            let created = 0;
            let blocked = 0;
            for (const [date, times] of Object.entries(from === until ? daily : standard)) {
                if (date < from || date > until || !days.includes(new Date(date + 'T00:00:00Z').getUTCDay())) continue;
                for (const {id, time} of times) {
                    if (!hours.includes(id)) continue;
                    const key = stamp(date, time);
                    if (dayIsBlocked(date) || blocks.has(key)) blocked++;
                    else if (!slots.has(key)) {
                        slots.set(key, '空き');
                        created++;
                    }
                }
            }
            return {created, blocked};
        }
        default:
            throw Error('デモ画面ではこの操作を実行できません');
        }
    };
})();
