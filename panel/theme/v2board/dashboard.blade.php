<!DOCTYPE html>
<html>

<head>
    <link rel="stylesheet" href="/theme/{{$theme}}/assets/components.chunk.css?v={{$version}}">
    <link rel="stylesheet" href="/theme/{{$theme}}/assets/umi.css?v={{$version}}">
    @if (file_exists(public_path("/theme/{$theme}/assets/custom.css")))
        <link rel="stylesheet" href="/theme/{{$theme}}/assets/custom.css?v={{$version}}">
    @endif
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1,minimum-scale=1,user-scalable=no">
    @php ($colors = [
        'darkblue' => '#3b5998',
        'black' => '#343a40',
        'default' => '#0665d0',
        'green' => '#319795'
    ])
    <meta name="theme-color" content="{{ $colors[$theme_config['theme_color'] ?? 'default'] ?? $colors['default'] }}">

    <title>{{$title}}</title>
    <!-- <link rel="stylesheet" href="https://fonts.googleapis.com/css?family=Nunito+Sans:300,400,400i,600,700"> -->
    <script>window.routerBase = "/";</script>
    <script>
        window.settings = {
            title: {{ \Illuminate\Support\Js::from($title) }},
            assets_path: '/theme/{{$theme}}/assets',
            theme: {
                sidebar: {{ \Illuminate\Support\Js::from($theme_config['theme_sidebar'] ?? 'light') }},
                header: {{ \Illuminate\Support\Js::from($theme_config['theme_header'] ?? 'dark') }},
                color: {{ \Illuminate\Support\Js::from($theme_config['theme_color'] ?? 'default') }},
            },
            version: {{ \Illuminate\Support\Js::from($version) }},
            background_url: {{ \Illuminate\Support\Js::from($theme_config['background_url'] ?? '') }},
            description: {{ \Illuminate\Support\Js::from($description) }},
            i18n: [
                'zh-CN',
                'en-US',
                'ja-JP',
                'vi-VN',
                'ko-KR',
                'zh-TW',
                'fa-IR'
            ],
            logo: {{ \Illuminate\Support\Js::from($logo) }}
        }
    </script>
    <script src="/theme/{{$theme}}/assets/i18n/zh-CN.js?v={{$version}}"></script>
    <script src="/theme/{{$theme}}/assets/i18n/zh-TW.js?v={{$version}}"></script>
    <script src="/theme/{{$theme}}/assets/i18n/en-US.js?v={{$version}}"></script>
    <script src="/theme/{{$theme}}/assets/i18n/ja-JP.js?v={{$version}}"></script>
    <script src="/theme/{{$theme}}/assets/i18n/vi-VN.js?v={{$version}}"></script>
    <script src="/theme/{{$theme}}/assets/i18n/ko-KR.js?v={{$version}}"></script>
    <script src="/theme/{{$theme}}/assets/i18n/fa-IR.js?v={{$version}}"></script>
<script src="/assets/vasmax-legacy.js"></script>
  </head>

<body>
<div id="root"></div>
<script src="/theme/{{$theme}}/assets/vendors.async.js?v={{$version}}"></script>
<script src="/theme/{{$theme}}/assets/components.async.js?v={{$version}}"></script>
<script src="/theme/{{$theme}}/assets/umi.js?v={{$version}}"></script>
@if (file_exists(public_path("/theme/{$theme}/assets/custom.js")))
    <script src="/theme/{{$theme}}/assets/custom.js?v={{$version}}"></script>
@endif
  <a class="vasmax-legacy-entry" href="{{ route('vasmax.account', absolute: false) }}">个人中心 · 订阅与设备</a>
  <link rel="stylesheet" href="/assets/vasmax-legacy.css">
</body>

</html>
