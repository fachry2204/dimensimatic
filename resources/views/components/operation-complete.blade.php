@props(['title', 'attention' => false])
<section class="info-banner mb-5" style="{{ $attention ? 'border-color:#f2d49b;background:#fff9ec;color:#82500b' : 'border-color:#a7dec9;background:#eefaf5;color:#096348' }}" role="status" aria-live="polite" aria-atomic="true" data-operation-complete>
    <div><strong class="block">{{ $title }}{{ $attention ? ' — perlu perhatian' : '' }}</strong><p class="mt-1">{{ $slot }}</p></div>
</section>
