@extends('layout')
@section('title','模型和提示词设置')
@section('content')
<div class="headline"><h1>设置</h1>@if($account??null)<a class="button outline" href="{{ route('account.password') }}">修改密码</a>@endif</div>

<div class="model-settings-grid">
<section class="panel settings-panel"><h2>文本模型</h2>
@if($account??null)
<div class="model-source-row" data-model-source><strong data-current-source>{{ $account->text_source==='group'?'分组模型':'个人模型' }}</strong><span class="muted" data-effective-model>{{ $effectiveModels['ai.text.model']??'未配置' }}</span>
@if($groupTextReady)<form method="post" action="{{ route('settings.source') }}">@csrf<input type="hidden" name="kind" value="text"><input type="hidden" name="source" value="{{ $account->text_source==='group'?'personal':'group' }}"><button class="button outline" type="submit">{{ $account->text_source==='group'?'使用个人模型':'使用分组模型' }}</button></form>@endif</div>
@if(isset($usage['text']))<p class="muted small">今日调用：个人 {{ $usage['text']['personal'] }} · 分组 {{ $usage['text']['group'] }}@if(isset($usage['text']['remaining'])) · 分组剩余 {{ $usage['text']['remaining'] }}@endif</p>@endif
@if($account->text_source==='group')<details class="personal-model-editor"><summary>配置个人模型</summary>@endif
@endif
<form method="post" action="{{ route('settings.save') }}" class="form-stack" data-model-kind="text" data-inline-settings="model">@csrf
<input type="hidden" name="kind" value="text">
<label>API Base URL<input type="url" name="api_base" value="{{ old('kind')==='text'?old('api_base',$textApiBase):$textApiBase }}" required placeholder="https://api.example.com/v1"></label>
<label>API Key<input name="api_key" type="password" autocomplete="new-password" placeholder="{{ $textHasKey?'已加密保存，留空保留':'输入 API Key' }}"></label>
<label>模型名称<input name="model" value="{{ old('kind')==='text'?old('model',$textModel):$textModel }}" maxlength="191" required placeholder="如 deepseek-chat"></label>
<div class="model-discovery-controls">
<button type="button" class="button outline model-detect"><span aria-hidden="true">⌕</span> 检测可用模型</button>
<select class="model-detected-list" aria-label="选择检测到的文本模型" hidden disabled></select>
<label class="model-show-all" hidden><input type="checkbox">显示全部模型</label>
</div>
<p class="model-discovery-state hint" role="status" aria-live="polite"></p>
<button class="button primary wide" type="submit">{{ ($account??null)?'保存并使用个人模型':'保存文本模型' }}</button></form>@if(($account??null)&&$account->text_source==='group')</details>@endif</section>

<section class="panel settings-panel"><h2>图片模型</h2>
@if($account??null)
<div class="model-source-row" data-model-source><strong data-current-source>{{ $account->image_source==='group'?'分组模型':'个人模型' }}</strong><span class="muted" data-effective-model>{{ $effectiveModels['ai.image.model']??'未配置' }}</span>
@if($groupImageReady)<form method="post" action="{{ route('settings.source') }}">@csrf<input type="hidden" name="kind" value="image"><input type="hidden" name="source" value="{{ $account->image_source==='group'?'personal':'group' }}"><button class="button outline" type="submit">{{ $account->image_source==='group'?'使用个人模型':'使用分组模型' }}</button></form>@endif</div>
@if(isset($usage['image']))<p class="muted small">今日调用：个人 {{ $usage['image']['personal'] }} · 分组 {{ $usage['image']['group'] }}@if(isset($usage['image']['remaining'])) · 分组剩余 {{ $usage['image']['remaining'] }}@endif</p>@endif
@if($account->image_source==='group')<details class="personal-model-editor"><summary>配置个人模型</summary>@endif
@endif
<form method="post" action="{{ route('settings.save') }}" class="form-stack" data-model-kind="image" data-inline-settings="model">@csrf
<input type="hidden" name="kind" value="image">
<label>API Base URL<input type="url" name="api_base" value="{{ old('kind')==='image'?old('api_base',$imageApiBase):$imageApiBase }}" required placeholder="https://api.example.com/v1"></label>
<label>API Key<input name="api_key" type="password" autocomplete="new-password" placeholder="{{ $imageHasKey?'已加密保存，留空保留':'输入 API Key' }}"></label>
<label>模型名称<input name="model" value="{{ old('kind')==='image'?old('model',$imageModel):$imageModel }}" maxlength="191" required placeholder="如 gpt-image-1"></label>
<div class="model-discovery-controls">
<button type="button" class="button outline model-detect"><span aria-hidden="true">⌕</span> 检测可用模型</button>
<select class="model-detected-list" aria-label="选择检测到的图片模型" hidden disabled></select>
<label class="model-show-all" hidden><input type="checkbox">显示全部模型</label>
</div>
<p class="model-discovery-state hint" role="status" aria-live="polite"></p>
<label>图片生成模式<select name="delivery">
<option value="chatgpt2api_tasks" @selected($imageDelivery==='chatgpt2api_tasks')>chatgpt2api 3.x · 异步</option>
<option value="openai_sync" @selected($imageDelivery==='openai_sync')>OpenAI 兼容 · 同步</option>
</select></label>
<button class="button primary wide" type="submit">{{ ($account??null)?'保存并使用个人模型':'保存图片模型' }}</button></form>@if(($account??null)&&$account->image_source==='group')</details>@endif</section>
</div>

