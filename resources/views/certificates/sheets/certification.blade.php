{{-- OTRS's renderCertification(): a letter naming the person's post, signed by the HRD chief. --}}
<p class="letter-title" style="top: 265px; font-size: 35px;">Certification</p>

<div class="letter" style="top: 363px; left: 106px; width: 582px; font-size: {{ $letterSize }}pt;">
    <div style="min-height: 130px;">
        <p>This is to certify that <span class="letter-strong">{{ $holder }}</span>@if ($position && $agency), {{ $position }} of the {{ $agency }},@elseif ($position), {{ $position }},@elseif ($agency) of the {{ $agency }},@endif
            attended the <span class="letter-strong">{{ $source->title }}</span> {{ $heldClause }} on {{ $displayDate }}@if ($hours) with {{ $hoursInWords }} ({{ $hours }}) {{ $hoursLabel }}@endif.</p>
        <p>Issued this {{ $given->day }}<sup>{{ $givenSuffix }}</sup> day of {{ $given->format('F Y') }} for whatever purpose it may serve.</p>
    </div>
    @include('certificates.sheets.signature')
</div>

@include('certificates.sheets.qr')
