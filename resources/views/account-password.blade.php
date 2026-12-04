@extends('layout')
@section('title','修改密码')
@section('content')
<section class="panel" style="max-width:480px;margin:0 auto">
<h1>修改密码</h1>
@if($account->must_change_password)<p role="status" class="notice">首次使用临时密码登录，请设置新密码。</p>@endif
<form method="post" action="{{ route('account.password.save') }}" class="form-stack">@csrf
<label>当前密码<input type="password" name="current_password" autocomplete="current-password" required></label>
<label>新密码<input type="password" name="password" autocomplete="new-password" required minlength="10" maxlength="128"></label>
<label>确认新密码<input type="password" name="password_confirmation" autocomplete="new-password" required minlength="10" maxlength="128"></label>
<button class="button primary wide" type="submit">保存密码</button>
</form>
</section>
@endsection
