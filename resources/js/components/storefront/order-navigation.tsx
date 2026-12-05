import { router, usePage } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import { OrderDetailsPanel } from './order-details';
let trigger: HTMLElement | null = null;
let targetUrl = '';
function restoreOrderFocus() {requestAnimationFrame(()=>{ const row=Array.from(document.querySelectorAll<HTMLElement>('a.profile-order-summary')).find(node=>node.getAttribute('href')===targetUrl && node.getClientRects().length>0);const target=row ?? (trigger?.isConnected ? trigger : document.querySelector<HTMLElement>('.profile-history-filter-trigger,.profile-trigger'));target?.focus({preventScroll:true}); });}
export function openCustomerOrder(url:string,element:HTMLElement) { trigger=element; targetUrl=url; router.push({url,props: current=>({...current,orderDetailsUrl:url, orderDetailsBackgroundUrl:current.orderDetailsBackgroundUrl ?? window.location.pathname}),preserveScroll:true,preserveState:true}); }
export function OrderDetailsHost() { const {orderDetailsUrl}=usePage<{orderDetailsUrl?:string}>().props; const wasOpen=useRef(false);
useEffect(()=>{if(!orderDetailsUrl && wasOpen.current){restoreOrderFocus();router.reload({only:['orderNotice']});}wasOpen.current=!!orderDetailsUrl;},[orderDetailsUrl]);
return orderDetailsUrl ? <OrderDetailsPanel url={orderDetailsUrl} onClose={()=>window.history.back()} onRestoreFocus={restoreOrderFocus} /> : null; }
