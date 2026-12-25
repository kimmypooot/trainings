{{--
    OTRS's renderAppearance(): no number and no QR code, on purpose.
    The name's spaces are non-breaking so justifying leaves them alone: dompdf
    does not count stretched Calibri spaces, and its underline stopped short.
--}}
<p class="letter-title" style="top: 257px; font-size: 37px;">Certificate of Appearance</p>

<div class="letter" style="top: 360px; left: 98px; width: 597px; font-size: {{ $letterSize }}pt;">
    <div style="min-height: 300px;">
        <p>This is to certify that <span class="letter-strong" style="text-decoration: underline;">{{ str_replace(' ', "\u{00A0}", $holder) }}</span> attended the
            <span class="letter-strong">{{ $source->title }}</span> on {{ $displayDate }}, {{ $heldClause }}.</p>
        <p class="letter-notice">This further certifies that this Certificate of Appearance shall not substitute for the
            Certificate of Training which shall only be issued upon full payment of the registration fee and
            completion of the required training hours.</p>
        <p>Issued this {{ $given->day }}<sup>{{ $givenSuffix }}</sup> day of {{ $given->format('F Y') }} at the
            {{ $issuedAt }} for whatever purpose it may serve.</p>
    </div>
    @include('certificates.sheets.signature')
</div>
