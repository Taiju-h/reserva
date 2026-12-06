'use strict';
(()=>{
const $=id=>document.getElementById(id);
const escapeHtml=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const state={user:null,teachers:[],teacher:null,slot:null,csrf:'',requireEmailVerification:false};
async function request(action,payload){
  const response=await fetch('/?action='+encodeURIComponent(action),{
    method:'POST',credentials:'same-origin',
    headers:{'Content-Type':'application/json','X-CSRF-Token':state.csrf},
    body:JSON.stringify(payload)
  });
  const data=await response.json();
  if(!response.ok)throw Error(data.error||'通信に失敗しました');
  return data;
}
function show(page){
  for(let i=1;i<=3;i++){
    $('step'+i).hidden=page!==i;
    $('step'+i+'label').classList.toggle('active',page===i);
  }
  $('complete').hidden=page!=='complete';
  $('emailVerification').hidden=page!=='verify';
}
async function start(){
  try{
    const response=await fetch('/?action=config',{credentials:'same-origin'});
    const data=await response.json();
    if(!response.ok)throw Error(data.error||'設定を読み込めません');
    state.csrf=data.csrf;
    const policyResponse=await fetch('/?action=corporateEmailPolicy',{credentials:'same-origin'});
    if(!policyResponse.ok)throw Error('メール確認設定を取得できません');
    const policy=await policyResponse.json();
    state.requireEmailVerification=Boolean(policy.verification_required);
  }catch(e){$('identityError').textContent=e.message;$('identity').querySelector('button').disabled=true;}
  const today=new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Tokyo',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date());
  $('consultDate').min=today>'2026-12-20'?today:'2026-12-20';
  $('consultDate').value=$('consultDate').min;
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
$('teacherCards').addEventListener('click',event=>{
  const button=event.target.closest('button[data-profile],button[data-teacher]');
  if(!button)return;
  const teacher=state.teachers.find(t=>Number(t.id)===Number(button.dataset.profile??button.dataset.teacher));
  if(!teacher)return;
  if(button.dataset.profile){openTeacherProfile(teacher);return;}
  state.teacher=teacher;
  state.slot=null;
  $('selectedTeacherLabel').textContent=teacher.name+'先生の空き時間';
  show(3);loadSlots();
});
async function finishIdentity(){
    const result=await request('corporateAccess',state.user);
    state.teachers=result.teachers||[];
    if(!state.teachers.length)throw Error('現在公開されている先生がいません。事務局へご確認ください');
    $('teacherCards').innerHTML=state.teachers.map(teacherCard).join('');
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
async function loadSlots(){
  state.slot=null;$('confirmBooking').disabled=true;$('chosenSlot').hidden=true;
  $('bookingMessage').textContent='';
  const date=$('consultDate').value;
  if(!date||!state.teacher||!state.user)return;
  $('consultSlots').textContent='空き枠を確認しています…';
  try{
    const result=await request('corporateAvailability',{
      teacher_id:Number(state.teacher.id),date
    });
    if(date!==$('consultDate').value)return;
    const slots=result.slots||[];
    $('consultSlots').innerHTML=slots.length?slots.map(slot=>'<button type="button" data-slot="'+Number(slot.id)+'">'+escapeHtml(slot.time)+'</button>').join(''):
      '<p>この先生の空き枠はありません。別の日か、別の先生をお選びください。</p>';
    $('consultSlots').querySelectorAll('[data-slot]').forEach(btn=>btn.addEventListener('click',()=>{
      state.slot=slots.find(s=>Number(s.id)===Number(btn.dataset.slot));
      $('consultSlots').querySelectorAll('button').forEach(el=>el.classList.toggle('selected',el===btn));
      $('chosenSlot').hidden=false;
      $('chosenSlot').textContent=state.teacher.name+'先生 / '+date+' '+state.slot.time+'〜'+
       String(Number(state.slot.time.slice(0,2))+1).padStart(2,'0')+':00';
      $('confirmBooking').disabled=false;
    }));
  }catch(e){$('consultSlots').textContent='空き枠を取得できません：'+e.message;}
}
$('consultDate').addEventListener('change',loadSlots);
$('backToIdentity').addEventListener('click',()=>show(1));
$('backToTeachers').addEventListener('click',()=>{state.slot=null;show(2);});
$('confirmBooking').addEventListener('click',async()=>{
  if(!state.user||!state.teacher||!state.slot)return;
  const btn=$('confirmBooking');btn.disabled=true;
  $('bookingMessage').textContent='';
  try{
    const d=await request('corporateBook',{
      ...state.user,teacher_id:Number(state.teacher.id),slot_id:Number(state.slot.id)
    });
    $('confirmation').textContent='予約番号 '+d.booking_id+' / '+state.teacher.name+'先生 / '+d.date+' '+d.time+
      '開始（相談50分）。'+(d.confirmation_email_queued?'確認メールを順次お送りします。':'予約番号をお控えください。');
    show('complete');
  }catch(e){
    $('bookingMessage').textContent=e.message;
    await loadSlots();
  }finally{btn.disabled=false;}
});
start();
})();
