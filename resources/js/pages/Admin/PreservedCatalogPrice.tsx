import AdminLayout from '@/layouts/admin-layout';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { router } from '@inertiajs/react';
import { useState } from 'react';
import { Download, MessageSquarePlus } from 'lucide-react';

type Upload={id:string;name:string;status:string;price_date:string|null;applied:boolean;archived:boolean;has_file:boolean;summary:Record<string,unknown>|null};
export default function PreservedCatalogPrice({upload}:{upload:Upload}){
    const [opening,setOpening]=useState(false);
    const labels:Record<string,string>={uploading:'Ожидает загрузки',preparing:'Обрабатывается',queued:'Ожидает обработки',mapping:'Нужно определить колонки',uploaded:'Файл разобран',ready:'Изменения готовы к проверке',applying:'Изменения применяются',completed:'Изменения применены',failed:'Ошибка обработки',cancel_requested:'Отмена обработки',cancelled:'Обработка отменена'};
    const applied=upload.applied;
    return <AdminLayout title="Сохранённый прайс" back={{href:'/admin/catalog-prices',label:'К прайсам'}}>
        <Card className="mx-auto w-full max-w-3xl shadow-none"><CardHeader><CardTitle className="break-words text-base leading-6">{upload.name}</CardTitle></CardHeader><CardContent className="space-y-4 text-sm leading-5">
            <p>{applied?'Диалог удалён. Применённый прайс и его результаты сохранены в разделе обновления прайсов.':'У этого сохранённого файла нет связанного диалога. Изменения из него ещё не применены.'}</p>
            <dl className="grid grid-cols-[auto_minmax(0,1fr)] gap-x-6 gap-y-2"><dt className="text-muted-foreground">Состояние</dt><dd>{labels[upload.status]??'Сохранён'}{upload.archived?' · в архиве':''}</dd><dt className="text-muted-foreground">Дата прайса</dt><dd>{upload.price_date?.split('-').reverse().join('.')??'Не определена'}</dd></dl>
            <p className="text-[var(--admin-text-prose-color)]">{applied?'Цены, остатки и товары, изменённые этим прайсом, сохранены. Удаление переписки не отменяет применение.':upload.status==='applying'?'Применение продолжается независимо от переписки. Удаление диалога не отменяет изменения каталога.':'Удаление переписки не применяет прайс. Предпросмотр сам по себе не сохраняет товары, цены или остатки.'}</p>
            <div className="flex flex-wrap gap-2">{upload.status==='completed'&&<Button variant="outline" asChild><a href={`/admin/catalog-prices/${upload.id}?section=photos`} target="_blank" rel="noopener noreferrer">Добавить фотографии</a></Button>}{upload.status==='completed'&&<Button disabled={opening} onClick={()=>{setOpening(true);router.post(`/admin/catalog-prices/${upload.id}/reopen`,{},{onFinish:()=>setOpening(false)});}}><MessageSquarePlus/>{opening?'Открываю…':'Открыть в новом диалоге'}</Button>}{upload.has_file&&<Button variant="outline" asChild><a href={`/admin/catalog-prices/${upload.id}/source`}><Download/>Скачать исходный файл</a></Button>}</div>
        </CardContent></Card>
    </AdminLayout>;
}
