@php
    use App\Services\Payments\FrenchAmountInWords;

    // Variables facultatives (valeurs par defaut = sejour de la reservation).
    $object ??= 'Location appartement';
    $designation ??= 'Location';
    $periodStart ??= $reservation->check_in;
    $periodEnd ??= $reservation->check_out;
    // Lignes du tableau : une par defaut, une par prolongation sur la facture du sejour.
    $lines ??= [[
        'designation' => $designation,
        'detail' => $roomLabel,
        'quantity' => $quantity,
        'unit_price' => $unitPrice,
        'amount' => $amount,
    ]];

    $money = fn (int $value): string => number_format($value, 0, ',', '.');

    $isNights = str_contains(mb_strtolower($quantityLabel), 'nuit');
    $durationUnit = $isNights ? 'nuitée' : 'jour';

    // Titre : premier mot en gras (« REÇU DE PAIEMENT »).
    $titleWords = explode(' ', mb_strtoupper($title), 2);
    $phones = config('manoir.phones', []);
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>{{ $title }} {{ $invoiceNumber }}</title>
    <style>
        @page { margin: 48px 56px 90px; }
        * { box-sizing: border-box; }
        body { margin: 0; color: #111; font-family: Helvetica, Arial, sans-serif; font-size: 12px; }
        table { border-collapse: collapse; }
        .top { width: 100%; }
        .top td { vertical-align: top; }
        .activity { padding-top: 40px; font-size: 31px; font-weight: bold; font-style: italic; line-height: 1.35; letter-spacing: 0.5px; }
        .brand { width: 260px; text-align: center; }
        /* Recadrage du logo : sans la phrase d'accroche ni le filet de droite. */
        .logo-frame { width: 184px; height: 128px; margin: 0 auto; overflow: hidden; }
        .logo { width: 190px; }
        .manager { margin-top: 10px; font-size: 22px; font-weight: bold; }
        .title { margin: 46px 0 0; text-align: right; font-size: 25px; }
        .meta { width: 100%; margin-top: 52px; }
        .meta td { vertical-align: top; font-size: 12px; }
        .label { font-weight: bold; text-decoration: underline; }
        .right { text-align: right; }
        .stay { margin: 30px 0 18px 24px; }
        .stay td { padding: 5px 0; font-size: 13px; vertical-align: top; }
        .stay-label { width: 82px; }
        .items { width: 100%; }
        .items th, .items td { border: 1px solid #9a9a9a; }
        .items th { padding: 9px 6px; font-size: 11px; font-weight: bold; text-align: center; vertical-align: top; }
        .items td { padding: 14px 8px; font-size: 12px; text-align: center; vertical-align: middle; }
        .items td.designation { text-align: left; }
        .items .total-label { text-align: left; }
        .signature { width: 100%; margin-top: 70px; }
        .signature td { vertical-align: top; }
        .signatory { font-size: 15px; font-weight: bold; font-style: italic; }
        .stamp { display: inline-block; margin-top: 40px; padding: 6px 18px; border: 5px solid #c62828; border-radius: 10px; color: #c62828; font-size: 34px; font-weight: bold; letter-spacing: 1px; transform: rotate(-14deg); }
        .footer { position: fixed; bottom: -60px; left: 0; right: 0; text-align: center; font-size: 9px; line-height: 1.5; }
    </style>
</head>
<body>
    <div class="footer">
        <strong>Adresse :</strong> {{ config('manoir.address') }}<br>
        @if ($phones)
            <strong><em>Contact : {{ implode(' / ', $phones) }}</em></strong>
        @endif
    </div>

    <table class="top">
        <tr>
            <td class="activity">{!! nl2br(e(mb_strtoupper(str_replace(' ', "\n", config('manoir.activity')), 'UTF-8'))) !!}</td>
            <td class="brand">
                @if ($logoDataUri)
                    <div class="logo-frame"><img class="logo" src="{{ $logoDataUri }}" alt="Le Manoir"></div>
                @endif
                <div class="manager">{{ config('manoir.manager_short') }}</div>
            </td>
        </tr>
    </table>

    <p class="title"><strong>{{ $titleWords[0] }}</strong>@if (isset($titleWords[1])) {{ $titleWords[1] }}@endif</p>

    <table class="meta">
        <tr>
            <td><span class="label">CLIENT</span> : <strong>{{ $reservation->user->name }}</strong></td>
            <td class="right">
                <strong>N° : {{ $invoiceNumber }}</strong><br>
                <strong>Date :</strong> {{ $invoiceDate->format('d/m/Y') }}
            </td>
        </tr>
    </table>

    {{-- Objet, duree et periode du sejour, alignes avant le tableau. --}}
    <table class="stay">
        <tr>
            <td class="stay-label"><span class="label">OBJET</span></td>
            <td><strong>: {{ mb_strtoupper($object) }}</strong></td>
        </tr>
        <tr>
            <td class="stay-label"><span class="label">DUREE</span></td>
            <td>: {{ $quantity }} <em>{{ $durationUnit }}{{ $quantity > 1 ? 's' : '' }}</em></td>
        </tr>
        <tr>
            <td class="stay-label"><span class="label">PÉRIODE</span></td>
            <td>: du {{ $periodStart->format('d/m/Y') }} au {{ $periodEnd->format('d/m/Y') }}</td>
        </tr>
    </table>

    <table class="items">
        <thead>
            <tr>
                <th style="width: 7%;">N°</th>
                <th style="width: 37%;">DESIGNATION</th>
                <th style="width: 11%;">NMB.CH<br>AMBRE</th>
                <th style="width: 11%;">NMB.<br>{{ $isNights ? 'NUITEE' : 'JOURS' }}</th>
                <th style="width: 17%;">PRIX UNITAIRE</th>
                <th style="width: 17%;">PRIX TOTAL</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($lines as $index => $line)
                <tr>
                    <td>{{ $index + 1 }}</td>
                    <td class="designation">
                        <strong>{{ $line['designation'] }}</strong> {{ $line['detail'] }}
                    </td>
                    <td>1</td>
                    <td>{{ $line['quantity'] }}</td>
                    <td>{{ $money($line['unit_price']) }}</td>
                    <td>{{ $money($line['amount']) }}</td>
                </tr>
            @endforeach
            <tr>
                <td colspan="2" class="total-label"><strong>Prix Total</strong></td>
                <td></td>
                <td colspan="3">{{ $money($amount) }} <strong>Francs CFA</strong></td>
            </tr>
            <tr>
                <td colspan="2" class="total-label"><strong>Prix Total en lettre</strong></td>
                <td></td>
                <td colspan="3">{{ FrenchAmountInWords::francsCfa($amount) }}</td>
            </tr>
        </tbody>
    </table>

    <table class="signature">
        <tr>
            <td style="width: 42%;"></td>
            <td style="width: 26%; text-align: center;">
                @if ($payment)
                    <span class="stamp">PAYÉ</span>
                @endif
            </td>
            <td style="width: 32%;" class="signatory">{{ config('manoir.manager_full') }}</td>
        </tr>
    </table>
</body>
</html>
