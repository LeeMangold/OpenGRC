<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">

    <title>Sign in to the vendor portal</title>

    <style>
        :root { color-scheme: light dark; }
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; background: #f9fafb; color: #111827; font-family: ui-sans-serif, system-ui, sans-serif; line-height: 1.5; }
        main { box-sizing: border-box; width: 100%; max-width: 28rem; margin: 1rem; padding: 2rem; border: 1px solid #e5e7eb; border-radius: .75rem; background: #fff; text-align: center; }
        h1 { margin: 0 0 .75rem; font-size: 1.5rem; }
        p { margin: 0 0 1.25rem; }
        a { color: #0f766e; }
        button { width: 100%; padding: .625rem 1rem; border: 0; border-radius: .5rem; background: #0f766e; color: #fff; font: inherit; font-weight: 600; cursor: pointer; }
        @media (prefers-color-scheme: dark) {
            body { background: #030712; color: #f9fafb; }
            main { border-color: #374151; background: #111827; }
            a { color: #2dd4bf; }
        }
    </style>
</head>
<body>
<main>
    @if ($expired)
        <h1>This link does not work</h1>
        <p>This link has expired or was already used.</p>
        <p>
            If you have a password, <a href="{{ route('filament.vendor.auth.login') }}">sign in to the vendor portal</a>.
            Otherwise, ask your contact to send you a new link.
        </p>
    @else
        <h1>Sign in to the vendor portal</h1>
        <p>This link works once. Select the button to continue.</p>
        {{-- No action: the form posts to this page's own signed URL. A second click would find the link already used. --}}
        <form method="post" onsubmit="this.querySelector('button').disabled = true">
            @csrf
            <button type="submit">Sign in</button>
        </form>
    @endif
</main>
</body>
</html>
