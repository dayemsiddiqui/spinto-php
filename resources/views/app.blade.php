<!doctype html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Spinto</title>
    <link rel="icon" href="data:,">
    <script nonce="{{ $nonce }}">
        try {
            const appearance = localStorage.getItem('spinto.appearance')
            document.documentElement.classList.toggle('dark', appearance === 'dark' ||
                (appearance !== 'light' && matchMedia('(prefers-color-scheme: dark)').matches))
        } catch {}
    </script>
    <link rel="stylesheet" href="{{ route('spinto.asset', 'app.css') }}">
    <script type="module" nonce="{{ $nonce }}" src="{{ route('spinto.asset', 'app.js') }}"></script>
</head>
<body class="h-full antialiased">
    <script data-page="app" type="application/json">{!! Illuminate\Support\Js::encode($page) !!}</script>
    <div id="app" data-base="{{ $page['props']['spinto']['path'] }}"
         data-runtime="{{ config('spinto.runtime') }}" data-demo="{{ config('spinto.demo') ? 'true' : 'false' }}"></div>
</body>
</html>
