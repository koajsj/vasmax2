<!doctype html>
<html lang="zh-CN">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    <script nonce="{{ $nonce }}">
        window.VASMAX_ADMIN_PATH = {{ Illuminate\Support\Js::from($adminPath) }};
        window.VASMAX_LEGACY_ADMIN = {{ Illuminate\Support\Js::from($legacyAdmin) }};
    </script>
    @vite($entry)
</head>
<body>
    <div id="root"><div id="app"></div></div>
    <noscript>请启用 JavaScript，然后重新打开此页面。</noscript>
</body>
</html>
