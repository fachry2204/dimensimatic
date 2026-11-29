@script
<script>
    $wire.on('dimensimatic-update-ready', ({ path }) => {
        const bridge = window.chrome?.webview;
        if (!bridge || typeof path !== 'string' || !path.length) {
            $wire.reportInstallerLaunchFailure('Jembatan aplikasi desktop tidak tersedia pada halaman ini.');
            return;
        }
        let timer;
        const stopListening = () => {
            clearTimeout(timer);
            bridge.removeEventListener('message', onMessage);
        };
        const onMessage = event => {
            let message = event.data;
            try { if (typeof message === 'string') message = JSON.parse(message); } catch { return; }
            if (message?.type === 'dimensimatic-update-started') stopListening();
            if (message?.type === 'dimensimatic-update-failed') {
                stopListening();
                $wire.reportInstallerLaunchFailure(String(message.message || 'Windows menolak menjalankan installer.'));
            }
        };
        bridge.addEventListener('message', onMessage);
        timer = setTimeout(() => {
            stopListening();
            $wire.reportInstallerLaunchFailure('Aplikasi desktop belum mengonfirmasi bahwa installer dimulai.');
        }, 15000);
        try { bridge.postMessage(JSON.stringify({ type: 'dimensimatic-update-ready', path })); }
        catch (error) { stopListening(); $wire.reportInstallerLaunchFailure(String(error.message)); }
    });
</script>
@endscript
