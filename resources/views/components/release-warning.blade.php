@props(['reason', 'technical' => '', 'action' => '', 'detailKey'])
@php
    $fullReason = \App\Support\SystemBranding::text($reason);
    $shortReason = \Illuminate\Support\Str::limit($fullReason, 220);
    $screenshotId = preg_match('/\[screenshot:([0-9a-f-]{36})\]/', $technical, $shot) ? $shot[1] : null;
    $technical = trim(preg_replace('/\s*\[screenshot:[0-9a-f-]{36}\]/', '', $technical));
@endphp
<div class="release-error-box release-warning">
    <details wire:key="{{ $detailKey }}" wire:ignore.self>
        <summary class="release-warning__summary">
            <span class="release-warning__reason">Alasan: {{ $shortReason }}</span>
            <span class="release-warning__toggle"><span aria-hidden="true" class="release-warning__arrow">▸</span> Detail</span>
        </summary>
        <div class="release-warning__details">
            @if($shortReason !== $fullReason)<p>{{ $fullReason }}</p>@endif
            @if(filled($action))<p>{{ \App\Support\SystemBranding::text($action) }}</p>@endif
            @if(filled($technical))<p>{{ \App\Support\SystemBranding::text($technical) }}</p>@endif
            @if($screenshotId)<a href="{{ route('automation.error-screenshot', ['diagnosticId' => $screenshotId]) }}" target="_blank" rel="noopener"><img src="{{ route('automation.error-screenshot', ['diagnosticId' => $screenshotId]) }}" alt="Tangkapan layar form SoundOn saat error" loading="lazy" style="max-width:100%;border:1px solid #fecaca;border-radius:6px;margin-top:8px"></a>@endif
        </div>
    </details>
</div>