<div class="section-heading space"><h2>提示词管理</h2></div>

<div class="model-settings-grid prompt-settings-grid">
@foreach($prompts as $kind=>$item)
<section class="panel prompt-settings-panel">
<div class="section-heading"><h2>{{ $item['label'] }}</h2></div>
<a class="source-link small" href="{{ $item['source_url'] }}" target="_blank" rel="noopener noreferrer">参考来源：{{ $item['source'] }}</a>
<form method="post" action="{{ route('settings.prompts.save') }}" class="form-stack" data-inline-settings="prompt">@csrf
<input type="hidden" name="kind" value="{{ $kind }}">
<label>版本
<select name="mode">
<option value="reference" @selected($item['mode']==='reference')>参考版</option>
<option value="custom" @selected($item['mode']==='custom')>自定义版</option>
</select></label>
<label data-prompt-version="reference" @if($item['mode']!=='reference') hidden @endif>参考版提示词<textarea name="reference" rows="8" maxlength="25000" required @disabled($item['mode']!=='reference')>{{ $item['reference'] }}</textarea></label>
<label data-prompt-version="custom" @if($item['mode']!=='custom') hidden @endif>自定义提示词<textarea name="custom" rows="8" maxlength="25000" placeholder="可留空" @disabled($item['mode']!=='custom')>{{ $item['custom'] }}</textarea></label>
<button class="button primary" type="submit">保存</button>
</form>
<form method="post" action="{{ route('settings.prompts.reset',$kind) }}" class="prompt-reset" data-inline-settings="reset">@csrf
<button class="button ghost" type="submit">恢复默认</button>
</form>
</section>
@endforeach
</div>


<script>
const modelDetectionEndpoint=@json(route('settings.models.detect'));
const modelDetectionCsrf=document.querySelector('meta[name="csrf-token"]')?.content||'';
document.querySelectorAll('form[data-model-kind]').forEach(form=>{
  const kind=form.dataset.modelKind;
  const button=form.querySelector('.model-detect');
  const field=form.querySelector('input[name="model"]');
  const apiBase=form.querySelector('input[name="api_base"]');
  const apiKey=form.querySelector('input[name="api_key"]');
  const select=form.querySelector('.model-detected-list');
  const allLabel=form.querySelector('.model-show-all');
  const allToggle=allLabel.querySelector('input');
  const status=form.querySelector('.model-discovery-state');
  let detected=[],relevant=[];
  function renderOptions(){
    const source=allToggle.checked?detected:relevant;
    select.replaceChildren();
    const placeholder=document.createElement('option');
    placeholder.value='';
    placeholder.textContent='请选择检测到的模型（共 '+source.length+' 个）';
    select.append(placeholder);
    for(const id of source){
      const option=document.createElement('option');
      option.value=id;
      option.textContent=id;
      select.append(option);
    }
    select.value=source.includes(field.value)?field.value:'';
    select.hidden=false;
    select.disabled=false;
  }
  function resetResults(){
    detected=[];relevant=[];
    select.replaceChildren();
    select.hidden=true;select.disabled=true;
    allLabel.hidden=true;allToggle.checked=false;
  }
  apiBase.addEventListener('input',resetResults);
  apiKey.addEventListener('input',resetResults);
  select.addEventListener('change',()=>{
    if(select.value){
      field.value=select.value;
      status.textContent='已选择，尚未保存';
    }
  });
  allToggle.addEventListener('change',renderOptions);
  button.addEventListener('click',async()=>{
    const base=apiBase.value.trim();
    if(!base){
      status.textContent='请先填写 API Base URL。';return;
    }
    button.disabled=true;
    resetResults();
    status.textContent='检测中…';
    const probeKey=apiKey.value;
    try{
      const response=await fetch(modelDetectionEndpoint,{
        method:'POST',credentials:'same-origin',cache:'no-store',
        headers:{'X-CSRF-TOKEN':modelDetectionCsrf,'Content-Type':'application/json','Accept':'application/json'},
        body:JSON.stringify({kind,api_base:base,api_key:probeKey})
      });
      const data=await response.json();
      if(!response.ok)throw new Error(data.error||data.message||'检测失败 HTTP '+response.status);
      if(apiBase.value.trim()!==base||apiKey.value!==probeKey){
        status.textContent='检测期间配置已修改，请重新检测。';return;
      }
      detected=Array.isArray(data.all_models)?data.all_models:[];
      relevant=Array.isArray(data.models)?data.models:[];
      if(!relevant.length)throw new Error('接口没有返回可用模型名称，请手动填写');
      allLabel.hidden=detected.length<=relevant.length;
      renderOptions();
      let adapted='';
      if(data.generation_compatible!==false&&typeof data.api_base==='string'&&data.api_base!==base){
        apiBase.value=data.api_base;
        adapted='已自动适配 Base URL，保存配置后生效。';
      }
      status.textContent='检测成功：'+relevant.length+' 个优先候选、'+detected.length+' 个全部模型。'
        +adapted+(data.hint||'列表仅用于选取名称，不能证明模型具备当前接口能力。');
    }catch(error){
      resetResults();
      status.textContent='检测失败：'+(error?.message||String(error))+'。仍可手动填写模型名称。';
    }finally{
      button.disabled=false;
    }
  });
});

