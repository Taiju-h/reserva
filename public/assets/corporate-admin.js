'use strict';
(()=>{
const host=()=>document.getElementById('corporateAdminRoot');
const esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
let data=null;
async function refresh(){
  if(!host())return;
  const focusSlotForm=!document.getElementById('corporateSlotsForm')&&location.hash==='#corporateSlotsForm';
  try{
    data=await api('corporateAdmin');
    render();
    if(focusSlotForm)document.getElementById('corporateSlotsForm').scrollIntoView();
  }
  catch(e){host().innerHTML='<p class="error">'+esc(e.message)+'</p><p>未移行の場合は migrate-corporate-bookings.php を実行してください。</p>';}
}
async function showZoomStatus(probe=false){
  const root=document.getElementById('corporateZoomStatus');
  if(!root)return;
  root.textContent=probe?'Zoom APIへ接続確認中…':'Zoom設定を確認中…';
  try{
    const z=await api('zoomConfigStatus',probe?{probe:'1'}:{});
    root.innerHTML='<strong>Zoom Pro共通アカウント</strong><p>ホスト：'+esc(z.host_email||'未設定')+
      ' ／ 同時開催の設定：'+Number(z.max_concurrent_meetings||1)+'件</p>'+
      '<p>認証情報：'+(z.configured?'登録済み':'未設定')+
      ' ／ API接続：'+(z.connection==='authenticated'?'認証成功':z.connection==='failed'?'認証失敗':z.connection==='not_configured'?'未設定':'未検証')+'</p>'+
      (z.connection==='authenticated'?'<p>会議作成権限：'+(z.can_create?'確認済み':'要確認')+
        ' ／ 会議一覧の取得：'+(z.can_list?'成功':(!z.has_list_scope?'一覧の取得権限が未設定':
          '接続エラー'+(z.list_status?'（HTTP '+Number(z.list_status)+'）':'')))+'</p>':'')+
      '<p>'+(z.booking_integration_enabled?'予約ごとの会議を自動作成します。参加URLは予約確認メール、リマインダー、Googleカレンダーの予定に載ります。':
        'Zoom APIの認証情報を設定してください。予約確認メールは参加URLの発行後に送信します。')+'</p>'+
      '<p>参加URL発行済み '+Number(z.bookings.ready)+'件 ／ 発行待ち '+Number(z.bookings.pending)+'件</p>'+
      (z.bookings.last_error?'<p class="error">Zoomで会議を発行できません。'+esc(z.bookings.last_error)+'</p>':'')+
      '<button type="button" id="corporateZoomProbe" class="secondary">Zoom接続をテスト</button>'+
      (z.configured?'<details'+(z.list_status===404?' open':'')+'><summary>Zoomホストを確認・変更</summary>'+
        '<form id="corporateZoomHostForm" method="post"><label>Zoomに登録されたホストのメールアドレス'+
        '<input type="email" name="host_email" maxlength="254" required value="'+esc(z.host_email)+'"></label>'+
        '<button type="submit" name="verify" class="secondary">ホストを照合</button> '+
        '<button type="submit" name="save" disabled>ホストを保存</button></form><p id="corporateZoomHostResult" role="status"></p></details>':'')+
      '<details><summary>予約確認メールの見本</summary><p><strong>'+esc(z.preview_subject)+'</strong></p>'+
      '<textarea aria-label="予約確認メールの本文見本" readonly rows="12">'+esc(z.preview_body)+'</textarea></details>';
    document.getElementById('corporateZoomProbe').onclick=()=>showZoomStatus(true);
    const form=document.getElementById('corporateZoomHostForm');
    if(form){
      const verify=form.elements.verify;
      const save=form.elements.save;
      const message=document.getElementById('corporateZoomHostResult');
      form.elements.host_email.oninput=()=>{save.disabled=true;message.textContent='';};
      form.onsubmit=async event=>{
        event.preventDefault();
        const saving=event.submitter===save;
        const email=form.elements.host_email.value.trim();
        verify.disabled=save.disabled=true;
        try{
          await api('corporateZoomHost',{}, {host_email:email,save:saving});
          if(saving){await showZoomStatus(true);return;}
          if(email===form.elements.host_email.value.trim()){
            save.disabled=false;
            message.textContent='このアカウントで会議を取得できました。';
          }
        }catch(error){message.textContent=error.message;}
        finally{verify.disabled=false;}
      };
    }
  }catch(e){root.textContent='Zoom設定を表示できません：'+e.message;}
}
function render(){
  const campaign=data.campaign||{};
  const assigned=new Set((data.assigned||[]).map(Number));
  const active=data.teachers.filter(t=>Number(t.active));
  const assignedTeachers=active.filter(t=>assigned.has(Number(t.id)));
  const publicationBlockers=data.publication_blockers||[];
  const slotChoices=assignedTeachers.map(t=>'<label class="corporate-teacher-check"><input type="checkbox" name="teacher_ids" value="'+Number(t.id)+'"><span>'+esc(t.name)+'</span></label>').join('');
  const firstDay=campaign.starts_on||'2026-12-20';
  const lastDay=campaign.ends_on||'2027-02-28';
  const firstOpenDay=Object.keys(data.slot_times||{}).find(date=>date>=today())||firstDay;
  const teachers=active.map(t=>'<label class="corporate-teacher-check"><input type="checkbox" value="'+Number(t.id)+'" '+(assigned.has(Number(t.id))?'checked':'')+'><span>'+esc(t.name)+'</span></label>').join('');
  const slots=(data.slots||[]).slice(-120).map(s=>{
    const status=s.booked_id?'予約済み':s.outside_hours?'受付時間外':Number(s.blocked)?'受付停止':'空き';
    return '<tr><td>'+esc(s.starts_at)+'</td><td>'+esc(s.teacher_name)+'</td><td>'+status+'</td><td>'+
      (s.booked_id?'—':'<button type="button" class="secondary" data-remove-slot="'+Number(s.id)+'">削除</button>')+
      '</td></tr>';
  }).join('');
  host().innerHTML='<div class="actions hana-corporate-shortcuts"><a href="#corporateSlotsForm">予約枠を登録</a><a href="/admin?page=bookings&amp;view=tanseisha">丹青社の予約一覧</a>'+
    (campaign.name?'<a href="/tanseisha" target="_blank" rel="noopener">公開ページを開く</a>':'')+'</div>'+
    '<h3>案件設定</h3><p class="muted">専用URL：<a target="_blank" rel="noopener noreferrer" href="/tanseisha">/tanseisha</a>　期間：2026/12/20〜2027/2/28　休業：12/28〜1/3</p>'+
    '<form id="corporateSetupForm"><label>案件名<input name="name" maxlength="150" value="'+esc(campaign.name||'丹青社 キャリア相談')+'" required></label>'+
    '<h3>参加する講師を選択</h3>'+
    '<div class="corporate-teachers">'+teachers+'</div><p id="corporateTeacherCount">選択 '+assignedTeachers.length+'名（上限10名）</p><button type="submit">案件と担当講師を保存</button></form>'+
    '<p id="corporateSetupStatus" role="status"></p>'+
    '<h3>予約枠をまとめて登録</h3>'+
    '<form id="corporateSlotsForm">'+
    '<fieldset><legend>担当講師</legend>'+
    (slotChoices?'<button type="button" class="secondary" id="corporateSlotSelectAll">全員を選択</button><div class="corporate-teachers">'+slotChoices+'</div>':'<p class="muted">案件設定で担当講師を保存してください。</p>')+'</fieldset>'+
    '<div class="row"><label>開始日<input type="date" name="from" min="'+esc(firstDay)+'" max="'+esc(lastDay)+'" value="'+esc(firstOpenDay)+'" required></label>'+
    '<label>終了日（任意）<input type="date" name="until" min="'+esc(firstOpenDay)+'" max="'+esc(lastDay)+'"></label></div>'+
    '<p class="muted">1日分を登録するときは、開始日だけ選択してください。</p>'+
    '<label>開始時刻<select name="time_mode"><option value="all">受付可能な全時間</option><option value="custom">時間を指定</option></select></label>'+
    '<fieldset id="corporateCustomHours" hidden><legend>登録する開始時刻</legend><div class="corporate-hours">'+[8,9,10,11,12,13,14,15,16,17,18,19].map(h=>'<label><input type="checkbox" name="hours" value="'+h+'"> '+String(h).padStart(2,'0')+':00</label>').join('')+'</div></fieldset>'+
    '<p id="corporateSlotEstimate" class="hana-slot-estimate" role="status"></p>'+
    '<button type="submit" disabled>予約枠を登録</button></form><p id="corporateSlotsStatus" role="status"></p>'+
    (data.can_manage_publication?'<h3>Zoom連携</h3><div id="corporateZoomStatus">設定確認中…</div>':'')+
    (data.can_manage_publication?'<h3>Googleカレンダー</h3><div id="corporateCalendarSettings">設定を読み込み中…</div>':'')+
    '<h3>公開状態</h3><p><strong>'+(campaign.published?(data.intake_started?'受付中':'受付開始予定 '+esc(data.intake_opens_on)):'非公開（準備中）')+'</strong></p>'+
    (data.can_manage_publication?'<h3>予約・キャンセルの通知メール</h3><div id="corporateBookingMailSettings">設定を読み込み中…</div>':'')+
    (publicationBlockers.length?'<ul id="corporatePublicationBlockers">'+publicationBlockers.map(reason=>'<li>'+esc(reason)+'</li>').join('')+'</ul>':'')+
    (data.can_manage_publication&&data.publication_review_required?'<form id="corporatePublicationReview"><label><input type="checkbox" required> 個人情報の利用目的・保存・アクセス権を確認しました</label><button type="submit" class="secondary">確認を記録する</button></form><p id="corporatePublicationReviewStatus" role="status"></p>':'')+
    (data.can_manage_publication?'<button type="button" id="corporatePublish" class="secondary" '+(!campaign.name||publicationBlockers.length?'disabled':'')+'>'+(campaign.published?'予約受付を停止する':'予約受付を公開する')+'</button>':'')+
    '<h3>予約枠一覧（直近120件表示）</h3><div class="scroll"><table><thead><tr><th>日時</th><th>先生</th><th>状態</th><th>操作</th></tr></thead><tbody>'+slots+'</tbody></table></div>'+
    '<h3>実績・請求集計</h3><p>見積：30名 × 8,000円 = 240,000円（構築費別）</p>'+
    '<p><strong>実施済み '+Number(data.counts?.completed||0)+'件 × 8,000円 = '+Number(data.completed_total_jpy||0).toLocaleString('ja-JP')+'円</strong></p>'+
    '<p class="muted">予約数ではなく「実施済み」件数のみ請求対象とします。</p>'+
    '<div class="corporate-invoice-export"><label>請求対象月（空欄なら全期間） <input type="month" id="corporateInvoiceMonth" min="2026-12" max="2027-02"></label>'+
    '<button type="button" id="corporateInvoiceDownload">実施済み件数CSVを出力</button></div>'+
    '<p><a href="/admin?page=bookings&amp;view=tanseisha">丹青社の予約一覧を開く</a></p>';
  showZoomStatus();
  window.refreshCorporateCalendar?.();
  window.refreshCorporateBookingMail?.();
  document.getElementById('corporateInvoiceDownload').onclick=()=>{
    const month=document.getElementById('corporateInvoiceMonth').value;
    const url='/?action=corporateInvoiceCsv'+(month?'&month='+encodeURIComponent(month):'');
    window.location.assign(url);
  };
  const setup=document.getElementById('corporateSetupForm');
  const checkboxes=[...setup.querySelectorAll('input[type=checkbox]')];
  checkboxes.forEach(c=>c.addEventListener('change',()=>{document.getElementById('corporateTeacherCount').textContent='選択 '+checkboxes.filter(x=>x.checked).length+'名（上限10名）';}));
  setup.addEventListener('submit',async e=>{
    e.preventDefault();
    const ids=checkboxes.filter(x=>x.checked).map(x=>Number(x.value));
    if(ids.length>10){document.getElementById('corporateSetupStatus').textContent='最大10名です';return;}
    const payload={...Object.fromEntries(new FormData(setup)),teacher_ids:ids};
    try{await api('corporateSetup',{},payload);await refresh();document.getElementById('corporateSetupStatus').textContent='案件と担当講師を保存しました。';}
    catch(err){document.getElementById('corporateSetupStatus').textContent=err.message;}
  });
  bindSlotForm();
  document.getElementById('corporatePublicationReview')?.addEventListener('submit',async event=>{
    event.preventDefault();
    const button=event.target.querySelector('button');
    button.disabled=true;
    try{await api('corporatePublicationReview',{}, {privacy_confirmed:true});await refresh();}
    catch(err){document.getElementById('corporatePublicationReviewStatus').textContent=err.message;button.disabled=false;}
  });
  document.getElementById('corporatePublish')?.addEventListener('click',async()=>{
    const publish=!campaign.published;
    if(!confirm(publish?'登録済みの担当講師と空き枠で、丹青社の予約受付を開始しますか？':'予約受付を停止しますか？'))return;
    try{await api('corporatePublish',{}, {published:publish});await refresh();}
    catch(err){alert(err.message);}
  });
  host().querySelectorAll('[data-remove-slot]').forEach(btn=>btn.addEventListener('click',async()=>{
    if(!confirm('この未予約枠を削除しますか？'))return;
    try{await api('corporateSlotDelete',{}, {id:Number(btn.dataset.removeSlot)});await refresh();}
    catch(e){alert(e.message);}
  }));
}
function bindSlotForm(){
  const form=document.getElementById('corporateSlotsForm');
  const submit=form.querySelector('button[type=submit]');
  const teacherInputs=[...form.querySelectorAll('[name=teacher_ids]')];
  const hourInputs=[...form.querySelectorAll('[name=hours]')];
  const existing=new Set((data.slots||[]).map(slot=>Number(slot.teacher_id)+':'+slot.starts_at.slice(0,16)));
  const daySlots=Object.entries(data.slot_times||{});
  const selectAll=document.getElementById('corporateSlotSelectAll');
  let saving=false;
  const readSelection=()=>{
    const {from,until,time_mode}=form.elements;
    return {
      from:from.value,until:until.value,all_hours:time_mode.value==='all',
      teacher_ids:teacherInputs.filter(input=>input.checked).map(input=>Number(input.value)),
      hours:hourInputs.filter(input=>input.checked).map(input=>Number(input.value))
    };
  };
  const estimate=()=>{
    const selection=readSelection();
    form.elements.until.min=selection.from;
    document.getElementById('corporateCustomHours').hidden=selection.all_hours;
    if(selectAll)selectAll.textContent=selection.teacher_ids.length===teacherInputs.length?'選択を解除':'全員を選択';
    let add=0;
    let duplicates=0;
    const last=selection.until||selection.from;
    if(selection.from && form.elements.from.validity.valid && form.elements.until.validity.valid){
      for(const [date,slots] of daySlots){
        if(date<selection.from||date>last)continue;
        for(const slot of slots){
          if(!selection.all_hours&&!selection.hours.includes(Number(slot.id)))continue;
          for(const id of selection.teacher_ids){
            if(existing.has(id+':'+date+' '+slot.time))duplicates++;
            else add++;
          }
        }
      }
    }
    document.getElementById('corporateSlotEstimate').textContent=selection.teacher_ids.length+'名・新規 '+add+'枠'+
      (duplicates?'（登録済み '+duplicates+'枠）':'');
    submit.disabled=saving||add===0;
    return add;
  };
  if(selectAll)selectAll.onclick=()=>{
    const checked=teacherInputs.some(input=>!input.checked);
    teacherInputs.forEach(input=>{input.checked=checked;});
    estimate();
  };
  form.addEventListener('change',estimate);
  form.addEventListener('submit',async event=>{
    event.preventDefault();
    if(saving||!estimate())return;
    const payload=readSelection();
    saving=true;
    submit.disabled=true;
    const status=document.getElementById('corporateSlotsStatus');
    status.textContent='登録しています…';
    try{
      const result=await api('corporateGenerateSlots',{},payload);
      await refresh();
      const next=document.getElementById('corporateSlotsForm');
      if(!next)return;
      next.elements.from.value=payload.from;
      next.elements.until.value=payload.until;
      next.elements.time_mode.value=payload.all_hours?'all':'custom';
      next.querySelectorAll('[name=teacher_ids]').forEach(input=>{input.checked=payload.teacher_ids.includes(Number(input.value));});
      next.querySelectorAll('[name=hours]').forEach(input=>{input.checked=payload.hours.includes(Number(input.value));});
      next.dispatchEvent(new Event('change'));
      document.getElementById('corporateSlotsStatus').textContent=result.created+'枠を登録しました。'+
        (result.existing?' 登録済み '+result.existing+'枠。':'');
    }catch(error){
      status.textContent=error.message;
      saving=false;
      estimate();
    }
  });
  estimate();
}
window.refreshCorporateAdmin=refresh;
})();
