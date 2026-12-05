import { useEffect, useRef, useState, type FormEvent } from 'react';
import { Link } from '@inertiajs/react';
import axios from 'axios';
import AdminLayout from '@/layouts/admin-layout';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';

type Result = { id:number; url:string; name:string; sku:string|null; price:string|null; currency:string|null; availability:string|null; stock_free:string|null; stock_transit:string|null; is_active:boolean; matched:string[]; missing:string[]; evidence:{term:string;label:string;value:string}[] };
type Response = {mode:string;terms:string[];ignored:string[];notice:string;needs_refinement:boolean;limited:boolean;results:Result[]};
export default function ProductFinder() {
    const [query,setQuery]=useState('');
    const [submitted,setSubmitted]=useState('');
    const [result,setResult]=useState<Response|null>(null);
    const [busy,setBusy]=useState(false);
    const [error,setError]=useState('');
    const request=useRef<AbortController|null>(null);
    useEffect(()=>()=>request.current?.abort(),[]);
    async function search(event:FormEvent) {
        event.preventDefault(); request.current?.abort();
        const controller=new AbortController(); request.current=controller;
        setBusy(true);setError('');setResult(null);setSubmitted(query);
        try {
            const response=await axios.post<Response>('/admin/product-finder/results',{query},{signal:controller.signal,timeout:30000,headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'}});
            if(!response.data || !Array.isArray(response.data.results)) throw new Error('Invalid response');
            setResult(response.data);
        } catch(failure) {
            if(axios.isCancel(failure))return;
            const status=axios.isAxiosError(failure)?failure.response?.status:undefined;
            setError(status===422?'Введите запрос от 2 до 200 символов.':status===429?'Слишком много запросов. Подождите минуту.':status===403?'Нет доступа к поиску товаров.':status===419||status===401?'Сессия истекла. Войдите в админку и повторите.':'Не удалось выполнить поиск. Проверьте соединение и повторите.');
        } finally {if(request.current===controller)setBusy(false);}
    }
    return <AdminLayout title="Поиск товаров по описанию" back={{href:'/admin/products',label:'К товарам'}}>
        <section className="admin-form-section space-y-4">
            <Badge variant="outline">ИИ не подключён · базовый поиск</Badge>
            <p className="text-sm text-muted-foreground">Ищем буквальные фрагменты в названии, артикуле, бренде, категории и характеристиках. Назначение, синонимы и совместимость не определяются. Можно уточнить запрос конкретными словами из карточки.</p>
            <form onSubmit={search} className="space-y-3" aria-busy={busy}>
                <Label htmlFor="product-finder-query">Что найти в каталоге?</Label>
                <Textarea id="product-finder-query" rows={3} maxLength={200} required minLength={2} value={query} onChange={e=>setQuery(e.target.value)} placeholder="Например: компактный компьютер для офиса с 16 ГБ памяти" aria-describedby="product-finder-hint"/>
                <p id="product-finder-hint" className="text-xs text-muted-foreground">До 200 символов и 12 ключевых слов. Цена и наличие в выдаче — сохранённые данные каталога, а не проверка поставщика в реальном времени.</p>
                <Button type="submit" disabled={busy||query.trim().length<2}>{busy?'Ищем…':'Найти товары'}</Button>
            </form>
            {error&&<p role="alert" className="admin-error">{error}</p>}
        </section>
        {result&&<section className="mt-5 space-y-4" aria-label="Результаты поиска">
            <div role="status" className="space-y-2"><h2 className="font-medium">Результаты для «{submitted}»</h2><p className="text-sm text-muted-foreground">{result.notice}</p>
                {!!result.terms.length&&<p className="text-sm">Ищем: {result.terms.join(', ')}.</p>}
                {!!result.ignored.length&&<p className="text-xs text-muted-foreground">Пропущены служебные слова: {result.ignored.join(', ')}.</p>}
                {query!==submitted&&<p className="text-sm">Запрос изменён. Нажмите «Найти товары», чтобы обновить результаты.</p>}
                {!result.results.length&&<p>{result.needs_refinement?'Уточните запрос по подсказке выше.':'Совпадений нет. Попробуйте название, артикул или конкретную характеристику.'}</p>}
                {result.limited&&<p className="text-sm">Выдача ограничена: проверяем первые 250 кандидатов и показываем до 20 совпадений. Уточните запрос для более полного поиска.</p>}
            </div>
            {result.results.map(product=><article key={product.id} className="rounded-xl border bg-card p-4 space-y-3">
                <div className="flex flex-wrap items-start justify-between gap-3"><div><Link className="font-medium underline underline-offset-4" href={product.url}>{product.name}</Link><p className="text-xs text-muted-foreground">№ {product.id}{product.sku?` · ${product.sku}`:''}</p></div><Badge variant="outline">{product.is_active?'Опубликован':'Черновик'}</Badge></div>
                <dl className="grid gap-2 text-sm sm:grid-cols-3"><div><dt className="text-muted-foreground">Цена</dt><dd>{product.price!==null&&Number(product.price)>0?`${Number(product.price).toLocaleString('ru-RU')} ${product.currency||'валюта не указана'}`:'По запросу'}</dd></div><div><dt className="text-muted-foreground">Наличие в карточке</dt><dd>{product.availability||'Не указано'}</dd></div><div><dt className="text-muted-foreground">Остатки</dt><dd>Свободно: {product.stock_free??'не указано'} · В пути: {product.stock_transit??'не указано'}</dd></div></dl>
                <p className="text-sm font-medium">Буквальные совпадения: {product.matched.length} из {result.terms.length}</p>
                <ul className="space-y-1 text-sm">{product.evidence.map((item,index)=><li key={index} className="break-words">«{item.term}» → {item.label}: {item.value}</li>)}</ul>
                {!!product.missing.length&&<p className="text-sm text-muted-foreground">Не найдены: {product.missing.join(', ')}. Соответствие этим условиям не подтверждено.</p>}
            </article>)}
        </section>}
    </AdminLayout>;
}
