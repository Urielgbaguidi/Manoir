<!doctype html>
<html>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        <title>{{ $data['title'] ?? (config('app.name') . ' - ' . __('Swagger')) }}</title>

        <link @cspNonce rel="stylesheet" href="https://unpkg.com/swagger-ui-dist@latest/swagger-ui.css">

        <style @cspNonce>
            html {
                box-sizing: border-box;
            }

            *, *:before, *:after {
                box-sizing: inherit;
            }

            body {
                margin: 0;
                background: #fafafa;
            }
        </style>

        @if (! empty($data['stylesheet']))
            <style @cspNonce>{{ file_get_contents($data['stylesheet']) }}</style>
        @endif
    </head>
    <body>
        <div id="swagger-ui"></div>

        <script @cspNonce src="https://unpkg.com/swagger-ui-dist@latest/swagger-ui-bundle.js"></script>
        <script @cspNonce src="https://unpkg.com/swagger-ui-dist@latest/swagger-ui-standalone-preset.js"></script>

        <script @cspNonce>
            window.onload = function () {
                window.ui = SwaggerUIBundle({
                    urls: [
                        @foreach ($data['versions'] as $version => $path)
                            {
                                url: '{{ url("{$data['path']}/{$version}") }}',
                                name: '{{ $version }}',
                            },
                        @endforeach
                    ],
                    "urls.primaryName": "{{ $data['default'] }}",
                    dom_id: '#swagger-ui',
                    deepLinking: true,
                    presets: [
                        SwaggerUIBundle.presets.apis,
                        SwaggerUIStandalonePreset
                    ],
                    layout: 'StandaloneLayout',
                    @if (!is_null($data["validator_url"]))
                        validatorUrl: '{{ $data["validator_url"] }}',
                    @endif
                    oauth2RedirectUrl: '{{ url("{$data['path']}/oauth2-redirect") }}',
                });

                ui.initOAuth({
                    clientId: '{{ $data['oauth']['client_id'] }}',
                    clientSecret: '{{ $data['oauth']['client_secret'] }}',
                });
            };
        </script>
    </body>
</html>
