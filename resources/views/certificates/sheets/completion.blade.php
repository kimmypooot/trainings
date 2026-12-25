{{-- One Certificate of Completion. Positions are traced in default.blade.php. --}}
<p class="el-this">This</p>
<p class="el-title">Certificate of Completion</p>

<p class="el-preamble">is given to</p>
<p class="el-name" style="font-size: {{ $nameSize }}px;">{{ $holder }}</p>
<div class="el-name-rule"></div>

<p class="el-action">{{ $hours ? 'for having successfully completed the' : 'for completing' }}</p>
<p class="el-training" style="font-size: {{ $titleSize }}px;">
    {!! implode('<br>', array_map('e', $titleLines)) !!}
</p>

@if ($hours)
    <p class="el-hours" style="top: {{ 490 + $titleWrapOffset }}px;">(Credit of {{ ucfirst($hoursInWords) }} [{{ $hours }}] {{ $hoursLabel }})</p>
@endif

@foreach ($venueLines as $line)
    <p class="el-venue" style="top: {{ $line['top'] }}px;">{{ $line['text'] }}</p>
@endforeach
<p class="el-given" style="top: {{ $givenTop }}px;">
    Given this {{ $given->day }}<sup>{{ $givenSuffix }}</sup> day of {{ $given->format('F Y') }}.
</p>

@if ($signature)
    <img class="el-signature" src="{{ $signature['src'] }}" alt=""
        style="top: {{ $signatureTop + 10 - $signature['height'] }}px; left: {{ 397 - intdiv($signature['width'], 2) }}px; width: {{ $signature['width'] }}px; height: {{ $signature['height'] }}px;">
@endif
<p class="el-signature-name" style="top: {{ $signatureTop }}px;">{{ $signatory['name'] }}</p>
@if ($signatory['title'])
    <p class="el-signature-title" style="top: {{ $signatureTop + 34 }}px;">{{ $signatory['title'] }}</p>
@endif

@include('certificates.sheets.qr')
