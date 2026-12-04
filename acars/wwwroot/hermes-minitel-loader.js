window.loadHermesMinitel = (() => {
let promise;
const styles = [
'/minitel/minitel-runtime.css?rev=20261005-m9',
'/minitel/minitel-shell.css?rev=20261005-m9',
'/hermes-minitel.css?rev=20261005-m9'
];
const scripts = [
'/minitel/runtime.js?rev=20261005-m9',
'/minitel/renderer.js?rev=20261005-m9',
'/minitel/shell.js?rev=20261005-m9',
'/hermes-minitel-core.js?rev=20261005-m9',
'/hermes-minitel.js?rev=20261005-m9'
];
const loadStyle = href => new Promise((resolve, reject) => {
const existing = document.querySelector('link[data-hermes-minitel-style="' + href + '"]');
if (existing?.dataset.loaded === 'true') return resolve();
const link = existing || document.createElement('link');
link.rel = 'stylesheet';
link.href = href;
link.dataset.hermesMinitelStyle = href;
link.addEventListener('load', () => { link.dataset.loaded = 'true'; resolve(); }, { once: true });
link.addEventListener('error', () => reject(new Error('Impossible de charger ' + href)), { once: true });
if (!existing) document.head.append(link);
});
const loadScript = src => new Promise((resolve, reject) => {
const existing = document.querySelector('script[data-hermes-minitel-src="' + src + '"]');
if (existing?.dataset.loaded === 'true') return resolve();
const script = existing || document.createElement('script');
script.dataset.hermesMinitelSrc = src;
script.src = src;
script.async = false;
script.addEventListener('load', () => { script.dataset.loaded = 'true'; resolve(); }, { once: true });
script.addEventListener('error', () => reject(new Error('Impossible de charger ' + src)), { once: true });
if (!existing) document.head.append(script);
});
return () => promise ||= Promise.all(styles.map(loadStyle))
.then(() => scripts.reduce((chain, src) => chain.then(() => loadScript(src)), Promise.resolve()));
})();
