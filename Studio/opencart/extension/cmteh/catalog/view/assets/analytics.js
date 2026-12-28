/* Optional public providers. URLs are fixed; no custom script/HTML is accepted. */
(() => {
  'use strict';
  const settings = document.currentScript.dataset;
  const load = (src) => {
    const script = document.createElement('script');
    script.async = true;
    script.src = src;
    document.head.appendChild(script);
  };
  let counterId = 0;
  if (/^[1-9][0-9]{0,14}$/.test(settings.yandexMetrikaId || '')) {
    const id = Number(settings.yandexMetrikaId);
    counterId = id;
    window.ym = window.ym || function () { (window.ym.a = window.ym.a || []).push(arguments); };
    window.ym.l = Date.now();
    window.ym(id, 'init', {clickmap: false, trackLinks: false, accurateTrackBounce: true, webvisor: false, trackForms: false});
    load('https://mc.yandex.ru/metrika/tag.js');
  }
  if (/^G-[A-Z0-9]{1,32}$/.test(settings.googleAnalyticsId || '')) {
    window.dataLayer = window.dataLayer || [];
    window.gtag = window.gtag || function () { window.dataLayer.push(arguments); };
    window.gtag('js', new Date());
    window.gtag('config', settings.googleAnalyticsId);
    load('https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(settings.googleAnalyticsId));
  }

  // Goals reach Yandex Metrika only. Parameters must never carry personal data.
  const goals = new Set(['search', 'add_to_cart', 'lead_sent', 'quote_sent', 'file_sent', 'tel_click', 'mail_click', 'requisites_download', 'search_empty']);
  const previousPage = document.referrer;
  window.cmtehGoal = function cmtehGoal(name, params) {
    if (!counterId || !goals.has(name)) return;
    try {
      // window.ym is read at call time so that a stub can replace it in tests.
      window.ym(counterId, 'reachGoal', name, params && typeof params === 'object' ? params : undefined);
      // Form success has its own URL marker (?sent=…): record it as a page hit for URL-based goals.
      if (name === 'lead_sent' || name === 'quote_sent') window.ym(counterId, 'hit', location.href, { referer: previousPage });
    } catch { /* Analytics must never break the page. */ }
  };

  if (location.pathname === '/catalog' && new URLSearchParams(location.search).get('q') &&
      document.querySelector('.catalog-content .empty-state')) window.cmtehGoal('search_empty');
  const anchorGoal = { 'tel:': 'tel_click', 'mailto:': 'mail_click' };
  document.addEventListener('click', (event) => {
    const target = event.target instanceof Element ? event.target : null;
    const link = target?.closest('a[href]');
    if (link) {
      const scheme = (link.getAttribute('href') || '').trim().slice(0, 7).toLowerCase();
      const name = scheme.startsWith('tel:') ? anchorGoal['tel:'] : scheme.startsWith('mailto:') ? anchorGoal['mailto:'] : '';
      if (name) window.cmtehGoal(name);
      if (link.hasAttribute('data-company-file')) window.cmtehGoal('requisites_download');
    }
    const add = target?.closest('[data-add-article]');
    if (add && !document.body.matches('.studio.shift') && !add.disabled) window.cmtehGoal('add_to_cart');
  }, true);
  document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.matches('form[role="search"], form[action="/catalog"]')) return;
    if (form.elements.namedItem('q')?.value.trim()) window.cmtehGoal('search');
  }, true);
})();
