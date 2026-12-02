<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>{{ $title }}</title>
  <script nonce="{{ $nonce }}">
    window.settings = {
      base_url: "/",
      title: {{ Illuminate\Support\Js::from($title) }},
      version: {{ Illuminate\Support\Js::from($version) }},
      logo: {{ Illuminate\Support\Js::from($logo) }},
      secure_path: {{ Illuminate\Support\Js::from($secure_path) }},
    };
  </script>
  <script src="/assets/vasmax-legacy.js" defer></script>
  @foreach($assets['styles'] as $css)
    <link rel="stylesheet" href="/assets/admin/{{ $css }}">
  @endforeach
  @foreach($assets['locales'] as $locale)
    <script src="/assets/admin/{{ $locale }}"></script>
  @endforeach
  <script type="module" src="/assets/admin/{{ $assets['entry'] }}"></script>
  @foreach($assets['extensions'] as $extension)
    <script defer src="/assets/admin/{{ $extension }}"></script>
  @endforeach
  <link rel="stylesheet" href="/assets/vasmax-legacy.css">
</head>

<body>
  <div id="root"></div>
  <a class="vasmax-legacy-entry" href="{{ route('vasmax.admin', absolute: false) }}">VasmaX 管理中心</a>
</body>
</html>
