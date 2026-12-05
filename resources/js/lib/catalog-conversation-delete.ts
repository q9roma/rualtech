type DeletedConversationPayload = {conversationId:string;turns:unknown[];conversations:{id:string}[]};
export async function requestConversationDeletion<T extends DeletedConversationPayload>(remove:(url:string,body:{conversation_id:string})=>Promise<T|{pending:true;message:string}>,id:string,active:string,options:{onPending?:(message:string)=>void;pause?:()=>Promise<void>;attempts?:number}={}):Promise<T> {
 for(let attempt=0;attempt<(options.attempts??80);attempt++){
  const data=await remove('/admin/assistant/conversations/'+encodeURIComponent(id),{conversation_id:active});
  if(data&&'pending' in data&&data.pending){options.onPending?.(data.message);await (options.pause?.()??new Promise(resolve=>setTimeout(resolve,1500)));continue;}
  const result=data as T;
  if(!result||!Array.isArray(result.turns)||!Array.isArray(result.conversations)||!result.conversationId||result.conversationId===id||result.conversations.some(item=>item.id===id))throw new Error('Deletion was not confirmed');
  return result;
 }
 throw {response:{status:409,data:{message:'Обработка прайса ещё не завершена. Диалог пока сохранён. Повторите удаление после завершения обработки.'}}};
}
export function conversationDeletionError(error:unknown):string {
 const response=(error as {response?:{status?:number;data?:{message?:unknown}}})?.response;
 if(response?.status===409){const message=response.data?.message;return typeof message==='string'&&message.trim()?message:'Диалог сейчас нельзя удалить. Обновите состояние и повторите попытку.';}
 if(response?.status===404)return 'Диалог уже удалён или недоступен. Обновите список диалогов.';
 if(response?.status===401||response?.status===419)return 'Сессия истекла. Войдите в админку снова.';
 return 'Не удалось подтвердить удаление диалога. Обновите список перед повторной попыткой.';
}
