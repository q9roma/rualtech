import { useId, type ReactNode } from 'react';
import { Link } from '@inertiajs/react';
import { ArrowLeftRight, ChevronRight, FileSpreadsheet, SlidersHorizontal, X } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { Label } from '@/components/ui/label';
import { SidebarMenu, SidebarMenuItem, SidebarMenuButton } from '@/components/ui/sidebar';
import { ScrollArea } from '@/components/ui/scroll-area';
import { PhotoCatalogFilter } from '@/components/admin/photo-catalog-filter';
import { priceOutcomes, priceOutcomeCounts, priceSelection, type PriceFileReference } from '@/lib/catalog-price-review';

type Anomaly = {key:string; label:string; count:number};
const number = (value:number|undefined) => value == null ? '—' : value.toLocaleString('ru-RU');
const date = (value?:string|null) => value ? value.split('-').reverse().join('.') : 'Дата не указана';

/** File identity belongs to the whole workspace, not a second navigation column. */
export function PriceReviewSources({current,baseline,variant='inline',onlyCurrent=false}:{current:PriceFileReference;baseline?:PriceFileReference|null;missing?:number;appeared?:number;variant?:'inline'|'cards';onlyCurrent?:boolean}) {
    if (variant==='cards') return <div className="price-file-cards admin-type" aria-label="Сравниваемые файлы">{[{label:'Новый прайс',file:current},...(!onlyCurrent?[{label:'Предыдущий применённый',file:baseline}]:[])].map(({label,file})=><div className="price-file-card" key={label}><FileSpreadsheet className="size-4 shrink-0 text-muted-foreground" aria-hidden="true"/><div><span data-admin-text="meta">{label}{file ? ` · ${date(file.price_date)}` : ''}</span><span data-admin-text="heading">{file?.name || 'Нет предыдущего прайса для сравнения'}</span></div></div>)}</div>;
    return <div className="price-files admin-type" aria-label="Сравниваемые файлы">
        <FileSpreadsheet className="size-5 shrink-0 text-muted-foreground" aria-hidden="true"/>
        <div className="price-file-entry"><span data-admin-text="meta">Новый прайс · {date(current.price_date)}</span><span data-admin-text="heading">{current.name}</span></div>
        <ArrowLeftRight className="price-files-arrow size-4 text-muted-foreground" aria-hidden="true"/>
        <div className="price-file-entry"><span data-admin-text="meta">Предыдущий применённый{baseline ? ` · ${date(baseline.price_date)}` : ''}</span><span data-admin-text="body">{baseline?.name || 'Нет предыдущего прайса для сравнения'}</span></div>
    </div>;
}

function OutcomeLabel({label,tone}:{label:string;tone?:string}) {
    return <span className="price-outcome-label">{tone && <span aria-hidden="true" className={`size-2 shrink-0 rounded-full ${tone}`}/>}<span>{label}</span></span>;
}

