<div wire:poll.2s="pollCollection">
    <x-automation-nav />
    <main id="main-content" class="page-shell publish-page" tabindex="-1">
        <section class="page-heading">
            <div><h1 class="page-title">Publish Rilis</h1><p class="page-subtitle">Rilisan Under Review dari CMS langsung diantrikan untuk publish setelah pengambilan selesai, tanpa memilih data. Draft Aggregator dicocokkan berdasarkan judul dan artis. Setelah publish terkonfirmasi, Upload Release dijalankan di {{ $cmsName }}.</p></div>
            <button wire:click="startCollection" wire:loading.attr="disabled" @disabled($collectionId !== null) class="primary-button"><span wire:loading.remove wire:target="startCollection">Ambil &amp; Publish Under Review</span><span wire:loading wire:target="startCollection">Mengambil draft...</span></button>
        </section>
        <div class="workflow-strip" aria-label="Alur publish rilisan">
            <div class="workflow-step"><b>1</b><span><strong>Ambil rilisan</strong><small>Under Review dari CMS</small></span></div>
            <div class="workflow-step"><b>2</b><span><strong>Validasi draft</strong><small>Cocokkan judul dan artis</small></span></div>
            <div class="workflow-step"><b>3</b><span><strong>Submit</strong><small>Kirim ke Aggregator</small></span></div>
            <div class="workflow-step"><b>4</b><span><strong>Update CMS</strong><small>Konfirmasi Upload Release</small></span></div>
        </div>
        <div wire:loading wire:target="startCollection" class="panel mb-5 p-4" role="status">Menghubungkan ke CMS, menyiapkan seluruh Under Review...</div>
        @if($collectionStatus === 'completed')
            <x-operation-complete title="Pengambilan Under Review selesai">{{ $collectedDrafts }} rilisan tersimpan pada tabel. Rilisan yang memenuhi syarat langsung masuk antrean publish dan Upload Release CMS.</x-operation-complete>
        @elseif($collectionStatus !== 'idle')
            <section class="panel mb-5 p-4" role="status" aria-live="polite">
                <strong>{{ in_array($collectionStatus,['queued','running']) ? 'Sedang mengambil Under Review CMS' : ($collectionStatus === 'failed' ? 'Pengambilan belum lengkap' : 'Pengambilan selesai') }}</strong>
                <p>{{ $collectedDrafts }} / {{ $totalDrafts !== null ? $totalDrafts : 'total belum tersedia dari CMS' }} rilisan · Halaman {{ max(1,$collectionPage) }}</p>
                <p>{{ $collectionMessage }}</p>
                <div class="mt-2 h-2 overflow-hidden rounded-full bg-slate-100" role="progressbar" aria-label="Pengambilan Under Review CMS" aria-valuemin="0" aria-valuemax="100" @if($totalDrafts !== null && $totalDrafts > 0) aria-valuenow="{{ min(100,(int)floor($collectedDrafts/$totalDrafts*100)) }}" @endif>
                    <div class="h-full rounded-full bg-indigo-500 {{ $collectionId ? 'animate-pulse' : '' }}" style="width: {{ $totalDrafts !== null && $totalDrafts > 0 ? min(100,(int)floor($collectedDrafts/$totalDrafts*100)) : ($collectionStatus === 'completed' ? 100 : 15) }}%"></div>
                </div>
            </section>
        @endif
        @if($message && (!$publishComplete || !str_contains($message, 'rilisan diantrikan.')))<div class="panel mb-5 p-4" role="status">{{ \App\Support\SystemBranding::text($message) }}</div>@endif
        @if($publishComplete)
            <x-operation-complete title="Publish dan Upload Release selesai" :attention="$publishFailed > 0">{{ $publishSucceeded }} berhasil di Aggregator dan terkonfirmasi Uploading di CMS · {{ $publishFailed }} gagal. @if($publishFailed > 0)Buka Detail pada rilisan yang gagal sebelum mencoba kembali.@else Seluruh rilisan dalam antrean ini berhasil diproses.@endif</x-operation-complete>
        @endif
        @if($automaticPublishError)
            <div class="mb-5" role="alert"><x-release-warning reason="Publish otomatis belum selesai." :technical="$automaticPublishError" action="Periksa sesi CMS dan layanan worker, lalu coba kembali setelah penyebabnya diperbaiki." :detail-key="'automatic-publish-error-'.$automaticPublishRunId" /></div>
        @endif
        <div wire:loading wire:target="startCollection" class="panel p-5">Tabel dikosongkan. Mengambil daftar Under Review baru dari CMS...</div>
        <section wire:loading.remove wire:target="startCollection" class="panel overflow-hidden">
            <div class="flex flex-wrap items-center justify-between gap-3 p-5">
                <div><span class="badge badge--success">Publish otomatis aktif</span><p class="mt-2 text-xs text-slate-500">Progres publish dan konfirmasi Uploading diperbarui otomatis. @if(count($selectedIds)){{ count($selectedIds) }} rilisan dipilih untuk diproses ulang.@endif</p></div>
                @if($items->contains(fn($row) => in_array($row->status, ['draft', 'failed']) && $row->cms_release_url))
                    <button wire:click="publishSelected" wire:loading.attr="disabled" @disabled(count($selectedIds)===0) class="secondary-button">Proses Ulang Pilihan</button>
                @endif
            </div>
            <div class="overflow-x-auto"><table class="data-table" data-card-table><thead><tr>
                <th><input type="checkbox" @disabled(!$items->contains(fn($row)=>in_array($row->status,['draft','failed']) && $row->cms_release_url)) @checked(count($selectedIds)>0 && count($selectedIds)===$items->filter(fn($row)=>in_array($row->status,['draft','failed']) && $row->cms_release_url)->count()) wire:click="toggleAll" aria-label="Pilih rilisan tertunda atau gagal untuk diproses ulang"></th><th>Rilisan / Artis</th><th>Aggregator</th><th>{{ $cmsName }}</th><th>Proses</th>
            </tr></thead><tbody>
            @forelse($items as $item)
                <tr wire:key="publish-{{ $item->id }}">
                    <td><input type="checkbox" wire:model.live="selectedIds" value="{{ $item->id }}" @disabled(!in_array($item->status,['draft','failed']) || !$item->cms_release_url) aria-label="Pilih {{ $item->title }}"></td>
                    <td><strong>{{ $item->title }}</strong><p>{{ $item->artist }}</p></td>
                    <td><a href="{{ $item->draft_url }}" target="_blank" rel="noopener">{{ $item->soundon_published_at ? 'Publish berhasil' : 'Dicari saat publish' }} ↗</a></td>
                    <td>@if($item->cms_release_url)<a href="{{ $item->cms_release_url }}" target="_blank" rel="noopener">{{ $item->cms_uploaded_at ? 'Uploading' : 'Under Review' }} ↗</a>@else<span>Pasangan Under Review belum ditemukan / ambigu</span>@endif</td>
                    <td>{{ ['draft'=>'Belum diantrikan','queued'=>'Menunggu antrean','publishing'=>'Publish Aggregator berjalan','updating_cms'=>'Upload Release CMS berjalan','success'=>'Selesai','failed'=>'Gagal — dapat diproses ulang','unavailable'=>'Tidak lagi tersedia di draft','blocked'=>'Perlu pemeriksaan draft'][$item->status] ?? $item->status }}
                    @php
                        $percent = $item->status === 'success' ? 100 : max(0, min(100, (int) $item->progress_percent));
                        $active = in_array($item->status, ['queued','publishing','updating_cms']);
                        $barColor = $item->status === 'failed' ? 'bg-red-500' : ($item->status === 'success' ? 'bg-emerald-500' : 'bg-indigo-500');
                        $stage = $item->progress_message ?: ($active ? 'Menunggu progres proses' : 'Belum diproses');
                    @endphp
                    <div class="mt-2 min-w-64 max-w-96" aria-live="polite">
                        <div class="mb-1 flex items-center justify-between gap-3 text-xs">
                            <span>{{ \App\Support\SystemBranding::text($stage) }}</span>
                            <strong>{{ $percent }}%</strong>
                        </div>
                        <div class="h-2 overflow-hidden rounded-full bg-slate-100" role="progressbar" aria-label="Progres publish {{ $item->title }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $percent }}" aria-valuetext="{{ $percent }}% — {{ \App\Support\SystemBranding::text($stage) }}">
                            <div class="h-full rounded-full transition-all duration-500 {{ $barColor }} {{ $active ? 'animate-pulse' : '' }}" style="width: {{ $percent }}%"></div>
                        </div>
                    </div>
                    @if($item->progress_attempt)<p class="mt-1 text-xs text-slate-500">Worker: {{ $item->worker_version ? 'v'.$item->worker_version : 'belum tercatat pada percobaan ini' }}</p>@endif
                    @if($item->error)<details class="publish-error" wire:key="publish-error-{{ $item->id }}-{{ md5($item->error) }}" wire:ignore><summary>Alasan gagal / perlu diperiksa:</summary><p>{{ \App\Support\SystemBranding::text($item->error) }}</p></details>@endif</td>
                </tr>
            @empty<tr><td colspan="5">{{ !$showDrafts ? 'Tabel telah dikosongkan. Daftar baru akan tampil setelah pengambilan seluruh Under Review selesai.' : 'Tekan Ambil & Publish Under Review untuk mengambil data dan langsung mempublish rilisan yang memenuhi syarat.' }}</td></tr>@endforelse
            </tbody></table></div>
        </section>
    </main>
</div>
