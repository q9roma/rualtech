import { Link, useForm } from '@inertiajs/react';
import AdminLayout from '@/layouts/admin-layout';
import { Button } from '@/components/ui/button';
import { PhotoQueueContent, type PhotoQueueProps } from './PhotoQueue';

export default function ChatPricePhotos({upload,productCount,photoQueue}:{upload:{id:string;name:string;conversation_id:string|null};productCount:number;photoQueue:PhotoQueueProps}) {
    const form=useForm({confirmed:true});
    return <AdminLayout title="Фотографии прайса" actions={<Button variant="outline" asChild><Link href="/admin/catalog-prices">К прайсам</Link></Button>}>
        <div className="space-y-6">
            <section className="space-y-3 text-sm" aria-label="Добавление фотографий после применения прайса">
                <h2 className="break-words font-medium">{upload.name}</h2>
                <p className="text-[var(--admin-text-prose-color)]">Прайс применён. Поиск фотографий доступен для созданных и обновлённых им товаров, в том числе уже опубликованных. Повторно применять прайс не нужно. Назначенные фотографии сохранятся.</p>
                <div className="flex flex-wrap gap-2">
                    <Button disabled={form.processing||!productCount} onClick={()=>form.post(`/admin/catalog-prices/${upload.id}/photos`,{preserveScroll:true})}>{form.processing?'Запускаем…':`Найти фотографии · ${productCount}`}</Button>
                    {upload.conversation_id&&<Button variant="outline" asChild><Link href={`/admin/assistant?conversation_id=${upload.conversation_id}&import_id=${upload.id}`}>Открыть чат</Link></Button>}
                </div>
                {!productCount&&<p className="text-muted-foreground">В этом прайсе нет созданных или обновлённых товаров для поиска фотографий.</p>}
                {Object.values(form.errors).map(error=><p key={error} role="alert" className="text-destructive">{error}</p>)}
            </section>
            <PhotoQueueContent {...photoQueue} uploadId={upload.id} baseUrl={`/admin/catalog-prices/${upload.id}`} embedded/>
        </div>
    </AdminLayout>;
}
