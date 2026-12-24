<?php

namespace App\Services\Automation;

final class ReadableReleaseError
{
    public static function displayCode(?string $code, ?string $message): string
    {
        return str_contains(strtoupper((string) $message), 'SOUNDON_MONETIZATION_NOT_ENABLED')
            ? 'SOUNDON_MONETIZATION_NOT_ENABLED' : (string) $code;
    }

    public static function technicalDetails(?string $code, ?string $message): string
    {
        if (self::displayCode($code, $message) === 'SOUNDON_MONETIZATION_NOT_ENABLED') {
            // Legacy records wrapped this specific failure in a generic UI_CHANGED
            // explanation. Preserve its technical evidence without repeating that diagnosis.
            if (preg_match('/SOUNDON_MONETIZATION_NOT_ENABLED(?::[^\r\n]*)?/i', (string) $message, $match)) {
                return $match[0];
            }
        }

        return (string) $code.' — '.(string) $message;
    }

    public static function explain(?string $code, ?string $message): array
    {
        $message = (string) $message;
        if (preg_match('/Pesan SoundOn:\s*(.+?)(?=\s*\[screenshot:|\s+Antrean dilanjutkan|\s*$)/su', $message, $soundOn)) {
            return [
                'title' => 'SoundOn menolak isian form',
                'reason' => 'Pesan dari SoundOn: '.trim($soundOn[1]),
                'action' => 'Perbaiki isian yang ditunjukkan SoundOn (lihat tangkapan layar pada Detail), lalu tekan Retry.',
            ];
        }
        if ($code === 'CMS_REVIEW_FAILED' || str_contains(strtoupper($message), 'SOUNDFRESH_REVIEW_')
            || str_contains(strtoupper($message), 'SOUNDFRESH_UI_CHANGED:REVIEW_RELEASE')) {
            return [
                'title' => 'Draft SoundOn tersimpan; review CMS belum selesai',
                'reason' => \App\Support\SystemBranding::text('Draft sudah tersimpan di SoundOn, tetapi status Under Review di Dimensi Suara belum terkonfirmasi.'),
                'action' => 'Tekan Retry untuk melanjutkan Review Release, memilih aggregator SoundOn, dan mengonfirmasi status. Draft SoundOn yang sudah ada digunakan kembali tanpa upload ulang.',
            ];
        }
        if (preg_match('/SOUNDFRESH_(?:REJECT|VERIFY)_NOT_CONFIRMED/', $message)) {
            return [
                'title' => 'Status CMS belum terkonfirmasi',
                'reason' => \App\Support\SystemBranding::text('Perubahan sudah dikirim, tetapi status baru belum terlihat di halaman Dimensi Suara.'),
                'action' => \App\Support\SystemBranding::text('Buka rilisan di Dimensi Suara untuk melihat statusnya, lalu klik Gagal untuk memeriksa ulang.'),
            ];
        }
        if (str_contains($message, 'SOUNDFRESH_UI_CHANGED')) {
            return [
                'title' => 'Tombol atau form CMS tidak ditemukan',
                'reason' => \App\Support\SystemBranding::text('Sistem tidak menemukan tombol atau form yang diperlukan di halaman Dimensi Suara, jadi perubahan status belum terkirim.'),
                'action' => 'Coba kirim lagi. Jika tetap gagal, kirimkan detail teknis di bawah ini.',
            ];
        }
        if ($code === 'SOUNDON_CONTRIBUTOR_NOT_PERSISTED'
            && preg_match('/SOUNDON_CONTRIBUTOR_NOT_PERSISTED:([^:]+):(.+?)(?=:stage=|:role=|[\r\n]|$)/u', $message, $match)) {
            $field = ['Primary artists' => 'Artis utama', 'Featured artists' => 'Artis pendukung', 'Songwriters' => 'Penulis lagu',
                'Lyricists' => 'Penulis lirik', 'Contributors' => 'Kontributor', 'Production and additional contributors' => 'Kontributor produksi'][$match[1]] ?? $match[1];

            if (str_contains(strtolower($message), 'artist name cannot contain urls or website links')) {
                return [
                    'title' => 'Nama artis ditolak validasi SoundOn',
                    'reason' => 'Sumber: form SoundOn. Nama “'.trim($match[2]).'” pada field “'.$field.'” ditolak dengan pesan: Artist name cannot contain URLs or website links.',
                    'action' => \App\Support\SystemBranding::text('Nama tetap dipertahankan sesuai Dimensi Suara; sistem tidak menghapus tanda titik atau mengganti identitas artis. Coba pilih profil artis yang sudah ada dengan nama yang sama di SoundOn. Jika nama yang sah tetap ditolak, minta bantuan SoundOn. Draft belum terverifikasi, sehingga status Dimensi Suara belum diubah.'),
                ];
            }

            return [
                'title' => 'Kredit SoundOn belum tersimpan',
                'reason' => 'Sumber: SoundOn. Nama “'.trim($match[2]).'” pada field “'.$field.'” belum terkonfirmasi tersimpan pada rilisan setelah Submit.',
                'action' => \App\Support\SystemBranding::text('Profil yang terlihat di jendela pencarian belum berarti kredit sudah tersimpan. Draft dan status Dimensi Suara hanya dinyatakan berhasil setelah hasil penyimpanan terverifikasi. Detail teknis menunjukkan tahap dan respons form.'),
            ];
        }
        if ($code === 'SOUNDON_MONETIZATION_NOT_ENABLED'
            || preg_match('/SOUNDON_MONETIZATION_NOT_ENABLED:([^\r\n]+)/', $message)) {
            preg_match('/SOUNDON_MONETIZATION_NOT_ENABLED:([^\r\n]+)/', $message, $option);
            return [
                'title' => 'Pengaturan monetisasi SoundOn belum tersimpan',
                'reason' => 'Sumber: form SoundOn. Opsi “'.trim($option[1] ?? 'Monetisasi').'” belum terkonfirmasi aktif setelah dipilih.',
                'action' => 'Periksa kelayakan genre dan keterangan pada opsi SoundOn. Opsi yang dinonaktifkan SoundOn dilewati dengan peringatan; opsi aktif yang gagal tersimpan memerlukan pemeriksaan. Ini bukan bukti file audio rusak.',
            ];
        }
        if (preg_match('/SOUNDON_UI_CHANGED:(?:blocking_dialog|stale_dialog):([^\r\n]+)/', $message, $match)) {
            $field = trim($match[1]);
            $field = ['Primary artists' => 'artis utama', 'Songwriters' => 'penulis lagu', 'Production and additional contributors' => 'kontributor produksi'][$field] ?? $field;
            return [
                'title' => 'Pengisian metadata terhenti',
                'reason' => "Sistem tidak dapat menutup jendela isian sebelumnya di SoundOn, sehingga belum bisa melanjutkan ke bagian {$field}.",
                'action' => 'Perlu pemeriksaan dialog oleh sistem. Jangan langsung upload ulang: cek dahulu apakah rilisan sudah tersimpan di SoundOn. Error ini tidak membuktikan file audio rusak atau upload gagal.',
            ];
        }
        if (preg_match('/SOUNDON_UI_CHANGED:field:([^\r\n]+)/', $message, $match)) {
            $field = trim($match[1]);
            return [
                'title' => 'Pengisian metadata SoundOn terhenti',
                'reason' => "Tahap pengisian form metadata berhenti karena field “{$field}” tidak ditemukan pada tampilan SoundOn.",
                'action' => 'Cover Art, Audio Master, dan Audio Clip baru selesai diunduh ke komputer; aset belum mulai diunggah ke SoundOn. Periksa perubahan form SoundOn sebelum menekan Retry.',
            ];
        }
        if ($code === 'SOUNDON_FORM_VALIDATION') {
            $detail = trim(explode('Detail teknis:', $message, 2)[1] ?? 'field wajib belum lengkap');

            return [
                'title' => 'Pengisian form SoundOn gagal',
                'reason' => 'SoundOn menolak data saat sistem mengisi atau menyimpan form metadata. Ini bukan file rusak dan bukan berarti upload audio/cover gagal.',
                'action' => 'Perbaiki metadata yang diminta SoundOn'.($detail !== '' ? ' ('.$detail.')' : '').', lalu tekan Retry.',
            ];
        }

        return [
            'title' => match ($code) {
                'UI_CHANGED' => 'Kontrol SoundOn belum dapat diakses',
                'UI_INTERACTION_TIMEOUT' => 'Kontrol form SoundOn tidak merespons',
                'AUTH_SESSION_EXPIRED' => 'Sesi login kedaluwarsa',
                'UPLOAD_FAILED' => 'Pengiriman belum berhasil dikonfirmasi',
                default => 'Proses memerlukan pemeriksaan',
            },
            'reason' => trim(explode('Detail teknis:', $message, 2)[0]),
            'action' => '',
        ];
    }
}
