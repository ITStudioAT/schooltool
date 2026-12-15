<div id="app">
    <div id="app-preloader" class="frontend-startup" role="status">Schooltool wird geladen …</div>
    <noscript>
        <style>#app-preloader { display: none; }</style>
        <p class="frontend-startup">Bitte aktivieren Sie JavaScript, um Schooltool zu öffnen.</p>
    </noscript>
</div>
<div id="frontend-load-error" class="frontend-load-error" role="alert" hidden>
    <p>Schooltool konnte diese Seite nicht vollständig laden.</p>
    <a href="{{ request()->fullUrl() }}">Seite neu laden</a>
</div>
<style>
    .frontend-startup,
    .frontend-load-error {
        padding: 1.5rem;
        background: #fafafa;
        color: #10263a;
        font: 1rem system-ui, sans-serif;
    }

    .frontend-load-error {
        position: fixed;
        top: 0;
        right: 0;
        left: 0;
        z-index: 10000;
        border-bottom: 2px solid #3949ab;
    }
</style>
<script nonce="{{ Illuminate\Support\Facades\Vite::cspNonce() }}">
    (() => {
        const preloader = document.getElementById('app-preloader');
        const errorNotice = document.getElementById('frontend-load-error');
        let startupObserver;

        function showLoadError() {
            if (startupObserver) startupObserver.disconnect();
            preloader.hidden = true;
            errorNotice.hidden = false;
        }

        window.addEventListener('error', (event) => {
            const script = event.target;
            if (!(script instanceof HTMLScriptElement) || script.type !== 'module') return;

            showLoadError();
        }, true);

        window.addEventListener('vite:preloadError', showLoadError);

        window.setTimeout(() => {
            if (!preloader.isConnected || !errorNotice.hidden) return;

            showLoadError();
            startupObserver = new MutationObserver(() => {
                if (preloader.isConnected) return;

                errorNotice.hidden = true;
                startupObserver.disconnect();
            });
            startupObserver.observe(preloader.parentElement, { childList: true });
        }, 15000);
    })();
</script>
