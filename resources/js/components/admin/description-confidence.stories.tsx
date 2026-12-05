import { useState } from 'react';
import type { Meta, StoryObj } from '@storybook/react-vite';
import { DescriptionConfidence, DescriptionReviewContent, type DescriptionReview, type ClaimAssessment } from './description-confidence';
import { Button } from '@/components/ui/button';
import '../../../css/admin.css';

const draft = 'Корпус подходит для сборки рабочего компьютера. Поддерживает кулер высотой до 180 мм. Передние разъёмы позволяют подключать периферию без доступа к задней панели.';
const assessment: ClaimAssessment = {version:1,state:'current',text:draft,claims:[
    {text:'Корпус подходит для сборки рабочего компьютера.',status:'confirmed',reason:'Назначение соответствует материалам.',matched:true,evidence:[]},
    {text:'до 180 мм',status:'contradicted',reason:'В спецификации указан предел 165 мм. Более высокий кулер может не поместиться.',matched:true,evidence:[{id:'manufacturer',url:'https://example.org/specification',quote:'Максимальная высота процессорного кулера: 165 мм.'}]},
    {text:'Передние разъёмы позволяют подключать периферию без доступа к задней панели.',status:'needs_review',reason:'Расположение разъёмов указано только в непроверенном материале поставщика.',matched:true,evidence:[]},
]};
const meta = {title:'Admin/Description review',component:DescriptionConfidence, args:{draft,assessment}} satisfies Meta<typeof DescriptionConfidence>;
export default meta;
type Story = StoryObj<typeof meta>;
export const SidePanel: Story = {render:args=>{
    const [review,setReview]=useState<DescriptionReview|null>(null);
    return <div className="grid min-h-[520px] grid-cols-1 overflow-hidden rounded-xl border bg-card lg:grid-cols-[minmax(0,1fr)_360px]"><div className="p-6"><h2 className="mb-4 text-sm font-medium">Черновик описания</h2><DescriptionConfidence {...args} onReview={setReview}/></div><aside className="border-l"><header className="flex items-center justify-between border-b p-5"><h2 className="text-sm font-medium">Проверка описания</h2>{review&&<Button variant="ghost" onClick={()=>setReview(null)}>Закрыть</Button>}</header>{review?<DescriptionReviewContent review={review}/>:<p className="p-5 text-sm leading-5 text-muted-foreground">Выберите подчёркнутый фрагмент в тексте.</p>}</aside></div>;
}};
export const MobileSheet: Story = {parameters:{viewport:{defaultViewport:'mobile1'}}};
export const Legacy: Story = {args:{assessment:null,uncertain:['до 180 мм']}};
export const Unknown: Story = {args:{assessment:null,uncertain:[]}};
export const Stale: Story = {args:{draft:draft+' Изменено редактором.'}};
