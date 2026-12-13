{{--
    Mise en page commune des e-mails du Manoir.

    Le logo est joint au message (image integree, « cid ») plutot que charge
    depuis une URL : il s'affiche meme hors ligne, en local, et sans que la
    messagerie bloque les images distantes.
--}}
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="light">
    <title>@yield('title')</title>
</head>
<body style="margin:0;padding:0;background:#f4f1ec;font-family:Arial,Helvetica,sans-serif;color:#2c2416;">
    @hasSection('preheader')
        <div style="display:none;max-height:0;overflow:hidden;opacity:0;">@yield('preheader')</div>
    @endif
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f4f1ec;padding:32px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:560px;background:#ffffff;border:1px solid #e6ddd1;border-radius:8px;">
                    <tr>
                        <td style="padding:24px 36px;border-bottom:1px solid #eee6db;">
                            <table role="presentation" cellspacing="0" cellpadding="0">
                                <tr>
                                    @isset($message)
                                        <td style="padding-right:14px;vertical-align:middle;">
                                            <img src="{{ $message->embed(resource_path('images/logo.jpg')) }}" width="44" height="43" alt="Le Manoir" style="display:block;width:44px;height:auto;border-radius:50%;">
                                        </td>
                                    @endisset
                                    <td style="vertical-align:middle;">
                                        <p style="margin:0;font-family:Georgia,'Times New Roman',serif;font-size:19px;color:#3d2817;">{{ config('manoir.name') }}</p>
                                        <p style="margin:2px 0 0;font-size:12px;color:#8a7b6d;">{{ config('manoir.activity') }} à Cotonou</p>
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:32px 36px 30px;">
                            @yield('content')
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:20px 36px 24px;background:#faf8f4;border-top:1px solid #eee6db;border-radius:0 0 8px 8px;font-size:12px;line-height:1.7;color:#8a7b6d;">
                            <strong style="color:#5f5246;">{{ config('manoir.name') }}</strong><br>
                            {{ config('manoir.address') }}<br>
                            @if (config('manoir.phones'))
                                Tél. {{ implode(' / ', config('manoir.phones')) }}<br>
                            @endif
                            <span style="color:#a89a8c;">Message envoyé automatiquement, merci de ne pas y répondre.</span>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