/* Only the selected version is visible and submitted. Keep other saved text intact. */
function syncPromptVersion(form){
  const mode=form.querySelector('select[name="mode"]')?.value;
  form.querySelectorAll('[data-prompt-version]').forEach(panel=>{
    const active=panel.dataset.promptVersion===mode;
    panel.hidden=!active;
    const editor=panel.querySelector('textarea');
    if(editor)editor.disabled=!active;
  });
}
document.querySelectorAll('form[data-inline-settings="prompt"]').forEach(form=>{
  form.querySelector('select[name="mode"]').addEventListener('change',()=>syncPromptVersion(form));
  syncPromptVersion(form);
});

/* Keep model configuration and all six prompt templates editable in place. */
document.addEventListener('submit',async event=>{
  const form=event.target;
  if(!(form instanceof HTMLFormElement)||!form.dataset.inlineSettings)return;
  event.preventDefault();
  const kind=form.dataset.inlineSettings;
  if(kind==='reset'&&!confirm('恢复此分类内置参考模板？自定义内容会保留，但切回参考版。'))return;
  const button=form.querySelector('button[type="submit"]');
  if(button)button.disabled=true;
  let feedback=form.nextElementSibling;
  if(!feedback||!feedback.classList.contains('inline-save-feedback')){
    feedback=document.createElement('p');
    feedback.className='inline-save-feedback';
    feedback.setAttribute('role','status');
    feedback.setAttribute('aria-live','polite');
    form.insertAdjacentElement('afterend',feedback);
  }
  feedback.textContent='正在保存…';
  feedback.classList.remove('is-error','is-success');
  try{
    const response=await fetch(form.action,{
      method:'POST',body:new FormData(form),
      credentials:'same-origin',redirect:'follow',cache:'no-store',
      headers:{'Accept':'application/json','X-Requested-With':'XMLHttpRequest'}
    });
    const type=(response.headers.get('content-type')||'').toLowerCase();
    if(response.redirected||!type.includes('json'))
      throw new Error('登录状态失效或接口没有返回 JSON（HTTP '+response.status+'）');
    const data=await response.json();
    if(!response.ok||data.ok===false){
      const detail=Object.values(data.errors||{}).flat().join('；');
      throw new Error(detail||data.message||'保存失败（HTTP '+response.status+'）');
    }
    if(kind==='model'){
      const field=form.querySelector('input[name="api_key"]');
      if(field&&field.value.trim()){
        field.value='';
        field.placeholder='已加密保存，留空保留';
      }
      if(data.source==='personal'){
        const panel=form.closest('.settings-panel');
        const row=panel?.querySelector('[data-model-source]');
        if(row){
          row.querySelector('[data-current-source]').textContent='个人模型';
          row.querySelector('[data-effective-model]').textContent=data.model||'未配置';
          const source=row.querySelector('input[name="source"]');
          if(source){source.value='group';row.querySelector('button[type="submit"]').textContent='使用分组模型';}
        }
        const wrapper=form.closest('.personal-model-editor');
        if(wrapper){wrapper.before(form,feedback);wrapper.remove();}
      }
    }else if(kind==='reset'){
      const panel=form.closest('.prompt-settings-panel');
      const editor=panel?.querySelector('form[data-inline-settings="prompt"]');
      const mode=editor?.querySelector('select[name="mode"]');
      const reference=editor?.querySelector('textarea[name="reference"]');
      if(mode)mode.value='reference';
      if(reference)reference.value=String(data.reference??'');
      if(editor)syncPromptVersion(editor);
    }
    feedback.textContent='✓ '+(data.message||'已保存');
    feedback.classList.add('is-success');
  }catch(err){
    feedback.textContent='✕ '+(err?.message||String(err));
    feedback.classList.add('is-error');
  }finally{if(button)button.disabled=false;}
});
</script>
@endsection
