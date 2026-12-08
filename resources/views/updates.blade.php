@extends('layout')
@section('title','系统 · 管理')
@section('content')
@include('admin-nav',['section'=>'system'])
<section class="panel admin-panel">
    <div class="section-heading">
        <h2>版本管理</h2>
        <div class="button-row"><a class="button outline" href="{{ route('admin.logs') }}">错误日志</a><button class="button outline" type="button" id="check-update">检查更新</button></div>
    </div>
    <div class="admin-update-grid admin-table-head" aria-hidden="true">
        <span>项目</span><span>当前版本</span><span>最新版本</span><span>状态</span><span>操作</span>
    </div>
    <div class="admin-update-grid admin-update-row">
        <strong>程序</strong>
        <strong id="current-version" data-label="当前版本">{{ $current }}</strong>
        <strong id="latest-version" data-label="最新版本">—</strong>
        <span id="update-state" data-label="状态">待检查</span>
        <button class="button primary" type="button" id="apply-update" disabled>一键更新</button>
    </div>
    <p id="update-message" class="muted small" role="status" aria-live="polite"></p>
    @foreach(['styles'=>'视觉风格库'] as $kind=>$label)
        <div class="admin-update-grid admin-update-row" data-library="{{ $kind }}">
            <strong>{{ $label }} <small class="muted">{{ $libraryCurrent[$kind]['count'] }} 项</small></strong>
            <span class="library-current" data-label="当前版本">{{ $libraryCurrent[$kind]['version'] }}</span>
            <span class="library-latest" data-label="最新版本">—</span>
            <span class="library-status" data-label="状态">待检查</span>
            <button type="button" class="button primary library-apply" data-kind="{{ $kind }}" disabled>更新</button>
        </div>
    @endforeach
    <p id="library-message" class="muted small" role="status" aria-live="polite"></p>
