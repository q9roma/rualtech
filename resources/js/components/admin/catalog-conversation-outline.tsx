import { useEffect, useRef, useState } from 'react';
import axios from 'axios';



import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/components/ui/tooltip';

type Outline = {items:{turn:number;title:string}[];pending:boolean;failed:boolean};
export function CatalogConversationOutline({conversationId, revision, onNavigate}:{conversationId:string;revision:string;onNavigate:(turn:number)=>void}) {
    const [outline,setOutline]=useState<Outline>({items:[],pending:false,failed:false});
    const [loading,setLoading]=useState(false);
    const [touchTurn,setTouchTurn]=useState<number|null>(null);

    const touchPointer=useRef(false);
    useEffect(()=>{
        let disposed=false;let timer:ReturnType<typeof setTimeout>;
        const controller=new AbortController();
        async function update() {
            setLoading(true);
            try {
                const {data}=await axios.post<Outline>(`/admin/assistant/conversations/${conversationId}/outline`,{}, {signal:controller.signal,timeout:45000});
                if(disposed)return;
                setOutline(data);
                if(data.pending)timer=setTimeout(update,2500);
                else if(data.failed)timer=setTimeout(update,300000);
            } catch(error) {if(!disposed)setOutline(previous=>({...previous,failed:true,pending:false}));}
            finally {if(!disposed)setLoading(false);}
        }
        timer=setTimeout(update,1200);
        return ()=>{disposed=true;controller.abort();clearTimeout(timer);};
    },[conversationId,revision]);
    return <div className="catalog-outline"><TooltipProvider delayDuration={150}>
        <nav className="catalog-outline-rail" aria-label="Оглавление диалога">
            {outline.items.map(item=><Tooltip key={item.turn} open={touchTurn===item.turn?true:undefined} onOpenChange={open=>{if(!open)setTouchTurn(current=>current===item.turn?null:current);}}>
                <TooltipTrigger asChild><button type="button" className="catalog-outline-tick" aria-label={item.title}
                    onPointerDown={event=>{touchPointer.current=event.pointerType==='touch';}}
                    onKeyDown={()=>{touchPointer.current=false;}}
                    onBlur={()=>setTouchTurn(null)}
                    onClick={()=>{if(touchPointer.current&&touchTurn!==item.turn){setTouchTurn(item.turn);return;}setTouchTurn(null);onNavigate(item.turn);}}><span aria-hidden="true"/></button></TooltipTrigger>
                <TooltipContent side="right" sideOffset={8} collisionPadding={16} className="catalog-outline-tooltip">{item.title}{touchTurn===item.turn&&<span className="sr-only">. Коснитесь повторно для перехода</span>}</TooltipContent>
            </Tooltip>)}
        </nav>
        <span className="sr-only" role="status">{loading?'Обновляю оглавление':outline.failed?'Не удалось обновить оглавление. Сохранённые пункты доступны.':''}</span>
    </TooltipProvider></div>;
}
