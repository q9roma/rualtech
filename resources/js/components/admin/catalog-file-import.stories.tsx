import { useState, type ComponentProps } from 'react';
import type { Meta, StoryObj } from '@storybook/react-vite';
import { ImportCard, ImportMessage, ImportBrands } from './catalog-file-import';
import '../../../css/admin.css';
import { ScrollArea } from '@/components/ui/scroll-area';

const meta = { title: 'Admin/Assistant file import', parameters: { layout: 'fullscreen' } } satisfies Meta;
export default meta;
type Story = StoryObj<typeof meta>;
type Import = ComponentProps<typeof ImportCard>['item'];
const file:Import = {
    id: 'demo', name: 'Прайс поставщика — ноябрь.xlsx', price_date: '2026-11-15', date_source: 'filename', status: 'uploaded',
    categories: [{name:'Мониторы',count:124},{name:'Ноутбуки',count:86},{name:'Комплектующие и аксессуары с длинным названием категории',count:32}],
    brands:['ASUS','Lenovo','Samsung'],selected:['Мониторы'],selected_brands:[], total:242, taxonomy:[{id:1,name:'Мониторы',section:'Компьютеры'}],
};
const preview:NonNullable<Import['preview']> = {summary:{created_drafts:12,updated:106,held:6,existing_untouched:4,stock_cleared_missing:2},details:[{row:2,name:'Монитор Samsung 27 дюймов с длинным названием модели',sku:'S27-DEMO',operation:'updated',changes:{price:{before:14000,after:13500},stock_free:{before:2,after:5}},issues:[]},{row:3,name:'Монитор без артикула',sku:'',operation:'held',changes:{},issues:['Не указан артикул']} ]};
function Example({status='uploaded',width=640,dark=false}:{status?:string;width?:number;dark?:boolean}) {
    const [item,setItem]=useState<Import>({...file,status,preview:status==='ready'||status==='completed'?preview:undefined,token:'demo',inspection:status==='mapping'?{sheets:[{name:'Прайс',columns:4,sample:[['Артикул','Название','Цена','Остаток'],['S27-DEMO','Монитор Samsung', '13500','5']]}]}:undefined});
    return <div className={dark?'dark admin-app-shell':'admin-app-shell'} style={{padding:24,background:'var(--background)',color:'var(--foreground)',minHeight:'100vh'}}><aside className="catalog-import-panel" style={{width,maxWidth:'100%',background:'var(--card)',border:'1px solid var(--border)',borderRadius:12}}><div className="catalog-import-panel-body"><div className="catalog-import-file-heading"><p>{file.name}</p></div><ImportMessage item={item} open={()=>{}} busy={false} submit={(action,body)=>{
        if(action==='selection'){const value=body as {categories:string[];brands:string[];price_date?:string};setItem({...item,status:'uploaded',selected:value.categories,selected_brands:value.brands,price_date:value.price_date??item.price_date,preview:undefined});}
        if(action==='preview')setItem({...item,status:'ready',preview});
        if(action==='apply')setItem({...item,status:'completed'});
    }}/></div></aside></div>;
}
export const Selection:Story={render:()=> <Example/>};
export const Review:Story={render:()=> <Example status="ready"/>};
export const Completed:Story={render:()=> <Example status="completed"/>};
export const UnknownFormat:Story={render:()=> <Example status="mapping"/>};
export const Narrow:Story={render:()=> <Example status="ready" width={280}/>};
export const Dark:Story={render:()=> <Example status="ready" dark/>};

export const ChatResults:Story={render:()=> <div className="admin-app-shell" style={{padding:24,background:'var(--card)'}}><div className="catalog-import-messages" style={{maxWidth:640}}>{['uploaded','ready','completed','mapping'].map(status=><ImportMessage key={status} item={{...file,status,preview:status==='ready'||status==='completed'?preview:undefined}} open={()=>{}}/>)}</div></div>};

function BrandExample({width=400,completed=false}:{width?:number;completed?:boolean}) {
    const [item,setItem]=useState<Import>({...file,status:completed?'completed':'uploaded',brands:['ASUS','Apple','Lenovo','Microsoft','Samsung','Бренд с очень длинным названием для проверки переноса',...Array.from({length:120},(_,index)=>`Тестовый бренд ${String(index+1).padStart(3,'0')}`)],selected_brands:['Microsoft','Samsung']});
    return <div className="admin-app-shell" style={{padding:24,background:'var(--background)'}}><div className="catalog-chat" style={{display:'block',width,maxWidth:'100%'}}><ScrollArea style={{height:560}} viewportProps={{tabIndex:0,'aria-label':'Настройки брендов'}}><div className="catalog-import-panel-body"><div className="catalog-import-file-heading"><p>{item.name}</p></div><ImportBrands item={item} busy={false} submit={(action,body)=>{if(action==='selection'){const next=body as {categories:string[];brands:string[]};setItem({...item,selected:next.categories,selected_brands:next.brands,status:'uploaded',preview:undefined,token:undefined});}}}/></div></ScrollArea></div></div>;
}
export const Brands:Story={render:()=> <BrandExample/>};
export const BrandsNarrow:Story={render:()=> <BrandExample width={280}/>};
export const BrandsCompleted:Story={render:()=> <BrandExample completed/>};

export const HorizontalRollback:Story={render:()=> <div className="admin-app-shell" style={{padding:24}}><div className="catalog-chat" style={{display:'block',maxWidth:700,padding:24}}><div className="catalog-import-message"><ImportCard item={file} busy={false} submit={()=>{}} layout="horizontal"/></div></div></div>};

function AiMappingExample({width=640}:{width?:number}) {
    const [item,setItem]=useState<Import>({...file,status:'mapping',mapping_report:{explanation:'Найдены название, артикул производителя и два варианта цены. Нужны уточнения перед расчётом.',questions:['Какую цену использовать: с НДС или без НДС?','Суммировать свободные остатки складов Москва и Ворсино?']},inspection:{sheets:[]}});
    return <div className="admin-app-shell" style={{padding:24,background:'var(--background)'}}><div className="catalog-import-panel-body" style={{width,maxWidth:'100%',background:'var(--card)'}}><ImportCard item={item} busy={false} submit={()=>setItem({...item,status:'uploaded',mapping_report:{explanation:'Использую цену с НДС и суммарный свободный остаток. Транзит учитывается отдельно.',rows:242,held:6}})}/></div></div>;
}
export const AiQuestions:Story={render:()=> <AiMappingExample/>};
export const AiQuestionsNarrow:Story={render:()=> <AiMappingExample width={280}/>};
