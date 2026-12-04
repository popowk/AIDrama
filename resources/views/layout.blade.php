<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>@yield('title','AIDrama') · AIDrama</title>
@include('theme-head')
<link rel="stylesheet" href="{{ asset('app.css') }}?v={{ rawurlencode(trim((string) @file_get_contents(base_path('VERSION')))) }}">
</head>
<body>
<header class="header"><a href="{{ route('home') }}" class="brand"><span class="brand-icon">▣</span><span>AIDrama</span></a>
<nav class="nav" aria-label="主导航">
    <a href="{{ route('home') }}" @if(request()->routeIs('home','project.show')) aria-current="page" @endif>项目</a>
    <a href="{{ route('settings') }}" @if(request()->routeIs('settings')) aria-current="page" @endif>设置</a>
    @if(\App\Services\AccountContext::admin())
        <a href="{{ route('accounts.index') }}" @if(request()->routeIs('accounts.index')) aria-current="page" @endif>用户与分组</a>
        <a href="{{ route('updates.index') }}" @if(request()->routeIs('updates.index')) aria-current="page" @endif>更新</a>
    @endif
    @include('theme-control')
    <form method="post" action="{{ route('logout') }}">
        @csrf
        <button class="link-button">退出{{ \App\Services\AccountContext::account()?' · '.\App\Services\AccountContext::account()->username:'' }}</button>
    </form>
</nav></header>
<main class="shell" id="main-content">
@if(session('ok')) <div class="notice success" role="status">{{ session('ok') }}</div> @endif
@if($errors->any()) <div class="notice danger" role="alert">@foreach($errors->all() as $error)<div>{{ $error }}</div>@endforeach</div> @endif
@yield('content')
</main>
<footer class="footer">v{{ trim(str_replace('v','',@file_get_contents(base_path('VERSION'))?:'0.1.0')) }}</footer>
</body></html>
