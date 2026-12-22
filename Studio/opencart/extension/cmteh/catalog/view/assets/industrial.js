const tabs=document.querySelectorAll('[data-maker-tab]');
for(const item of tabs)item.addEventListener('click',e=>{
 if(e.ctrlKey||e.metaKey||e.button||e.shiftKey||e.altKey)return;
 e.preventDefault();
 for(const tab of tabs)tab.setAttribute('aria-current',tab===item?'true':'false');
 for(const pane of document.querySelectorAll('[data-preview]')){
  pane.hidden=pane.dataset.preview!==item.dataset.makerTab;
 }
});

const upload = document.querySelector('[data-toggle-bulk]');
const bulk = document.querySelector('#find-bulk');
if (upload && bulk) {
  function showBulk(open) {
    bulk.hidden = !open;
    upload.setAttribute('aria-expanded', String(open));
    upload.querySelector('.upload-mark').textContent = open ? '−' : '+';
    if (open) {
      bulk.scrollIntoView({block:'start', behavior:'instant'});
      bulk.querySelector('input[name=list-source]:checked')?.focus({preventScroll:true});
    } else {
      upload.focus({preventScroll:true});
      upload.scrollIntoView({block:'nearest',behavior:'instant'});
    }
  }
  upload.addEventListener('click', event => {
    if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    showBulk(bulk.hidden);
  });
  bulk.querySelector('[data-close-bulk]').addEventListener('click', () => showBulk(false));
}
