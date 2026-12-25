{{-- The HRD chief's block. The space above the name is kept when there is no e-signature, for signing by hand. --}}
<div class="letter-sign">
    <div class="letter-ink">
        @if ($signature)
            <img src="{{ $signature['src'] }}" alt=""
                style="width: {{ $signature['width'] }}px; height: {{ $signature['height'] }}px; margin-top: {{ 90 - $signature['height'] }}px;">
        @endif
    </div>
    <p class="letter-signatory">{{ $signatory['name'] }}</p>
    @if ($signatory['title'])
        <p class="letter-signatory-title">{{ $signatory['title'] }}</p>
        <p class="letter-signatory-title">Human Resource Division</p>
    @endif
</div>
