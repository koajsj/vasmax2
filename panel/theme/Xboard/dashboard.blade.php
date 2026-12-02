<!doctype html>
<html lang="zh-CN">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1,minimum-scale=1,user-scalable=no" />
  <title>{{$title}}</title>
  <script src="/assets/vasmax-legacy.js"></script>
  <script type="module" crossorigin src="/theme/{{$theme}}/assets/umi.js"></script>
</head>

<body>

  <script>
    window.routerBase = "/";
    window.settings = {
      title: {{ \Illuminate\Support\Js::from($title) }},
      assets_path: '/theme/{{$theme}}/assets',
      theme: {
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
  <div id="app"></div>
  <script defer src="/assets/admin/assets/xboard-plus-plugins.js?v={{ time() }}"></script>
    <a class="vasmax-legacy-entry" href="{{ route('vasmax.account', absolute: false) }}">个人中心 · 订阅与设备</a>
  <link rel="stylesheet" href="/assets/vasmax-legacy.css">
</body>

</html>