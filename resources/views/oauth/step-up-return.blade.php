<!doctype html>
<html lang="{{ app()->getLocale() }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>{{ __('Confirm your sign-in') }}</title>
    </head>
    <body>
        <p>{{ __('Return to the original tab to finish confirmation.') }}</p>
        <script nonce="{{ Vite::cspNonce() }}">
            const channel = new BroadcastChannel(@js('mcp-oauth-step-up:' . $attempt));
            channel.postMessage(@js($isConfirmed));
            channel.close();
            window.close();
        </script>
    </body>
</html>
