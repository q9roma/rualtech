import type { HistoryOrder } from './order-history-entry';
const changed = new Map<number, Partial<HistoryOrder>>();
export function rememberOrder(order: HistoryOrder & {statusLabel?:string}) { changed.set(order.id,{status:order.statusLabel ?? order.status,statusKey:order.statusKey});window.dispatchEvent(new CustomEvent('storefront:order-updated',{detail:order})); }
export function currentOrder<T extends {id:number}>(order:T):T {return {...order,...changed.get(order.id)};}
