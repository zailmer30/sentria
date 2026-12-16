<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 46pt 48pt 56pt 66pt; }
        body {
            font-family: Helvetica, Arial, sans-serif;
            font-size: 10.5pt;
            line-height: 15pt;
            color: #111;
        }
        .letterhead { width: 100%; border-collapse: collapse; margin-bottom: 6pt; }
        .letterhead td { vertical-align: middle; }
        .seal { width: 58pt; }
        .seal img { width: 52pt; height: auto; }
        .identity { text-align: center; }
        .republic { font-style: italic; font-size: 10pt; margin: 0; line-height: 12pt; }
        .locality { font-size: 10pt; margin: 1pt 0 0; line-height: 12pt; }
        .organization { margin: 2pt 0 0; font-weight: bold; font-size: 10.5pt; letter-spacing: 0.04em; line-height: 13pt; }
        .rule { border: 0; border-top: 1px solid #111; margin: 6pt 0 10pt; }
        .formal-title {
            font-size: 11pt;
            text-align: center;
            margin: 0 0 10pt;
            line-height: 15pt;
            font-weight: normal;
        }
        .formal-title sup { font-size: 7pt; }
        .draft { text-align: center; font-weight: bold; font-size: 9pt; letter-spacing: 0.14em; margin: 2pt 0 2pt; }
        .banner { text-align: center; font-size: 8.5pt; color: #444; margin: 0 0 10pt; }
        .attendance-group { margin: 0 0 6pt; }
        .attendance-inline { margin: 4pt 0 8pt; padding-bottom: 6pt; border-bottom: 1px solid #111; }
        .attendance-label { font-weight: bold; font-size: 10.5pt; }
        .attendance-none { margin-left: 28pt; }
        .attendance-table { width: 455pt; border-collapse: collapse; margin: 2pt 0 4pt 22pt; }
        .attendance-table td { padding: 0; vertical-align: top; line-height: 15pt; font-size: 10pt; }
        .attendance-table .att-name { width: 52%; }
        .attendance-table .att-role { width: 48%; }
        .body h1 { font-size: 12pt; text-align: left; margin: 10pt 0 4pt; }
        .body h2 { font-size: 11pt; margin: 12pt 0 4pt; font-weight: bold; }
        .body h3 { font-size: 10.5pt; margin: 8pt 0 2pt; font-weight: bold; }
        .body p { margin: 0 0 6pt; }
        .body ol, .body ul { margin: 0 0 8pt 18pt; padding: 0; }
        .body li { margin: 0 0 4pt; line-height: 15pt; }
        .body ol > li > ul, .body ul > li > ul { margin: 3pt 0 4pt 16pt; }
        .body li.sub-item { list-style-type: none; margin-left: -8pt; }
        .body li.sub-item > ul { margin: 3pt 0 4pt 18pt; }
        .certification-block {
            margin-top: 26pt;
            page-break-inside: avoid;
        }
        .cert-secretary {
            width: 46%;
            margin-left: 54%;
            text-align: left;
            margin-bottom: 24pt;
        }
        .cert-presiding {
            width: 52%;
            text-align: left;
            margin-bottom: 14pt;
        }
        .cert-label {
            font-weight: bold;
            font-size: 10.5pt;
            margin: 0 0 24pt;
        }
        .cert-name {
            font-weight: bold;
            font-size: 10.5pt;
            margin: 0;
            text-transform: uppercase;
        }
        .cert-role {
            font-size: 10pt;
            margin: 0;
            line-height: 13pt;
        }
        .sig-blank {
            border-bottom: 1px solid #111;
            width: 170pt;
            height: 12pt;
            margin-bottom: 3pt;
        }
        .cert-status {
            font-size: 8.5pt;
            color: #444;
            margin: 4pt 0 0;
        }
        .cert-provenance {
            font-size: 8.5pt;
            color: #444;
            border-top: 0.5pt solid #ccc;
            padding-top: 6pt;
            margin-top: 8pt;
        }
    </style>
</head>
<body>
    <table class="letterhead">
        <tr>
            <td class="seal">
                @if ($sealPath)
                    <img src="{{ $sealPath }}" alt="">
                @endif
            </td>
            <td class="identity">
                <p class="republic">Republic of the Philippines</p>
                <p class="locality">{{ $locality }}</p>
                <p class="organization">{{ $organization }}</p>
            </td>
            <td class="seal"></td>
        </tr>
    </table>
    <hr class="rule">
    <h1 class="formal-title">{!! $formalTitleHtml !!}</h1>
    @if ($showDraft)
        <p class="draft">DRAFT</p>
    @endif
    @if ($aiBanner)
        <p class="banner">{{ $aiBanner }}</p>
    @endif
    <div class="body">{!! $bodyHtml !!}</div>

    <div class="certification-block">
        <div class="cert-secretary">
            <p class="cert-label">CERTIFIED CORRECT:</p>
            @if ($secretaryName)
                <p class="cert-name">{{ $secretaryName }}</p>
            @else
                <div class="sig-blank"></div>
            @endif
            <p class="cert-role">{{ $secretaryTitle }}</p>
        </div>

        <div class="cert-presiding">
            <p class="cert-label">ATTESTED:</p>
            @if ($presidingName)
                <p class="cert-name">{{ $presidingName }}</p>
            @else
                <div class="sig-blank"></div>
            @endif
            @if ($presidingTitle)
                <p class="cert-role">{{ $presidingTitle }}</p>
            @endif
            <p class="cert-role">Presiding Officer</p>
        </div>

        @if ($isCertified && $certifiedDate)
            <p class="cert-status">Approved / Finalized: {{ $certifiedDate }}</p>
        @elseif (! $isCertified)
            <p class="cert-status">(Draft — Not Yet Certified)</p>
        @endif

        @if ($preparerName || $reviewerName)
            <p class="cert-provenance">
                @if ($preparerName)Prepared by: {{ $preparerName }}@endif
                @if ($preparerName && $reviewerName) &middot; @endif
                @if ($reviewerName)Reviewed by: {{ $reviewerName }}@endif
            </p>
        @endif
    </div>
</body>
</html>
