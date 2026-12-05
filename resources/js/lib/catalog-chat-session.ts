/** Per-tab, per-conversation drafts survive reload without leaking across conversations. */
export type ChatDraft<T=unknown,Q=unknown> = {message:string;attachments:T[];quote:Q|null};
export function readChatDraft<T,Q>(conversation:string):ChatDraft<T,Q> {
    try {
        const value=JSON.parse(sessionStorage.getItem(`catalog-draft:${conversation}`)??'null');
        if(value&&typeof value.message==='string'&&Array.isArray(value.attachments))return {message:value.message.slice(0,1000),attachments:value.attachments.slice(0,1),quote:value.quote??null};
    }catch{}
    return {message:'',attachments:[],quote:null};
}
export function writeChatDraft(conversation:string,draft:ChatDraft) {
    try {
        if(draft.message||draft.attachments.length||draft.quote)sessionStorage.setItem(`catalog-draft:${conversation}`,JSON.stringify(draft));
        else sessionStorage.removeItem(`catalog-draft:${conversation}`);
    }catch{}
}

/** Only the latest navigation may select a chat; aborting a read never cancels a run. */
export class ChatNavigation {
    private current?:AbortController;
    begin(){this.current?.abort();return this.current=new AbortController();}
    owns(request:AbortController){return this.current===request&&!request.signal.aborted;}
    finish(request:AbortController){if(this.current===request)this.current=undefined;}
    dispose(){this.current?.abort();this.current=undefined;}
}
