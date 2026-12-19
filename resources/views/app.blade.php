<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="icon" type="image/svg+xml" href="/app/favicon.svg?v={{ @filemtime(public_path('app/favicon.svg')) }}"><script src="/app/favicon.js?v={{ @filemtime(public_path('app/favicon.js')) }}" defer></script><link rel="manifest" href="/manifest.webmanifest"><meta name="theme-color" content="#125e52"><link rel="apple-touch-icon" href="/app/icons/icon-192.png"><meta name="apple-mobile-web-app-capable" content="yes"><meta name="mobile-web-app-capable" content="yes">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>{{ config('app.name') }}</title>
<link rel="preload" as="script" href="/app/app.js?v={{ filemtime(public_path('app/app.js')) }}">
<link rel="stylesheet" href="/app/design.css?v={{ filemtime(public_path('app/design.css')) }}">
<link rel="stylesheet" href="/app/app.css?v={{ filemtime(public_path('app/app.css')) }}">
</head>
<body>
@if (\App\Services\Sandbox::site())
<div id="practiceBar" style="position:fixed;left:0;right:0;bottom:0;z-index:9999;background:#b45309;color:#fff;font:600 14px/1.3 system-ui,sans-serif;padding:7px 14px;text-align:center">PRACTICE COPY – real names and figures{{ \App\Services\Sandbox::copiedAt() ? ', copied ' . \App\Services\Sandbox::copiedAt() : '' }}. Nothing here counts, nothing leaves the tool (no e-mail, WhatsApp, marketplace or bank). Try anything. <a href="#/practice-data" style="color:#fff;text-decoration:underline;margin-left:10px">Put real files in</a> · <a href="#/accounts-register" style="color:#fff;text-decoration:underline;margin-left:10px">Accounts register</a> · <a href="#/sku-centre" style="color:#fff;text-decoration:underline;margin-left:10px">SKU centre</a></div>
<style>body{padding-bottom:36px}</style>
@endif
<header id="top"></header>
<nav id="side"></nav>
<main id="main"><div class="boot-wait"><div class="boot-dot"></div><b>Opening MoreOrderz…</b><small>After an update the first opening takes a few seconds – then it comes from memory.</small></div></main>
<div id="loader" role="status" aria-label="Loading"><div class="mo-dots" aria-hidden="true"><i style="--i:0"></i><i style="--i:1"></i><i style="--i:2"></i><i style="--i:3"></i><i style="--i:4"></i><i style="--i:5"></i><i style="--i:6"></i><i style="--i:7"></i><i style="--i:8"></i><i style="--i:9"></i></div></div>
<div id="toasts"></div>
<form id="logoutForm" method="post" action="/logout" hidden>@csrf</form>
<script src="/app/icons.js?v={{ filemtime(public_path('app/icons.js')) }}"></script>
<script>window.MO_V = '{{ \App\Http\Middleware\SlowLog::appV() }}';</script>
<script src="/app/pwkit.js?v={{ filemtime(public_path('app/pwkit.js')) }}"></script>
<script src="/app/app.js?v={{ filemtime(public_path('app/app.js')) }}"></script>
<script>if ('serviceWorker' in navigator) navigator.serviceWorker.register('/sw.js').catch(() => {});</script>
</body>
</html>
