export type ImportTransfer={id:string;controller:AbortController;phase:'registering'|'uploading'|'waiting';percent:number|null};
const transfers=new Map<string,ImportTransfer>();
const listeners=new Set<()=>void>();
const notify=()=>listeners.forEach(listener=>listener());
export const subscribeImportTransfers=(listener:()=>void)=>{listeners.add(listener);return ()=>{listeners.delete(listener);};};
export const getImportTransfer=(conversation:string|null)=>conversation?transfers.get(conversation)??null:null;
export function startImportTransfer(conversation:string,transfer:ImportTransfer){if(transfers.has(conversation))throw new Error('File transfer already running');transfers.set(conversation,transfer);notify();}
export function updateImportTransfer(conversation:string,controller:AbortController,patch:Partial<ImportTransfer>){const current=transfers.get(conversation);if(current?.controller===controller){transfers.set(conversation,{...current,...patch});notify();}}
export function finishImportTransfer(conversation:string,controller:AbortController){if(transfers.get(conversation)?.controller===controller){transfers.delete(conversation);notify();}}
export function cancelImportTransfer(conversation:string,id:string){const current=transfers.get(conversation);if(current?.id===id)current.controller.abort();}
