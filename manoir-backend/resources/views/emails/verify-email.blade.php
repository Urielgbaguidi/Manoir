@extends('emails.layout')

@section('title', 'Confirmez votre adresse e-mail')

@section('preheader', 'Plus qu'une étape pour activer votre compte Le Manoir.')

@section('content')
    <h1 style="margin:0 0 18px;font-family:Georgia,'Times New Roman',serif;font-size:22px;font-weight:normal;line-height:1.3;color:#2c2416;">Confirmez votre adresse e-mail</h1>

    <p style="margin:0 0 14px;font-size:15px;line-height:1.65;color:#3a3128;">Bonjour {{ $name }},</p>

    <p style="margin:0 0 14px;font-size:15px;line-height:1.65;color:#3a3128;">
        Merci d'avoir créé votre compte. Pour l'activer, ouvrez ce lien et saisissez le mot de passe choisi
        à l'inscription. Il est valable {{ $minutes }} minutes et ne fonctionne qu'une fois.
    </p>

    <table role="presentation" cellspacing="0" cellpadding="0" style="margin:26px 0 8px;">
        <tr>
            <td style="border-radius:6px;background:#8b5a2b;">
                <a href="{{ $url }}" style="display:inline-block;padding:12px 24px;font-size:15px;font-weight:bold;color:#ffffff;text-decoration:none;border-radius:6px;">Confirmer mon adresse e-mail</a>
            </td>
        </tr>
    </table>

    <p style="margin:20px 0 6px;font-size:13px;line-height:1.6;color:#8a7b6d;">
        Si le bouton ne fonctionne pas, copiez ce lien dans votre navigateur :
    </p>
    <p style="margin:0 0 18px;font-size:12px;line-height:1.5;word-break:break-all;">
        <a href="{{ $url }}" style="color:#8b5a2b;">{{ $url }}</a>
    </p>

    <p style="margin:0;font-size:13px;line-height:1.6;color:#8a7b6d;">
        Si vous n'êtes pas à l'origine de cette inscription, ignorez ce message. Aucun compte ne sera activé sans votre confirmation.
    </p>

    <p style="margin:28px 0 0;font-size:15px;line-height:1.6;color:#3a3128;">Cordialement,<br>L'équipe du Manoir</p>
@endsection
