@extends('layout')
@section('title','用户与分组')
@section('content')
<div class="headline"><h1>用户与分组</h1></div>
<section class="panel">
<div class="section-heading"><h2>注册设置</h2></div>
<form method="post" action="{{ route('accounts.registration') }}" class="button-row">@csrf
<label>公开注册<select name="open"><option value="0" @selected(!$registrationOpen)>关闭</option><option value="1" @selected($registrationOpen)>开启</option></select></label><button class="button outline">保存</button>
</form>
</section>
<section class="panel">
<div class="section-heading"><h2>分组</h2><form method="post" action="{{ route('accounts.groups.create') }}" class="button-row">@csrf<label class="sr-only" for="new-group-name">分组名称</label><input id="new-group-name" name="name" required maxlength="100" placeholder="分组名称"><button class="button primary">新建分组</button></form></div>
@if(session('invite_url'))
<div class="notice success" role="status"><label>邀请链接（7 天有效，单次使用）<input id="new-invite" readonly value="{{ session('invite_url') }}" onclick="this.select()"></label><button type="button" class="button outline" id="copy-invite">复制</button></div>
@endif
@forelse($groups as $group)
<details class="account-group">
<summary><strong>{{ $group->name }}</strong> · {{ $group->models['text']['has_key']?'文本已配置':'文本未配置' }} / {{ $group->models['image']['has_key']?'图片已配置':'图片未配置' }}</summary>
<div class="button-row">
<form method="post" action="{{ route('accounts.groups.rename',$group->id) }}" class="button-row">@csrf<label>分组名称<input name="name" value="{{ $group->name }}" maxlength="100" required></label><button class="button outline">保存</button></form>
<form method="post" action="{{ route('accounts.groups.invite',$group->id) }}">@csrf<button class="button outline">生成邀请链接</button></form>
</div>
<div class="model-settings-grid">
@foreach(['text'=>'文本模型','image'=>'图片模型'] as $kind=>$label)
<form class="form-stack panel" method="post" action="{{ route('accounts.groups.model',$group->id) }}">@csrf
<h3>{{ $label }}</h3>
<input type="hidden" name="kind" value="{{ $kind }}">
<label>API Base URL<input type="url" name="api_base" value="{{ $group->models[$kind]['base'] }}" placeholder="https://api.example.com/v1" required></label>
<label>API Key<input name="api_key" type="password" autocomplete="new-password" placeholder="{{ $group->models[$kind]['has_key']?'已保存，留空保留':'输入 API Key' }}"></label>
<label>模型名称<input name="model" value="{{ $group->models[$kind]['model'] }}" maxlength="191" required></label>
@if($kind==='image')<label>生成模式<select name="delivery"><option value="chatgpt2api_tasks" @selected($group->models[$kind]['delivery']==='chatgpt2api_tasks')>chatgpt2api 3.x · 异步</option><option value="openai_sync" @selected($group->models[$kind]['delivery']==='openai_sync')>OpenAI 兼容 · 同步</option></select></label>@endif
<button class="button primary">保存分组模型</button>
</form>
@endforeach
</div>
</details>
@empty<p class="empty">暂无分组</p>@endforelse
</section>
<section class="panel">
<div class="section-heading"><h2>用户</h2><span>{{ $accounts->total() }}</span></div>
@forelse($accounts as $account)
<form method="post" action="{{ route('accounts.save',$account->id) }}" class="account-user-row">@csrf
<strong>{{ $account->username }}</strong>
<label>分组<select name="group_id"><option value="">不分组</option>@foreach($groups as $group)<option value="{{ $group->id }}" @selected((int)$account->group_id===(int)$group->id)>{{ $group->name }}</option>@endforeach</select></label>
<label>状态<select name="enabled"><option value="1" @selected($account->enabled)>启用</option><option value="0" @selected(!$account->enabled)>停用</option></select></label>
<span class="muted small">{{ $account->text_source==='group'?'组内文本':'个人文本' }} / {{ $account->image_source==='group'?'组内图片':'个人图片' }}</span>
<button class="button outline">保存</button>
</form>
@empty<p class="empty">暂无用户</p>@endforelse
{{ $accounts->links() }}
</section>
<section class="panel"><details><summary>最近邀请</summary>
@forelse($invites as $invite)
<div class="account-user-row"><strong>{{ $invite->group_name }}</strong><span>{{ $invite->used_at?'已使用':($invite->revoked_at?'已撤销':(\Illuminate\Support\Carbon::parse($invite->expires_at)->isPast()?'已过期':'待使用')) }}</span><span class="muted small">{{ $invite->expires_at }}</span>
@if(!$invite->used_at&&!$invite->revoked_at&&\Illuminate\Support\Carbon::parse($invite->expires_at)->isFuture())
<form method="post" action="{{ route('accounts.invites.revoke',$invite->id) }}" onsubmit="return confirm('撤销此邀请链接？')">@csrf<button class="button outline">撤销</button></form>
@endif</div>
@empty<p class="empty">暂无邀请</p>@endforelse
</details></section>
<script>
document.getElementById('copy-invite')?.addEventListener('click',async event=>{
 const input=document.getElementById('new-invite');
 try{await navigator.clipboard.writeText(input.value);event.currentTarget.textContent='已复制';}
 catch(e){input.select();}
});
</script>
@endsection
