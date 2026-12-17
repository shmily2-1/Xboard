<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>{{ $title }}</title>
  <script>
    window.settings = {
      base_url: "/",
      title: "{{ $title }}",
      version: "{{ $version }}",
      logo: "{{ $logo }}",
      secure_path: "{{ $secure_path }}",
    };
  </script>
  @if(\Illuminate\Support\Facades\Route::has('cf_node_manager.page'))
    <script>
      (() => {
        const page = {{ \Illuminate\Support\Js::from(route('cf_node_manager.page', [], false)) }};
        const matches = hash => /^#\/plugins\/cf_node_manager\/manager\/?(?:\?.*)?$/.test(hash);
        const redirect = () => { if (matches(location.hash)) location.replace(page); };
        // Intercept only this menu link before the SPA handles pushState.
        document.addEventListener('click', e => {
          const link = e.target.closest?.('a[href]');
          if (!link || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey ||
              link.origin !== location.origin || link.pathname !== location.pathname || !matches(link.hash)) return;
          e.preventDefault();
          e.stopPropagation();
          location.assign(page);
        }, true);
        window.addEventListener('hashchange', redirect);
        redirect();
      })();
    </script>
  @endif
  @php
    $manifestPath = public_path('assets/admin/manifest.json');
    $manifest = file_exists($manifestPath) ? json_decode(file_get_contents($manifestPath), true) : null;
    $entry = is_array($manifest) ? ($manifest['index.html'] ?? null) : null;
    $assetVersion = @filemtime($manifestPath) ?: time();
    $scripts = [];
    $styles = [];
    $locales = [];

    if (is_array($entry)) {
      $visited = [];
      $collectAssets = function ($chunkName) use (&$collectAssets, &$manifest, &$visited, &$scripts, &$styles) {
        if (isset($visited[$chunkName]) || !isset($manifest[$chunkName]) || !is_array($manifest[$chunkName])) {
          return;
        }

        $visited[$chunkName] = true;
        $chunk = $manifest[$chunkName];

        if (!empty($chunk['css']) && is_array($chunk['css'])) {
          foreach ($chunk['css'] as $cssFile) {
            $styles[$cssFile] = $cssFile;
          }
        }

        if (!empty($chunk['imports']) && is_array($chunk['imports'])) {
          foreach ($chunk['imports'] as $import) {
            $collectAssets($import);
          }
        }

        if (!empty($chunk['isEntry']) && !empty($chunk['file'])) {
          $scripts[$chunk['file']] = $chunk['file'];
        }
      };

      $collectAssets('index.html');
    }

    foreach (glob(public_path('assets/admin/locales/*.js')) ?: [] as $localeFile) {
      $locales[] = 'locales/' . basename($localeFile);
    }
    sort($locales);
  @endphp

  @if($entry && count($scripts) > 0)
    @foreach($styles as $css)
      <link rel="stylesheet" crossorigin href="/assets/admin/{{ $css }}?v={{ $assetVersion }}" />
    @endforeach
    @foreach($locales as $locale)
      <script src="/assets/admin/{{ $locale }}?v={{ $assetVersion }}"></script>
    @endforeach
    @foreach($scripts as $js)
      <script type="module" crossorigin src="/assets/admin/{{ $js }}?v={{ $assetVersion }}"></script>
    @endforeach
  @else
    {{-- Fallback: hardcoded paths for backward compatibility --}}
    <script type="module" crossorigin src="/assets/admin/assets/index.js?v={{ $assetVersion }}"></script>
    <link rel="stylesheet" crossorigin href="/assets/admin/assets/index.css?v={{ $assetVersion }}" />
    <link rel="stylesheet" crossorigin href="/assets/admin/assets/vendor.css?v={{ $assetVersion }}">
    <script src="/assets/admin/locales/en-US.js?v={{ $assetVersion }}"></script>
    <script src="/assets/admin/locales/zh-CN.js?v={{ $assetVersion }}"></script>
    <script src="/assets/admin/locales/ko-KR.js?v={{ $assetVersion }}"></script>
  @endif
</head>

<body>
  <div id="root"></div>
</body>

</html>
