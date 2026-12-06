'use strict';
(()=>{
const $=id=>document.getElementById(id);
const escapeHtml=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const state={user:null,teachers:[],teacher:null,slot:null,csrf:'',requireEmailVerification:false,
  customerReady:false,preferredSlot:null,bookingPending:false};
let overviewRequest=0;
const overviewDateLabel=new Intl.DateTimeFormat('ja-JP',{month:'numeric',day:'numeric',weekday:'short',timeZone:'Asia/Tokyo'});
const dateLabel=date=>overviewDateLabel.format(new Date(date+'T12:00:00+09:00'));
async function readBookingConfig(){
  const response=await fetch('/?action=config',{credentials:'same-origin',cache:'no-store'});
  if(!response.ok)throw Error('予約設定を読み込めません。時間をおいてもう一度お試しください。');
  return response.json();
}
async function request(action,payload,retryCsrf=true){
  const response=await fetch('/?action='+encodeURIComponent(action),{
    method:'POST',credentials:'same-origin',
    headers:{'Content-Type':'application/json','X-CSRF-Token':state.csrf},
    body:JSON.stringify(payload)
  });
  const data=await response.json().catch(()=>null);
  if(response.status===403&&data?.code==='csrf_mismatch'&&retryCsrf){
    state.csrf=(await readBookingConfig()).csrf;
    return request(action,payload,false);
  }
  if(!response.ok||!data){
    const error=Error(data?.error||'通信に失敗しました。時間をおいてもう一度お試しください。');
    error.status=response.status;
    throw error;
  }
  return data;
}
function show(page){
  for(let i=1;i<=3;i++){
    $('step'+i).hidden=page!==i;
    $('step'+i+'label').classList.toggle('active',page===i);
  }
  $('complete').hidden=page!=='complete';
  $('emailVerification').hidden=page!=='verify';
  $('availabilityOverview').hidden=page==='complete';
}
async function start(){
  try{
    const data=await readBookingConfig();
    state.csrf=data.csrf;
    const policyResponse=await fetch('/?action=corporateEmailPolicy',{credentials:'same-origin'});
    if(!policyResponse.ok)throw Error('メール確認設定を取得できません');
    const policy=await policyResponse.json();
    state.requireEmailVerification=Boolean(policy.verification_required);
  }catch(e){$('identityError').textContent=e.message;$('identity').querySelector('button').disabled=true;}
  const today=new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Tokyo',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date());
  $('consultDate').min=today>'2026-12-20'?today:'2026-12-20';
  $('consultDate').value=$('consultDate').min;
  const month=today.slice(0,7);
  const choices=Array.from($('availabilityMonth').options);
  const current=choices.find(option=>option.value>=month);
  if(current && !$('availabilityOverview').open)$('availabilityMonth').value=current.value;
}
$('identity').addEventListener('submit',async event=>{
  event.preventDefault();
  const form=event.currentTarget;
  if(!form.reportValidity())return;
  const button=form.querySelector('button[type=submit]');
  button.disabled=true;$('identityError').textContent='';
  try{
    const user=Object.fromEntries(new FormData(form));
    state.user=user;
    state.customerReady=false;
    if(state.requireEmailVerification){
      await request('corporateEmailSendCode',user);
      $('verificationDestination').textContent='送信先：'+user.email;
      $('verificationForm').reset();
      $('verificationError').textContent='';
      show('verify');
    }else{
      await finishIdentity();
    }
  }catch(e){$('identityError').textContent=e.message;}
  finally{button.disabled=false;}
});
function teacherCard(teacher){
  const id=Number(teacher.id);
  const name=escapeHtml(teacher.name);
  const summary=teacher.summary.trim();
  const qualifications=teacher.qualifications;
  const visibleQualifications=qualifications.slice(0,2);
  const remaining=qualifications.length-visibleQualifications.length;
  const hasProfile=summary||qualifications.length||teacher.career.trim()||teacher.training.trim()||teacher.message.trim();
  return `<article class="teacher" aria-labelledby="teacher-name-${id}">
    <div class="teacher-heading">
      ${teacher.photo_url?`<img src="${escapeHtml(teacher.photo_url)}" alt="${name}先生の写真" loading="lazy">`:
        '<span class="no-photo" aria-hidden="true">写真なし</span>'}
      <h3 id="teacher-name-${id}">${name}</h3>
    </div>
    <div class="teacher-credentials">
      ${visibleQualifications.length?`<div class="teacher-credentials-heading">
        <h4>資格</h4>${remaining?`<span>ほか${remaining}件</span>`:''}</div>
        <ul class="teacher-qualification-labels" role="list">${visibleQualifications.map(q=>`<li>${escapeHtml(q)}</li>`).join('')}</ul>`:''}
    </div>
    <p class="teacher-summary">${escapeHtml(summary)}</p>
    <div class="teacher-actions">
      ${hasProfile?`<button class="teacher-details-button" type="button" data-profile="${id}" aria-haspopup="dialog" aria-label="${name}先生の詳しいプロフィールを見る">詳しいプロフィールを見る</button>`:''}
      <button class="teacher-availability-button" type="button" data-teacher="${id}">この先生の空き時間を探す</button>
    </div>
  </article>`;
}
function openTeacherProfile(teacher){
  const summary=teacher.summary.trim();
  const sections=[
    ['紹介',summary],
    ['経歴',teacher.career.trim()],
    ['担当研修・専門分野',teacher.training.trim()],
    ['先生からのメッセージ',teacher.message.trim()]
  ].filter(([,text],index)=>text&&(index!==1||text!==summary));
  const qualifications=teacher.qualifications;
  const body=$('teacherProfileBody');
  $('teacherProfileTitle').textContent=teacher.name+'先生のプロフィール';
  body.innerHTML=(qualifications.length?`<section><h3>資格</h3><ul>${qualifications.map(q=>`<li>${escapeHtml(q)}</li>`).join('')}</ul></section>`:'')+
    sections.map(([heading,value])=>`<section><h3>${heading}</h3><p>${escapeHtml(value)}</p></section>`).join('');
  $('teacherProfileDialog').showModal();
  body.scrollTop=0;
}
function chooseTeacher(teacher,date,preferredSlotId){
  state.teacher=teacher;
  if(date)$('consultDate').value=date;
  $('bookingMessage').textContent='';
  show(3);
  loadSlots(preferredSlotId);
}
async function loadAvailabilityOverview(){
  const requestId=++overviewRequest;
  const days=$('availabilityDays');
  const status=$('availabilityOverviewStatus');
  const month=$('availabilityMonth').value;
  days.replaceChildren();
  status.textContent='空き日時を確認しています…';
  try{
    const response=await fetch('/?'+new URLSearchParams({action:'corporateAvailabilityOverview',month}),{cache:'no-store'});
    const result=await response.json();
    if(requestId!==overviewRequest)return;
    if(!response.ok)throw Error(result.error||'空き日時を取得できませんでした');
    const daysByDate=new Map();
    for(const slot of result.slots){
      if(!daysByDate.has(slot.date))daysByDate.set(slot.date,[]);
      daysByDate.get(slot.date).push(slot);
    }
    status.textContent=daysByDate.size?'日付を開くと、空いている時刻と先生を選べます。':'この月に予約できる日時はありません。';
    days.innerHTML=Array.from(daysByDate,([date,slots])=>{
      const times=new Set(slots.map(slot=>slot.time));
      return `<details class="availability-day"><summary>${dateLabel(date)}<span>空き ${times.size}時間帯</span></summary>
        <div class="availability-day-slots">${slots.map(slot=>`<button type="button" class="secondary" data-overview-slot="${Number(slot.id)}"
          data-date="${escapeHtml(date)}" data-teacher="${Number(slot.teacher_id)}" data-time="${escapeHtml(slot.time)}"
          data-name="${escapeHtml(slot.teacher_name)}">${escapeHtml(slot.time)}　${escapeHtml(slot.teacher_name)}先生</button>`).join('')}</div></details>`;
    }).join('');
  }catch(e){
    if(requestId===overviewRequest)status.textContent=e.message+'。一覧を開き直すと再読み込みできます。';
  }
}
$('availabilityOverview').addEventListener('toggle',()=>{
  if($('availabilityOverview').open)loadAvailabilityOverview();
});
$('availabilityMonth').addEventListener('change',loadAvailabilityOverview);
$('availabilityDays').addEventListener('click',event=>{
  const button=event.target.closest('button[data-overview-slot]');
  if(!button)return;
  const {overviewSlot,date,teacher,time,name}=button.dataset;
  const teacherId=Number(teacher);
  const slotId=Number(overviewSlot);
  $('availabilityOverview').open=false;
  const found=state.teachers.find(t=>Number(t.id)===teacherId);
  if(state.customerReady && found){chooseTeacher(found,date,slotId);return;}
  state.preferredSlot={teacherId,date,slotId};
  $('availabilitySelection').textContent=`ご希望の日時　${dateLabel(date)} ${time}　${name}先生`;
  $('availabilitySelection').hidden=false;
  $('identity').querySelector('button[type=submit]').textContent='入力内容を確認して予約へ進む';
  show(1);
  $('identity').elements.name.focus();
});
$('teacherCards').addEventListener('click',event=>{
  const button=event.target.closest('button[data-profile],button[data-teacher]');
  if(!button)return;
  const teacher=state.teachers.find(t=>Number(t.id)===Number(button.dataset.profile??button.dataset.teacher));
  if(!teacher)return;
  if(button.dataset.profile){openTeacherProfile(teacher);return;}
  chooseTeacher(teacher);
});
async function finishIdentity(){
    const result=await request('corporateAccess',state.user);
    state.teachers=result.teachers||[];
    if(!state.teachers.length)throw Error('現在公開されている先生がいません。事務局へご確認ください');
    $('teacherCards').innerHTML=state.teachers.map(teacherCard).join('');
    state.customerReady=true;
    const preferred=state.preferredSlot;
    state.preferredSlot=null;
    $('availabilitySelection').hidden=true;
    $('identity').querySelector('button[type=submit]').textContent='入力内容を確認して先生を選ぶ';
    if(preferred){
      const teacher=state.teachers.find(t=>Number(t.id)===preferred.teacherId);
      if(teacher){chooseTeacher(teacher,preferred.date,preferred.slotId);return;}
    }
    show(2);
}
$('verificationForm').addEventListener('submit',async e=>{
  e.preventDefault();
  const button=e.currentTarget.querySelector('button');
  button.disabled=true;
  $('verificationError').textContent='';
  try{
    await request('corporateEmailVerifyCode',{code:new FormData(e.currentTarget).get('code')});
    await finishIdentity();
  }catch(err){$('verificationError').textContent=err.message;}
  finally{button.disabled=false;}
});
$('verificationBack').addEventListener('click',()=>show(1));
async function loadSlots(preferredSlotId){
  state.slot=null;$('confirmBooking').disabled=true;$('chosenSlot').hidden=true;
  const date=$('consultDate').value;
  if(!date||!state.teacher||!state.user)return;
  const teacher=state.teacher;
  $('selectedTeacherLabel').textContent=teacher.name+'先生の空き時間';
  $('consultSlots').textContent='空き枠を確認しています…';
  try{
    const result=await request('corporateAvailability',{
      teacher_id:Number(teacher.id),date
    });
    if(date!==$('consultDate').value||teacher!==state.teacher)return;
    const slots=result.slots||[];
    $('consultSlots').innerHTML=slots.length?slots.map(slot=>'<button type="button" data-slot="'+Number(slot.id)+'">'+escapeHtml(slot.time)+'</button>').join(''):
      '<p>この先生の空き枠はありません。別の日か、別の先生をお選びください。</p>';
    $('consultSlots').querySelectorAll('[data-slot]').forEach(btn=>btn.addEventListener('click',()=>{
      state.slot=slots.find(s=>Number(s.id)===Number(btn.dataset.slot));
      $('consultSlots').querySelectorAll('button').forEach(el=>el.classList.toggle('selected',el===btn));
      $('bookingMessage').textContent='';
      $('chosenSlot').hidden=false;
      $('chosenSlot').textContent=state.teacher.name+'先生 / '+date+' '+state.slot.time+'〜'+
       String(Number(state.slot.time.slice(0,2))+1).padStart(2,'0')+':00';
      $('confirmBooking').disabled=state.bookingPending;
    }));
    if(preferredSlotId){
      const preferred=$('consultSlots').querySelector(`[data-slot="${preferredSlotId}"]`);
      if(preferred)preferred.click();
      else $('bookingMessage').textContent='選んだ枠は埋まりました。空いている日時を選び直してください。';
    }
  }catch(e){
    if(date===$('consultDate').value&&teacher===state.teacher)$('consultSlots').textContent='空き枠を取得できません：'+e.message;
  }
}
$('consultDate').addEventListener('change',()=>{
  $('bookingMessage').textContent='';
  loadSlots();
});
$('backToIdentity').addEventListener('click',()=>{state.customerReady=false;show(1);});
$('backToTeachers').addEventListener('click',()=>{state.slot=null;show(2);});
$('confirmBooking').addEventListener('click',async()=>{
  if(state.bookingPending||!state.user||!state.teacher||!state.slot)return;
  const teacher=state.teacher;
  const date=$('consultDate').value;
  const slotId=Number(state.slot.id);
  const btn=$('confirmBooking');
  const buttonLabel=btn.textContent;
  state.bookingPending=true;
  btn.disabled=true;
  btn.textContent='予約を確定しています…';
  $('bookingMessage').textContent='';
  try{
    const d=await request('corporateBook',{
      ...state.user,teacher_id:Number(teacher.id),slot_id:slotId
    });
    $('confirmation').textContent='予約番号 '+d.booking_id+' / '+teacher.name+'先生 / '+d.date+' '+d.time+
      '開始（相談50分）。'+(d.confirmation_email_queued?'確認メールを順次お送りします。':'予約番号をお控えください。');
    show('complete');
  }catch(e){
    if(e.status===401){
      state.customerReady=false;
      state.preferredSlot={teacherId:Number(teacher.id),date,slotId};
      show(1);
      $('identityError').textContent='予約手続きが中断されました。入力内容を確認して、もう一度進んでください。';
    }else{
      $('bookingMessage').textContent=e.message;
      if(e.status===409&&teacher===state.teacher&&date===$('consultDate').value)await loadSlots();
    }
  }finally{
    state.bookingPending=false;
    btn.textContent=buttonLabel;
    btn.disabled=!state.slot;
  }
});
start();
})();
