export type PendingSubmission = {id:string;conversation:string;user:string;base:number;attachments:unknown[];quote?:unknown;terminal?:boolean;serverDiscovered?:boolean};
export function submissionPersisted(turns:{user:string;execution_id?:string}[],submission:PendingSubmission):boolean {
 // New histories carry identity: identical messages from two attempts are not interchangeable.
 if(turns.some(turn=>turn.execution_id===submission.id))return true;
 if(submission.serverDiscovered)return false;
 return turns.slice(submission.base).some(turn=>!turn.execution_id&&turn.user===submission.user);
}
export function readPending(conversation:string):PendingSubmission[] {
 try {const data=JSON.parse(sessionStorage.getItem(`catalog-pending:${conversation}`)??'[]');return Array.isArray(data)?data.filter(item=>item&&typeof item.id==='string'&&item.conversation===conversation&&typeof item.user==='string'&&Number.isInteger(item.base)&&Array.isArray(item.attachments)):[];}catch{return [];}
}
export function writePending(conversation:string,items:PendingSubmission[]) {try{if(items.length)sessionStorage.setItem(`catalog-pending:${conversation}`,JSON.stringify(items));else sessionStorage.removeItem(`catalog-pending:${conversation}`);}catch{}}