</section>
<script>
const checkBtn=document.getElementById('check-update');
const applyBtn=document.getElementById('apply-update');
const label=document.getElementById('update-message');
const updateState=document.getElementById('update-state');
const csrf=document.querySelector('meta[name="csrf-token"]').content;
const endpointCheck=@json(route('updates.check'));
const endpointApply=@json(route('updates.apply'));
const endpointStatus=@json(route('updates.status'));
let versionAvailable=false,updating=false,pollTimer=null;
let checkingProgram=false,checkingLibraries=false,libraryApplying=false;
function syncCheckButton(){
 const busy=updating||checkingProgram||checkingLibraries||libraryApplying;
 checkBtn.disabled=busy;
 applyBtn.disabled=busy||!versionAvailable;
 document.querySelectorAll('.library-apply').forEach(button=>{button.disabled=busy||button.dataset.available!=='1';});
}
let attemptId='',requestPending=false,settledAt=0,pollBusy=false,requestError='';
const activeStates=['checking','downloading','verifying','extracting','migrating','activating'];
const labels={idle:'待检查',checking:'检查中',downloading:'下载中',verifying:'校验中',extracting:'解压中',migrating:'迁移中',activating:'切换中',done:'更新完成',failed:'更新失败'};
function setMessage(m){label.textContent=m;}
function stopTracking(){
 updating=false;
 clearTimeout(pollTimer);pollTimer=null;
 syncCheckButton();
}
function scheduleStatus(){
 if(updating&&!pollTimer)pollTimer=setTimeout(()=>{pollTimer=null;refreshStatus();},2500);
}
function startTracking(id){
 updating=true;attemptId=id||'';
 syncCheckButton();
 scheduleStatus();
}
async function refreshStatus(){
 if(pollBusy)return;
 pollBusy=true;
 try{
  const response=await fetch(endpointStatus,{credentials:'same-origin',headers:{'Accept':'application/json'},cache:'no-store'});
  if(!response.ok)throw new Error('HTTP '+response.status);
  const data=await response.json();
  const status=data.status||'idle';
  if(data.current)document.getElementById('current-version').textContent=data.current;
  if(data.running===true || (data.running===undefined&&activeStates.includes(status))){
   // Reattach to the server worker, including one started in another tab.
   if(!updating){requestPending=false;settledAt=Date.now();startTracking(data.attempt_id);}
   else if(data.attempt_id)attemptId=data.attempt_id;
   updateState.textContent=labels[status]||status;
   if(data.message)setMessage(data.message);
   return;
  }
  if(!updating){
   updateState.textContent=labels[status]||status;
   if(status==='failed'||status==='done')setMessage(data.message||labels[status]);
   return;
  }
  // Never treat a previous request's terminal state as the new result.
  if(attemptId&&data.attempt_id===attemptId){
   if(status==='done'){
    if(data.version&&data.running_version&&data.running_version!==data.version){
     setMessage('版本已切换，正在确认新程序入口…');return;
    }
    versionAvailable=false;
    stopTracking();
    updateState.textContent=labels.done;
    setMessage(data.message||'更新完成');
    const url=new URL(window.location.href);
    url.searchParams.set('_updated',data.version||String(Date.now()));
    window.location.replace(url.href);
    return;
   }
   if(status==='failed'){
    stopTracking();updateState.textContent=labels.failed;
    setMessage(data.message||'更新失败，请查看服务器日志。');return;
   }
  }
  if(!requestPending&&settledAt&&Date.now()-settledAt>15000){
   stopTracking();
   updateState.textContent='待重新检查';
   setMessage(requestError||'服务器尚未确认本次更新，当前没有运行中的任务。请检查版本后重试。');
   versionAvailable=false;applyBtn.disabled=true;
  }
 }catch(e){
  if(updating)setMessage('更新状态连接暂时中断，正在重新查询。请勿重复提交。');
 }finally{
  pollBusy=false;
  scheduleStatus();
 }
}
checkBtn.addEventListener('click',async()=>{
 if(updating||checkingProgram||libraryApplying)return;
 checkingProgram=true;syncCheckButton();applyBtn.disabled=true;setMessage('正在连接 GitHub 检查版本…');
 try{
  const res=await fetch(endpointCheck,{credentials:'same-origin',headers:{'Accept':'application/json'},cache:'no-store'});
  const data=await res.json();
  if(!res.ok)throw new Error(data.error||'无法检查更新');
  document.getElementById('current-version').textContent=data.current;
  document.getElementById('latest-version').textContent=data.latest;
  versionAvailable=Boolean(data.available);
  applyBtn.textContent=data.migration_only?'补齐数据库结构':'一键更新';
  if(!updating){
   updateState.textContent=versionAvailable?(data.migration_only?'数据库待迁移':'可更新'):'最新版本';
   setMessage(data.migration_only
    ? '当前程序版本已是最新，但还有 '+Number(data.pending_migrations||0)+' 个数据库迁移未执行。点击补齐数据库结构。'
    : (versionAvailable?'检测到 '+data.latest+'，可以一键更新。':'当前已是最新正式版。'));
  }
 }catch(e){if(!updating)setMessage('检查失败：'+e.message);versionAvailable=false;applyBtn.disabled=true;}
 finally{checkingProgram=false;syncCheckButton();}
});
applyBtn.addEventListener('click',async()=>{
 if(updating||checkingProgram||checkingLibraries||libraryApplying||!versionAvailable)return;
 if(!confirm('安装 GitHub 正式版并迁移数据库？请先备份 MySQL；迁移失败时可能已执行部分结构变更。'))return;
 const id=Array.from(crypto.getRandomValues(new Uint8Array(16)),b=>b.toString(16).padStart(2,'0')).join('');
 requestPending=true;settledAt=0;requestError='';
 startTracking(id);
 setMessage('更新已提交，正在确认服务器任务…');
 try{
  const res=await fetch(endpointApply,{method:'POST',headers:{'X-CSRF-TOKEN':csrf,'Accept':'application/json','Content-Type':'application/json'},credentials:'same-origin',body:JSON.stringify({attempt_id:id})});
  const data=await res.json();
  if(!res.ok)throw new Error(data.error||data.message||'更新失败');
  if(data.attempt_id)attemptId=data.attempt_id;
  if(updating&&data.message)setMessage(data.message);
 }catch(e){
  requestError='更新请求未确认：'+e.message+'。请检查版本后重试。';
  if(updating)setMessage('正在确认服务器是否已处理本次更新…');
 }finally{
  requestPending=false;settledAt=Date.now();
  if(updating)await refreshStatus();
 }
});

