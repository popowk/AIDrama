@extends('layout')
@section('title','分组 · 管理')
@section('content')
@include('admin-nav',['section'=>'groups'])
@if(session('invite_url'))
<div class="notice success admin-secret" role="status">
    <label>邀请链接（7 天有效，单次使用）<input id="new-invite" readonly value="{{ session('invite_url') }}" onclick="this.select()"></label>
    <button type="button" class="button outline" data-copy-input="new-invite">复制</button>
</div>
@endif
<section class="panel admin-panel">
    <div class="section-heading">
        <h2>分组 <small class="muted">{{ $groups->count() }}</small></h2>
        <form method="post" action="{{ route('accounts.groups.create') }}" class="admin-create-group">
            @csrf
            <input name="name" required maxlength="100" placeholder="分组名称" aria-label="新分组名称">
            <button class="button primary">新建分组</button>
        </form>
    </div>
    @forelse($groups as $group)
        <details class="admin-group" @if($selected===(int)$group->id) open @endif>
            <summary class="admin-group-summary">
                <div><strong>{{ $group->name }}</strong><small class="muted">{{ $group->members }} 位成员</small></div>
                <div class="admin-group-model"><small class="muted">文本模型</small><span>{{ $group->models['text']['has_key']?$group->models['text']['model']:'未配置' }}</span></div>
                <div class="admin-group-model"><small class="muted">图片模型</small><span>{{ $group->models['image']['has_key']?$group->models['image']['model']:'未配置' }}</span></div>
                <div><small class="muted">今日额度（文本 / 图片）</small><span>{{ $group->usage['text']??0 }}/{{ $group->text_daily_limit }} · {{ $group->usage['image']??0 }}/{{ $group->image_daily_limit }}</span></div>
                <span class="admin-edit-label">管理</span>
            </summary>
            <div class="admin-edit-area">
                <div class="admin-group-actions">
                    <a class="button outline" href="{{ route('admin.index',['group'=>$group->id]) }}">查看成员</a>
                    <form method="post" action="{{ route('accounts.groups.invite',$group->id) }}">
                        @csrf
                        <button class="button primary">生成邀请链接</button>
                    </form>
                </div>
                <form method="post" action="{{ route('accounts.groups.limits',$group->id) }}" class="form-stack admin-group-config">
                    @csrf
                    <h3>基本设置</h3>
                    <label>分组名称<input name="name" value="{{ $group->name }}" maxlength="100" required></label>
                    <div class="quota-grid">
                        @foreach(['text_daily_limit'=>'分组文本','image_daily_limit'=>'分组图片','member_text_daily_limit'=>'每人文本','member_image_daily_limit'=>'每人图片'] as $field=>$label)
                            <label>{{ $label }}<input type="number" name="{{ $field }}" value="{{ $group->$field }}" min="0" max="100000" required></label>
                        @endforeach
                    </div>
                    <div class="button-row"><button class="button outline">保存设置</button><small class="muted">每日额度，0 为停止新调用</small></div>
                </form>
                <div class="admin-model-grid">
                    @foreach(['text'=>'文本模型','image'=>'图片模型'] as $kind=>$label)
                        <form class="form-stack admin-model-card" method="post" action="{{ route('accounts.groups.model',$group->id) }}">
                            @csrf
                            <h3>{{ $label }}</h3>
                            <input type="hidden" name="kind" value="{{ $kind }}">
                            <label>API Base URL<input type="url" name="api_base" value="{{ $group->models[$kind]['base'] }}" placeholder="https://api.example.com/v1" required></label>
                            <label>API Key<input name="api_key" type="password" autocomplete="new-password" placeholder="{{ $group->models[$kind]['has_key']?'已保存，留空保留':'输入 API Key' }}"></label>
                            <label>模型名称<input name="model" value="{{ $group->models[$kind]['model'] }}" maxlength="191" required></label>
                            @if($kind==='image')
                                <label>生成模式<select name="delivery">
                                    <option value="chatgpt2api_tasks" @selected($group->models[$kind]['delivery']==='chatgpt2api_tasks')>chatgpt2api 3.x · 异步</option>
                                    <option value="openai_sync" @selected($group->models[$kind]['delivery']==='openai_sync')>OpenAI 兼容 · 同步</option>
                                </select></label>
                            @endif
                            <button class="button outline admin-model-save">保存{{ $label }}</button>
                        </form>
                    @endforeach
                </div>
            </div>
        </details>
    @empty
        <p class="empty">暂无分组</p>
    @endforelse
</section>
<section class="panel admin-panel">
    <details class="admin-invites">
        <summary><strong>最近邀请</strong> <small class="muted">{{ $invites->count() }}</small></summary>
        @forelse($invites as $invite)
            @php($expired=\Illuminate\Support\Carbon::parse($invite->expires_at)->isPast())
            <div class="admin-invite-row">
                <strong>{{ $invite->group_name }}</strong>
                <span>{{ $invite->used_at?'已使用':($invite->revoked_at?'已撤销':($expired?'已过期':'待使用')) }}</span>
                <small class="muted">{{ $invite->expires_at }}</small>
                @if(!$invite->used_at&&!$invite->revoked_at&&!$expired)
                    <form method="post" action="{{ route('accounts.invites.revoke',$invite->id) }}" onsubmit="return confirm('撤销此邀请链接？')">
                        @csrf
                        <button class="button outline">撤销</button>
                    </form>
                @endif
            </div>
        @empty
            <p class="empty">暂无邀请</p>
        @endforelse
    </details>
</section>
@include('admin-copy')
<script>
document.querySelectorAll('.admin-group').forEach(detail=>detail.addEventListener('toggle',()=>{
    if(!detail.open)return;
    // A validation redirect preserves the selected group in its URL.
    const memberLink=detail.querySelector('a[href]');
    if(!memberLink)return;
    const id=new URL(memberLink.href).searchParams.get('group');
    if(!id)return;
    const url=new URL(location.href);url.searchParams.set('group',id);
    history.replaceState(null,'',url);
}));
</script>
@endsection
