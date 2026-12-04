@extends('layout')
@section('title','用户 · 管理')
@section('content')
@include('admin-nav',['section'=>'users'])
@if(session('temporary_password'))
<div class="notice success admin-secret" role="status">
    <label>{{ session('temporary_password.username') }} 的临时密码（24 小时有效，仅此次显示）<input id="temporary-password" readonly value="{{ session('temporary_password.password') }}" onclick="this.select()"></label>
    <button type="button" class="button outline" data-copy-input="temporary-password">复制</button>
</div>
@endif
<section class="panel admin-panel">
    <div class="section-heading">
        <h2>用户 <small class="muted">{{ $accounts->total() }}</small></h2>
        <form method="post" action="{{ route('accounts.registration') }}" class="admin-registration">
            @csrf
            <input type="hidden" name="open" value="{{ $registrationOpen?'0':'1' }}">
            <button type="submit" class="button outline" aria-label="{{ $registrationOpen?'关闭公开注册':'开启公开注册' }}">公开注册：{{ $registrationOpen?'开启':'关闭' }}</button>
        </form>
    </div>
    <form method="get" action="{{ route('admin.index') }}" class="admin-filters">
        <input type="search" name="q" value="{{ $search }}" placeholder="搜索账号" aria-label="搜索账号" maxlength="64">
        <select name="group" aria-label="分组筛选">
            <option value="">全部分组</option><option value="none" @selected($filter==='none')>未分组</option>
            @foreach($groups as $group)
                <option value="{{ $group->id }}" @selected($filter===(string)$group->id)>{{ $group->name }}</option>
            @endforeach
        </select>
        <select name="status" aria-label="状态筛选">
            <option value="">全部状态</option><option value="enabled" @selected($status==='enabled')>启用</option><option value="disabled" @selected($status==='disabled')>停用</option>
        </select>
        <button class="button outline" type="submit">筛选</button>
        @if($search!==''||$filter!==''||$status!=='')<a href="{{ route('admin.index') }}" class="button outline">清除</a>@endif
    </form>
    @if($accounts->isNotEmpty())
        <div class="admin-user-grid admin-table-head" aria-hidden="true">
            <span>账号</span><span>分组</span><span>状态</span><span>今日调用（文本 / 图片）</span><span>操作</span>
        </div>
    @endif
    @forelse($accounts as $account)
        <details class="admin-user">
            <summary class="admin-user-grid">
                <strong>{{ $account->username }}</strong>
                <span>{{ $account->group_name??'未分组' }}</span>
                <span class="{{ $account->enabled?'admin-enabled':'muted' }}">{{ $account->enabled?'启用':'停用' }}</span>
                <span class="admin-usage">
                    <span>分组 {{ $account->usage['text']['group'] }} / {{ $account->usage['image']['group'] }}</span>
                    <small class="muted">个人 {{ $account->usage['text']['personal'] }} / {{ $account->usage['image']['personal'] }}</small>
                </span>
                <span class="admin-edit-label">管理</span>
            </summary>
            <div class="admin-edit-area">
                <form method="post" action="{{ route('accounts.save',$account->id) }}" class="admin-user-form">
                    @csrf
                    <label>分组<select name="group_id"><option value="">未分组</option>
                        @foreach($groups as $group)<option value="{{ $group->id }}" @selected((int)$account->group_id===(int)$group->id)>{{ $group->name }}</option>@endforeach
                    </select></label>
                    <label>状态<select name="enabled"><option value="1" @selected($account->enabled)>启用</option><option value="0" @selected(!$account->enabled)>停用</option></select></label>
                    <button class="button primary" type="submit">保存</button>
                </form>
                <div class="admin-user-meta">
                    <span class="muted small">文本：{{ $account->text_source==='group'?'分组':'个人' }} · 图片：{{ $account->image_source==='group'?'分组':'个人' }}</span>
                    <form method="post" action="{{ route('accounts.password.reset',$account->id) }}" onsubmit="return confirm('重置此账号密码并使其全部原会话失效？')">
                        @csrf
                        <button class="button outline">重置密码</button>
                    </form>
                </div>
            </div>
        </details>
    @empty
        <p class="empty">{{ $search!==''||$filter!==''||$status!==''?'没有匹配的用户':'暂无用户' }}</p>
    @endforelse
    {{ $accounts->links() }}
</section>
@include('admin-copy')
@endsection
