// Runs in <head>, before the first paint: the V5 styles are on from the start and the page does not jump.
// The axis and desk variants keep these styles off.
(() => {
  try {
    if (['axis', 'desk'].includes(sessionStorage.getItem('cmteh-studio'))) return;
  } catch {}
  for (const sheet of document.querySelectorAll('[data-shift-style]')) {
    // A sheet that was parsed as "not all" never holds back the first paint, so replace it with one that does.
    const active = sheet.cloneNode();
    active.media = 'all';
    active.setAttribute('blocking', 'render');
    sheet.replaceWith(active);
  }
})();
