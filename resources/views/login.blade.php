<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>登录 · AIDrama</title>@include('theme-head')<link rel="stylesheet" href="{{ asset('app.css') }}?v={{ rawurlencode(trim((string) @file_get_contents(base_path('VERSION')))) }}"></head><body class="login-body">
<main class="login-card">
<div class="login-theme">@include('theme-control')</div>
<div class="mark">▣</div><h1>AIDrama</h1>
@if($errors->any())<div class="notice danger" role="alert">{{ $errors->first() }}</div>@endif
@if(!$configured)<div class="notice danger" role="alert">管理员密码尚未设置。首次安装请使用宝塔网页安装向导；不要直接公开未初始化的程序。</div>@endif
<form method="post" action="{{ route('login.submit') }}">@csrf<label>管理员密码<input type="password" name="password" required autocomplete="current-password" placeholder="输入管理员密码"></label><button type="submit" class="button primary wide">登录</button></form>

</main>
</body></html>
