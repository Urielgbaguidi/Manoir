@extends('emails.layout')

@section('title', $title)

@if (! empty($preheader))
    @section('preheader', $preheader)
@endif

@section('content')
    <h1 style="margin:0 0 18px;font-family:Georgia,'Times New Roman',serif;font-size:22px;font-weight:normal;line-height:1.3;color:#2c2416;">{{ $title }}</h1>

    @if (! empty($greeting))
        <p style="margin:0 0 14px;font-size:15px;line-height:1.65;color:#3a3128;">{{ $greeting }}</p>
    @endif

    @foreach ($paragraphs as $paragraph)
        @if (is_array($paragraph))
            <p style="margin:0 0 14px;font-size:15px;line-height:1.65;color:#3a3128;"><strong style="color:#1f1a14;">{{ $paragraph['label'] }} :</strong> {{ $paragraph['text'] }}</p>
        @else
            <p style="margin:0 0 14px;font-size:15px;line-height:1.65;color:#3a3128;">{{ $paragraph }}</p>
        @endif
    @endforeach

    @if (! empty($highlight))
        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:22px 0;background:#faf6f0;border:1px solid #efe4d6;border-radius:6px;">
            <tr>
                <td style="padding:16px 20px;">
                    <p style="margin:0;font-size:13px;color:#8a7b6d;">{{ $highlight['label'] }}</p>
                    <p style="margin:4px 0 0;font-size:26px;font-weight:bold;color:#2c2416;">{{ $highlight['value'] }}</p>
                    @if (! empty($highlight['note']))
                        <p style="margin:6px 0 0;font-size:13px;color:#8a7b6d;">{{ $highlight['note'] }}</p>
                    @endif
                </td>
            </tr>
        </table>
    @endif

    @if (! empty($details))
        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="margin:8px 0 20px;border-collapse:collapse;">
            @foreach ($details as $label => $value)
                <tr>
                    <td style="padding:9px 0;border-bottom:1px solid #f0e9df;font-size:14px;color:#8a7b6d;width:42%;">{{ $label }}</td>
                    <td style="padding:9px 0;border-bottom:1px solid #f0e9df;font-size:14px;color:#2c2416;">{{ $value }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    @if (! empty($actionUrl))
        <table role="presentation" cellspacing="0" cellpadding="0" style="margin:26px 0 8px;">
            <tr>
                <td style="border-radius:6px;background:#8b5a2b;">
                    <a href="{{ $actionUrl }}" style="display:inline-block;padding:12px 24px;font-size:15px;font-weight:bold;color:#ffffff;text-decoration:none;border-radius:6px;">{{ $actionLabel ?? 'Ouvrir' }}</a>
                </td>
            </tr>
        </table>
    @endif

    @if (! empty($secondaryActionUrl))
        <table role="presentation" cellspacing="0" cellpadding="0" style="margin:12px 0 0;">
            <tr>
                <td style="border:1px solid #d9c7b3;border-radius:6px;">
                    <a href="{{ $secondaryActionUrl }}" style="display:inline-block;padding:11px 22px;font-size:14px;font-weight:bold;color:#8b5a2b;text-decoration:none;border-radius:6px;">{{ $secondaryActionLabel ?? 'Ouvrir' }}</a>
                </td>
            </tr>
        </table>
    @endif

    <p style="margin:28px 0 0;font-size:15px;line-height:1.6;color:#3a3128;">Cordialement,<br>L'équipe du Manoir</p>
@endsection