export function PriceReviewFilters({categories,category='',subcategory='',operation='',membership='',anomaly='',counts,anomalies=[],hasBaseline,missing=0,appeared=0,onChange,children,hasSearch=false,results,baseline,current}:{categories:{id:number;name:string;parentId:number|null}[];category?:string;subcategory?:string;operation?:string;membership?:string;anomaly?:string;counts:Record<string,number>;anomalies?:Anomaly[];hasBaseline:boolean;missing?:number;appeared?:number;onChange:(changes:Record<string,string>)=>void;children?:ReactNode;hasSearch?:boolean;results?:ReactNode;baseline?:PriceFileReference|null;current?:PriceFileReference}) {
    const checks = anomalies.filter(item=>item.key !== 'missing' && item.count > 0);
    const categoryName = category === '0' ? 'Без категории' : categories.find(item=>String(item.id)===(subcategory||category))?.name;
    const specialView = !!membership || !!anomaly;
    const composition = membership || (anomaly === 'missing' ? 'missing' : '');
    const filterId = useId();
    const activeCheck = checks.find(item=>item.key===anomaly);
    const activeLabel = composition==='missing' ? 'Нет в новом прайсе' : composition==='appeared' ? 'Появились в новом прайсе' : activeCheck?.label;
    const outcomes = [{key:'',label:'Все строки',tone:''},...priceOutcomes];
    const customSelection = specialView || !outcomes.some(item=>item.key===operation);
    return <div className="price-comparison-layout admin-type">
        <aside className="price-comparison-sidebar">
            <ScrollArea className="price-outcome-scroll" viewportProps={{className:'price-outcome-viewport',tabIndex:0,'aria-label':'Навигация сравнения'}}>
                <nav aria-label="Результат обработки строк нового прайса">
                    <SidebarMenu>{outcomes.map(item=><SidebarMenuItem key={item.key}><SidebarMenuButton type="button" isActive={!customSelection && item.key===operation} aria-current={!customSelection && item.key===operation ? 'true' : undefined} onClick={()=>onChange(priceSelection('outcome',item.key))} className="price-outcome-button">
                        <OutcomeLabel label={item.label} tone={item.tone}/><span className="ml-auto shrink-0 text-muted-foreground tabular-nums">{number(counts[item.key||'all']||0)}</span>
                    </SidebarMenuButton></SidebarMenuItem>)}</SidebarMenu>
                </nav>
                {[{label:'Новый прайс',file:current,empty:'Файл не указан'},{label:'Предыдущий применённый',file:baseline,empty:'Нет предыдущего прайса для сравнения'}].map(({label,file,empty})=><div className="price-sidebar-file" key={label}><FileSpreadsheet className="size-4 shrink-0 text-muted-foreground" aria-hidden="true"/><div><span data-admin-text="meta">{label}</span><span data-admin-text="body">{file?.name || empty}</span></div></div>)}
            </ScrollArea>
        </aside>
        <section className="price-comparison-main" aria-label={activeLabel || outcomes.find(item=>item.key===operation)?.label || 'Отфильтрованные строки прайса'}>
        <div className="price-table-controls">
        <div className="price-table-toolbar">
            <div className="price-table-search">{children}</div>
            <PhotoCatalogFilter categories={categories} category={category} subcategory={subcategory} onChange={(category,subcategory)=>onChange({category,subcategory})}/>
            {(hasBaseline || checks.length>0) && <Popover>
                <PopoverTrigger asChild><Button variant="outline" aria-label="Фильтры состава файлов и проверок"><SlidersHorizontal className="size-4"/>Фильтры{specialView&&<span className="size-2 rounded-full bg-primary" aria-label="Есть активный фильтр"/>}</Button></PopoverTrigger>
                <PopoverContent align="end" className="price-comparison-filter-popover">
                    {hasBaseline && <div className="price-comparison-filter-field"><Label htmlFor={filterId+'-composition'}>Состав файлов</Label><Select value={composition || 'all'} onValueChange={value=>onChange(priceSelection('membership',value==='all'?'':value))}>
                        <SelectTrigger id={filterId+'-composition'} aria-label="Состав файлов"><SelectValue/></SelectTrigger>
                        <SelectContent position="popper"><SelectItem value="all">Все строки нового прайса</SelectItem><SelectItem value="appeared">Появились в новом · {number(appeared)} строк</SelectItem><SelectItem value="missing">Только в предыдущем · {number(missing)} строк</SelectItem></SelectContent>
                    </Select></div>}
                    {checks.length>0 && <div className="price-comparison-filter-field"><Label htmlFor={filterId+'-check'}>Проверки данных</Label><Select value={anomaly && anomaly !== 'missing' ? anomaly : 'all'} onValueChange={value=>onChange(priceSelection('anomaly',value==='all'?'':value))}>
                        <SelectTrigger id={filterId+'-check'} aria-label="Проверки данных"><SelectValue/></SelectTrigger>
                        <SelectContent position="popper"><SelectItem value="all">Без фильтра по проверкам</SelectItem>{checks.map(item=><SelectItem key={item.key} value={item.key}>{item.label} · {number(item.count)}</SelectItem>)}</SelectContent>
                    </Select></div>}
                </PopoverContent>
            </Popover>}
            {(operation || specialView || category || hasSearch) && <Button variant="ghost" className="price-filter-reset" onClick={()=>onChange(priceSelection('membership',''))}>Сбросить</Button>}
        </div>
        {(categoryName || activeLabel) && <div className="price-active-filters">
            {categoryName && <Button variant="secondary" size="sm" onClick={()=>onChange({category:'',subcategory:''})}>{categoryName}<X className="size-3"/><span className="sr-only">Снять фильтр категории</span></Button>}
            {activeLabel && <Button variant="secondary" size="sm" onClick={()=>onChange(priceSelection('membership',''))}>{activeLabel}<X className="size-3"/><span className="sr-only">Снять фильтр строк</span></Button>}
            {composition==='missing' && <span data-admin-text="meta">Цены и остатки — из предыдущего прайса.</span>}
        </div>}
        </div>
        {results}
        </section>
    </div>;
}

