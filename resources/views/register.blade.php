<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>注册 · AIDrama</title>@include('theme-head')<link rel="stylesheet" href="{{ asset('app.css') }}?v={{ rawurlencode(trim((string) @file_get_contents(base_path('VERSION')))) }}"></head><body class="login-body">
<main class="login-card">
<div class="login-theme">@include('theme-control')</div>
<h1>注册账号</h1>
@if($group)<p class="muted">分组：{{ $group->name }}</p>@endif
@if($errors->any())<div class="notice danger" role="alert">{{ $errors->first() }}</div>@endif
<form method="post" action="{{ route('register.submit') }}">@csrf
<input type="hidden" name="invite" value="{{ $token }}">
<label>账号<input name="username" value="{{ old('username') }}" required autocomplete="username" pattern="[A-Za-z0-9][A-Za-z0-9_.-]{2,63}" minlength="3" maxlength="64"></label>
<label>密码<input name="password" type="password" required autocomplete="new-password" minlength="10" maxlength="128"></label>
<label>确认密码<input name="password_confirmation" type="password" required autocomplete="new-password" minlength="10" maxlength="128"></label>
<button class="button primary wide" type="submit">注册</button>
</form><a class="button outline wide" href="{{ route('login') }}">返回登录</a>
</main></body></html>