const endpointLibraryCheck=@json(route('updates.libraries.check'));
const endpointLibraryApply=@json(route('updates.libraries.apply'));
const libraryNotice=document.getElementById('library-message');
const libraryRows={};
document.querySelectorAll('[data-library]').forEach(row=>{
  libraryRows[row.dataset.library]=row;
});
async function checkLibraryVersions(only=null){
  if(updating||checkingLibraries||libraryApplying)return;
  checkingLibraries=true;syncCheckButton();
  const rows=only?[libraryRows[only]].filter(Boolean):Object.values(libraryRows);
  for(const row of rows){
    row.querySelector('.library-status').textContent='正在连接 GitHub…';
    row.querySelector('.library-apply').dataset.available='0';
  }
  try{
    const response=await fetch(endpointLibraryCheck+(only?'?kind='+encodeURIComponent(only):''),{
      credentials:'same-origin',headers:{'Accept':'application/json'},cache:'no-store'
    });
    const body=await response.json();
    if(!response.ok)throw new Error(body.error||'无法检查素材库更新');
    for(const kind of (only?[only]:['styles'])){
      const row=libraryRows[kind],info=body[kind];
      if(!row||!info)continue;
      row.querySelector('.library-current').textContent=info.current||'—';
      row.querySelector('.library-latest').textContent=info.latest||'查询失败';
      row.querySelector('.library-status').textContent=info.error||
        (info.available?'发现新版本':'已是最新版本');
      row.querySelector('.library-apply').dataset.available=info.available?'1':'0';
    }
    libraryNotice.textContent='';
  }catch(e){
    libraryNotice.textContent='库版本检查失败：'+(e.message||String(e));
    for(const row of rows)
      row.querySelector('.library-status').textContent='暂时无法检查';
  }finally{
    checkingLibraries=false;syncCheckButton();
  }
}
checkBtn.addEventListener('click',()=>checkLibraryVersions());
for(const row of Object.values(libraryRows)){
  row.querySelector('.library-apply').addEventListener('click',async event=>{
    if(updating||checkingProgram||checkingLibraries||libraryApplying)return;
    const kind=event.currentTarget.dataset.kind;
    const label='视觉风格库';
    if(!confirm('将更新'+label+'的官方文字描述内容；不会覆盖你的自定义提示词或已有项目。确定继续？'))return;
    const apply=event.currentTarget;
    libraryApplying=true;syncCheckButton();
    apply.disabled=true;
    row.querySelector('.library-status').textContent='正在更新…';
    libraryNotice.textContent='正在下载并验证'+label+'的独立数据版本…';
    try{
      const res=await fetch(endpointLibraryApply,{
        method:'POST',credentials:'same-origin',
        headers:{'X-CSRF-TOKEN':csrf,'Accept':'application/json','Content-Type':'application/json'},
        body:JSON.stringify({kind})
      });
      const result=await res.json();
      if(!res.ok)throw new Error(result.error||'更新失败');
      row.querySelector('.library-current').textContent=result.version;
      row.querySelector('.library-latest').textContent=result.version;
      row.querySelector('.library-status').textContent='已是最新版本';
      apply.dataset.available='0';
      libraryNotice.textContent=result.message||label+'已更新';
    }catch(e){
      row.querySelector('.library-status').textContent='更新失败';
      libraryNotice.textContent=label+'更新失败：'+(e.message||String(e));
      apply.dataset.available='1';
    }finally{libraryApplying=false;syncCheckButton();}
  });
}
refreshStatus();
</script>
@endsection
