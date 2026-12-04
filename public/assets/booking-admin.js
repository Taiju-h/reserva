'use strict';
(()=>{
const get=id=>document.getElementById(id);
const rows=get('bookings');
const search=get('bookingSearch');
const dateFilter=get('bookingDateFilter');
const statusFilter=get('bookingStatusFilter');
const trashFilter=get('bookingTrashFilter');
const listStatus=get('bookingListStatus');
const actionStatus=get('bookingActionStatus');
const teacherDialog=get('bookingTeacherDialog');
const teacherForm=get('bookingTeacherForm');
const teacherSelect=get('bookingTeacherSelect');
const isCorporate=new URLSearchParams(location.search).get('view')==='tanseisha';
const statuses={
  pending_review:['申込み確認待ち','waiting'],
  pending_payment:['決済待ち','waiting'],
  confirmed:['予約確定','confirmed'],
  completed:['実施済み','confirmed'],
  cancelled:['取消済み','inactive'],
  expired:['決済期限切れ','inactive'],
  no_show:['欠席','inactive']
};
const statusKeys=isCorporate
  ? ['confirmed','completed','cancelled','no_show']
  : ['pending_review','pending_payment','confirmed','cancelled','expired'];
const dayFormat=new Intl.DateTimeFormat('ja-JP',{
  year:'numeric',month:'numeric',day:'numeric',weekday:'short',timeZone:'Asia/Tokyo'
});
let bookings=[];
let teachers=[];
let editingBookingId=null;
let requestId=0;
let loading=false;

function formatDay(date){
  const local=new Date(date+'T00:00:00+09:00');
  return Number.isNaN(local.getTime())?date:dayFormat.format(local);
}
function makeAction(booking,action,label,question=''){
  return '<button type="button" class="secondary" data-booking-id="'+Number(booking.id)+
    '" data-booking-action="'+action+'" data-booking-question="'+esc(question)+'">'+esc(label)+'</button>';
}
function bookingActions(booking){
  if(booking.status==='confirmed'){
    const cancel=makeAction(booking,'cancelled','予約を取消','この予約を取り消しますか？');
    if(!isCorporate)return cancel;
    const end=new Date(booking.ends_at.replace(' ','T')+'+09:00').getTime();
    if(end>Date.now())return cancel;
    return makeAction(booking,'completed','実施済みにする','実施済みとして請求対象にしますか？')+
      makeAction(booking,'no_show','欠席','欠席として記録しますか？')+cancel;
  }
  if(!isCorporate && booking.status==='pending_review')
    return makeAction(booking,'confirmed','申込みを確定','この申込みを確定しますか？');
  if(!isCorporate && booking.status==='cancelled')
    return makeAction(booking,'confirmed','予約を復帰','この予約を復帰しますか？');
  return '';
}
function renderRow(booking){
  const date=booking.starts_at.slice(0,10);
  const start=booking.starts_at.slice(11,16);
  const end=booking.ends_at.slice(11,16);
  const endDate=booking.ends_at.slice(0,10);
  const time=start+(end?'〜'+(endDate===date?'':formatDay(endDate)+' ')+end:'');
  const title=isCorporate?'キャリア相談':booking.menu_name;
  const email=booking.customer_email||booking.email;
  const phone=booking.customer_phone||booking.phone;
  const contact=[email,phone].filter(Boolean).map(x=>'<span>'+esc(x)+'</span>').join('');
  const [label,tone]=statuses[booking.status]||['状態未設定','inactive'];
  const actions=booking.deleted_at?makeAction(booking,'restore','削除を戻す'):
    bookingActions(booking)+makeAction(booking,'delete','削除','この予約を一覧から削除しますか？　予約枠を空ける場合は「予約を取消」を選んでください。');
  return '<tr><td class="hana-booking-time"><small>'+esc(formatDay(date))+'</small><strong>'+esc(time)+'</strong></td>'+
    '<td><strong>'+esc(title)+'</strong><small>予約番号 '+Number(booking.id)+'</small></td>'+
    '<td><strong>'+esc(booking.teacher_name||'担当講師未設定')+'</strong>'+
    (!isCorporate&&!booking.deleted_at?'<button type="button" class="secondary hana-booking-assign" data-assign-booking="'+Number(booking.id)+'">'+
      (booking.teacher_name?'担当を変更':'担当を選ぶ')+'</button>':'')+'</td>'+
    '<td><strong>'+esc(booking.customer_name)+'</strong>'+
    (contact?'<details><summary>連絡先・詳細</summary><div class="hana-booking-contact">'+contact+'</div></details>':'')+'</td>'+
    '<td><span class="hana-booking-status '+tone+'">'+esc(label)+'</span>'+
    (booking.deleted_at?'<small>削除 '+esc(formatDay(booking.deleted_at.slice(0,10)))+' '+esc(booking.deleted_at.slice(11,16))+'</small>':'')+'</td>'+
    '<td><div class="hana-booking-actions">'+actions+'</div></td></tr>';
}
function render(){
  if(loading)return;
  const q=search.value.normalize('NFKC').replace(/\s+/g,'').toLowerCase();
  const filtered=bookings.filter(booking=>{
    if(dateFilter.value && !booking.starts_at.startsWith(dateFilter.value))return false;
    if(statusFilter.value && booking.status!==statusFilter.value)return false;
    return !q || [booking.customer_name,booking.customer_email,booking.email,booking.customer_phone,booking.phone,
      booking.menu_name,booking.teacher_name,booking.id].some(value=>
        String(value??'').normalize('NFKC').replace(/\s+/g,'').toLowerCase().includes(q));
  });
  const deleted=trashFilter.value==='deleted';
  listStatus.textContent=(isCorporate?'丹青社':'一般予約')+(deleted?'・削除済み':'')+' '+filtered.length+'件'+
    (filtered.length===bookings.length?'':'／読込 '+bookings.length+'件')+(bookings.length===500?'（表示上限500件）':'');
  rows.innerHTML=filtered.map(renderRow).join('')||
    '<tr><td colspan="6" class="muted">'+(bookings.length?'条件に一致する予約はありません。':
      deleted?'削除済みの予約はありません。':'予約はまだありません。')+'</td></tr>';
}
search.addEventListener('input',render);
dateFilter.addEventListener('change',render);
statusFilter.addEventListener('change',render);
trashFilter.addEventListener('change',refresh);
get('closeBookingTeacherDialog').addEventListener('click',()=>teacherDialog.close());
function openTeacherForm(id){
  const booking=bookings.find(item=>Number(item.id)===id);
  if(!booking)return;
  const assigned=Number(booking.assigned_teacher_id)||0;
  editingBookingId=id;
  get('bookingTeacherDialogTitle').textContent='担当講師を設定（予約番号 '+id+'）';
  get('bookingTeacherError').textContent='';
  teacherSelect.innerHTML='<option value="0">メニューの担当講師を使う</option>'+
    teachers.map(teacher=>'<option value="'+Number(teacher.id)+'">'+esc(teacher.name)+'</option>').join('');
  if(assigned&&!teachers.some(teacher=>Number(teacher.id)===assigned)){
    teacherSelect.insertAdjacentHTML('beforeend','<option value="'+assigned+'" disabled>'+esc(booking.teacher_name)+'（停止中）</option>');
  }
  teacherSelect.value=String(assigned);
  teacherDialog.showModal();
}
teacherForm.addEventListener('submit',async event=>{
  event.preventDefault();
  if(!editingBookingId)return;
  const save=teacherForm.querySelector('[type=submit]');
  if(save.disabled)return;
  save.disabled=true;
  try{
    await api('assignBookingTeacher',{}, {id:editingBookingId,teacher_id:Number(teacherSelect.value)});
    teacherDialog.close();
    actionStatus.textContent='担当講師を保存しました。';
    await refresh();
  }catch(e){get('bookingTeacherError').textContent=e.message;}
  finally{save.disabled=false;}
});
rows.addEventListener('click',async event=>{
  const assign=event.target.closest('[data-assign-booking]');
  if(assign&&!loading){openTeacherForm(Number(assign.dataset.assignBooking));return;}
  const button=event.target.closest('[data-booking-id]');
  if(loading||!button||button.disabled)return;
  const {bookingId,bookingAction,bookingQuestion}=button.dataset;
  if(bookingQuestion&&!confirm(bookingQuestion))return;
  button.disabled=true;
  actionStatus.textContent='';
  try{
    if(bookingAction==='delete'||bookingAction==='restore'){
      await api('adminBookingTrash',{},{
        id:Number(bookingId),kind:isCorporate?'tanseisha':'general',operation:bookingAction
      });
      actionStatus.textContent=bookingAction==='delete'?'予約を一覧から削除しました。':'予約を一覧に戻しました。';
    }else{
      const result=await api(isCorporate?'corporateBookingStatus':'setStatus',{},{
        id:Number(bookingId),status:bookingAction
      });
      if(isCorporate&&bookingAction==='cancelled'){
        actionStatus.textContent=result.cancellation_email_sent===true?'予約を取り消し、利用者へメールを送信しました。':
          result.cancellation_email_sent===false?'予約を取り消しました。メールを送信できなかったため、利用者へ個別にご連絡ください。':'予約は取消済みです。';
      }
    }
    await refresh();
  }catch(e){
    actionStatus.textContent=e.message;
    button.disabled=false;
  }
});
async function refresh(){
  const id=++requestId;
  loading=true;
  listStatus.textContent='予約を読み込み中…';
  try{
    const params=trashFilter.value==='deleted'?{deleted:'1'}:{};
    const loaded=await api(isCorporate?'corporateBookingList':'generalBookingList',params);
    if(id!==requestId)return;
    bookings=loaded.bookings||[];
    teachers=loaded.teachers||[];
    loading=false;
    render();
  }catch(e){
    if(id!==requestId)return;
    loading=false;
    bookings=[];
    listStatus.textContent='予約を読み込めませんでした。'+e.message;
    rows.innerHTML='';
  }
}
statusFilter.innerHTML+=statusKeys.map(key=>'<option value="'+key+'">'+statuses[key][0]+'</option>').join('');
get(isCorporate?'corporateBookingsTab':'generalBookingsTab').setAttribute('aria-current','page');
get('corporateSlotShortcut').hidden=!isCorporate;
window.refreshBookingList=refresh;
})();