/** Same outcome names and colours as the comparison. Never sum rows and products. */
export function PriceApplyPlan({id,summary,anomalies=[]}:{id:string;summary:Record<string,number>;anomalies?:Anomaly[]}) {
    const counts = priceOutcomeCounts(summary);
    const checks = anomalies.filter(item=>item.key !== 'missing' && item.count > 0);
    const descriptions:Record<string,string> = {updated:'Обновление цен и остатков',created_drafts:'Будут созданы черновики',existing_untouched:'Цена и остатки совпадают',skipped:'Правила отбора и ошибки'};
    return <div className="price-application admin-type">
        <header className="price-section-heading"><div><h2 data-admin-text="panel-title">Итог сравнения</h2><p data-admin-text="meta">Строки нового прайса</p></div><Button asChild variant="outline" size="sm"><Link href={`/admin/catalog-prices/${id}?section=compare`}>Открыть сравнение</Link></Button></header>
        <div className="price-outcome-overview" aria-label="Результат обработки строк нового прайса">{priceOutcomes.map(item=><Link key={item.key} className="price-outcome-total" href={`/admin/catalog-prices/${id}?section=compare&operation=${item.key}`}>
            <span data-admin-text="heading"><OutcomeLabel label={item.label} tone={item.tone}/></span>
            <span className="price-outcome-number">{number(counts[item.key])}<span data-admin-text="meta">строк</span></span>
            <span data-admin-text="meta">{descriptions[item.key]}</span>
        </Link>)}</div>
        <div className="price-application-details">
            <section className="price-impact" aria-labelledby="price-impact-heading">
                <h2 id="price-impact-heading" data-admin-text="heading">Изменения в каталоге</h2>
                <dl className="price-impact-list">
                    <div><dt><span data-admin-text="body">Опубликованные товары с изменениями</span><span data-admin-text="meta">Цены и остатки, включая обнуление</span></dt><dd data-admin-text="heading">{number(summary.storefront_changed)} <span>товаров</span></dd></div>
                    <div><dt><span data-admin-text="body">Обнуление остатков</span><span data-admin-text="meta">Товары вне нового прайса, без удаления</span></dt><dd data-admin-text="heading">{number(summary.stock_cleared_missing)} <span>товаров</span></dd></div>
                </dl>
            </section>
            <section className="price-checks" aria-labelledby="price-checks-heading">
                <h2 id="price-checks-heading" data-admin-text="heading">Требует внимания</h2>
                {checks.length ? <ul>{checks.map(item=><li key={item.key}><Link className="price-check-link" href={`/admin/catalog-prices/${id}?section=compare&anomaly=${item.key}`}><span data-admin-text="body">{item.label}</span><span className="price-check-count" data-admin-text="body">{number(item.count)}<ChevronRight className="size-4 text-muted-foreground" aria-hidden="true"/></span></Link></li>)}</ul> : <p data-admin-text="meta" className="price-checks-empty">Замечаний к данным нет</p>}
            </section>
        </div>
    </div>;
}
