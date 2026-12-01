(() => {
  const scriptEl = document.currentScript;
  const origin = scriptEl ? new URL(scriptEl.src, window.location.href).origin : 'https://countrymatch.nexabroad.com';
  const targets = document.querySelectorAll('#nexabroad-country-match, [data-nexabroad-country-match]');
  if (!targets.length) return;

  const iframes = [];
  targets.forEach((host) => {
    if (host.dataset.cmMounted === '1') return;
    host.dataset.cmMounted = '1';

    const iframe = document.createElement('iframe');
    iframe.src = origin + '/embed-sandbox.php';
    iframe.title = 'Nexabroad Country Match Intelligence Agent';
    iframe.loading = 'lazy';
    iframe.style.width = '100%';
    iframe.style.minHeight = '560px';
    iframe.style.border = '0';
    iframe.style.display = 'block';
    iframe.style.background = 'transparent';
    host.appendChild(iframe);
    iframes.push(iframe);
  });

  window.addEventListener('message', (event) => {
    if (event.origin !== origin) return;
    const data = event.data;
    if (!data || data.type !== 'nexabroad-cm-resize' || typeof data.height !== 'number') return;
    const nextHeight = Math.max(460, Math.min(1600, Math.ceil(data.height) + 8));
    iframes.forEach((frame) => {
      if (frame.contentWindow === event.source) {
        frame.style.height = nextHeight + 'px';
      }
    });
  });
})();
