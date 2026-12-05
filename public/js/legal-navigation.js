/* Shared scroll-aware legal contents. Works with Blade and Inertia navigation. */
(() => {
 let root=null, headings=[], links=[], frame=0, active='';
 const schedule=()=>{if(!frame)frame=requestAnimationFrame(update);};
 function update(){
  frame=0;if(!root?.isConnected)return;
  const bar=root.querySelector('.storefront-legal-toc-mobile');const barBottom=bar?.getClientRects().length?bar.getBoundingClientRect().bottom:0;
  const offset=Math.max((parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--storefront-scroll-offset'))||112)+80,barBottom+28);
  let current=headings[0];for(const heading of headings){if(heading.getBoundingClientRect().top<=offset)current=heading;else break;}
  if(!current)return;setActive(current.id);
 }
 function setActive(id){
  if(active===id)return;active=id;
  for(const link of links){if(link.hash==='#'+id)link.setAttribute('aria-current','location');else link.removeAttribute('aria-current');}
  const index=headings.findIndex(h=>h.id===id)+1;
  root.querySelectorAll('[data-legal-current]').forEach(e=>{e.textContent=index+' / '+headings.length;});
  const selected=root.querySelector('.storefront-legal-toc a[aria-current]');
  const nav=root.querySelector('.storefront-legal-toc');
  if(selected&&nav){const r=selected.getBoundingClientRect(),n=nav.getBoundingClientRect();if(r.top<n.top||r.bottom>n.bottom)nav.scrollTop+=r.top-n.top-40;}
 }
 function reveal(target){
  target.scrollIntoView({block:'start',behavior:'instant'});
  const bar=root?.querySelector('.storefront-legal-toc-mobile');
  if(bar?.getClientRects().length){const gap=target.getBoundingClientRect().top-bar.getBoundingClientRect().bottom-24;if(gap<0)window.scrollBy({top:gap,behavior:'instant'});}
 }
 function bind(){
  const next=document.querySelector('.storefront-legal-layout');if(next===root)return;if(next&&document.querySelector('#app')&&!next.hasAttribute('data-legal-ready'))return;
  root=next;active='';headings=[];links=[];if(!root)return;
  links=[...root.querySelectorAll('nav a[href^="#"]')];
  const ids=[...new Set(links.map(a=>a.hash.slice(1)))];headings=ids.map(id=>document.getElementById(id)).filter(Boolean);
  root.addEventListener('click',event=>{const link=event.target.closest('nav a[href^="#"]');if(!link)return;event.preventDefault();const target=document.getElementById(link.hash.slice(1));if(!target)return;const details=link.closest('details');if(details)details.open=false;if(location.hash!==link.hash)history.pushState(history.state,'',link.hash);target.setAttribute('tabindex','-1');target.focus({preventScroll:true});reveal(target);setActive(target.id);schedule();});
  const hashTarget=document.getElementById(location.hash.slice(1));if(hashTarget&&root.contains(hashTarget))reveal(hashTarget);schedule();
 }
 addEventListener('scroll',schedule,{passive:true});addEventListener('resize',schedule);addEventListener('hashchange',()=>{const target=document.getElementById(location.hash.slice(1));if(target&&root?.contains(target))reveal(target);schedule();});
 addEventListener('legal:navigation-ready',bind);
 new MutationObserver(bind).observe(document.body,{childList:true,subtree:true});bind();
})();

