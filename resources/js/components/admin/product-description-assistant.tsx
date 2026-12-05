import { useEffect, useId, useRef, useState } from 'react';
import axios from 'axios';
import { Bot } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Badge } from '@/components/ui/badge';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import type { Specification } from './product-content-fields';
import { CatalogApiUsage, type ApiUsage } from './catalog-api-usage';
import { DescriptionConfidence, descriptionNotice, type ClaimAssessment } from './description-confidence';

type DraftResponse = { status: 'ready' | 'insufficient_data'; draft: string; mode: 'demo' | 'ai'; notice: string; missing: string[]; assessment?: ClaimAssessment | null; confidence?: number | null; uncertain?: string[]; api_usage?: ApiUsage; answered_at?: string };
function replyClock(iso?: string): string | null {
    if (!iso) return null;
    const date = new Date(iso); if (Number.isNaN(date.getTime())) return null;
    return date.toLocaleTimeString('ru-RU', { hour: '2-digit', minute: '2-digit', hour12: false });
}
export type PendingDescriptionDraft = {draft: string; mode: 'ai' | 'demo'; notice: string; product_id: number; facts: {name: string; brand: string; specifications: Specification[]}; assessment?: ClaimAssessment | null; confidence?: number | null; uncertain?: string[]};
type Props = { initialDraft?: PendingDescriptionDraft | null; configuredMode: 'ai' | 'demo'; productId?: number; name: string; brand: string; specifications: Specification[]; disabled?: boolean; onApply: (draft: string) => void };

export function ProductDescriptionAssistant({ initialDraft, configuredMode, productId, name, brand, specifications, disabled, onApply }: Props) {
    const id = useId();
    const [result, setResult] = useState<DraftResponse | null>(initialDraft ? {status:'ready',draft:initialDraft.draft,mode:initialDraft.mode,notice:initialDraft.notice,missing:[],assessment:initialDraft.assessment,confidence:initialDraft.confidence ?? null,uncertain:initialDraft.uncertain ?? []} : null);
    const [draft, setDraft] = useState(initialDraft?.draft ?? '');
    const [source, setSource] = useState(initialDraft ? JSON.stringify({product_id:initialDraft.product_id,...initialDraft.facts}) : '');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [usage, setUsage] = useState<ApiUsage>();
    const [applied, setApplied] = useState(false);
    const request = useRef<AbortController | null>(null);
    const facts = JSON.stringify({ product_id: productId, name, brand, specifications });
    const stale = !!result && source !== facts;
    useEffect(() => () => request.current?.abort(), []);

    async function prepare(mode: 'auto' | 'demo' = 'auto') {
        request.current?.abort();
        const controller = new AbortController();
        request.current = controller;
        setBusy(true); setError(''); setApplied(false); setUsage(undefined);
        try {
            const { data } = await axios.post<DraftResponse>('/admin/products/description-draft', {...JSON.parse(facts), mode}, {
                signal: controller.signal, timeout: 80000, headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            if (!data || !['ready', 'insufficient_data'].includes(data.status) || typeof data.draft !== 'string') throw new Error('Invalid response');
            setResult(data); setDraft(data.draft); setSource(facts); setUsage(data.api_usage);
        } catch (failure) {
            if (axios.isCancel(failure)) return;
            setUsage(axios.isAxiosError<{api_usage?: ApiUsage}>(failure) ? failure.response?.data?.api_usage : undefined);
            const status = axios.isAxiosError(failure) ? failure.response?.status : undefined;
            const serverMessage = axios.isAxiosError<{message?: string}>(failure) ? failure.response?.data?.message : undefined;
            const errors = axios.isAxiosError<{ errors?: Record<string, string[]> }>(failure) ? failure.response?.data?.errors : undefined;
            setError(status === 503 && typeof serverMessage === 'string' ? serverMessage : status === 422 && errors ? Object.values(errors).flat().join(' ') : status === 403 ? 'Нет доступа к подготовке описания.' : status === 419 || status === 401 ? 'Сессия истекла. Откройте вход в админку в другой вкладке и повторите.' : status === 429 ? 'Слишком много запросов. Подождите минуту и повторите.' : 'Не удалось подготовить черновик. Проверьте соединение и повторите.');
        } finally {
            if (request.current === controller) setBusy(false);
        }
    }

    const clock = replyClock(result?.answered_at);
    return <div className="mt-3 space-y-3 rounded-lg border bg-muted/20 p-4" aria-busy={busy}>
        <div className="flex flex-wrap items-center justify-between gap-2"><h3 className="flex min-w-0 items-center gap-2 text-sm font-medium"><Bot className="size-4 shrink-0" aria-hidden="true"/>Помощник описания{clock && <time dateTime={result?.answered_at} className="text-xs font-normal text-muted-foreground tabular-nums">{clock}</time>}</h3><Badge variant="outline">{configuredMode === 'ai' ? 'REG.ru · DeepSeek' : 'ИИ не подключён'}</Badge></div>
        <p className="text-sm text-muted-foreground">{configuredMode === 'ai' ? 'Название, бренд и характеристики будут отправлены в REG.ru для подготовки и отдельной проверки черновика ИИ.' : 'Шаблонный черновик из текущего названия, бренда и характеристик.'} Не добавляйте отсутствующие сведения: непроверенные материалы допустимы, но требуют проверки редактором.</p>
        <Button type="button" variant="outline" disabled={busy || disabled} onClick={() => prepare()}>{busy ? 'Подготавливаем…' : result?.status === 'ready' ? 'Подготовить заново' : 'Подготовить описание'}</Button>
        {configuredMode === 'ai' && <Button type="button" variant="ghost" disabled={busy || disabled} onClick={() => prepare('demo')}>Шаблон без ИИ</Button>}
        {result?.mode === 'demo' && configuredMode === 'ai' && <p className="text-sm font-medium">Использован шаблон без обращения к ИИ.</p>}
        {result?.status === 'ready' && <p className="text-xs text-muted-foreground">Повторная подготовка заменит текст черновика.</p>}
        {error && <p role="alert" className="admin-error">{error}</p>}
        <div aria-live="polite">
            {result && <p className="text-xs text-muted-foreground">{descriptionNotice(result.notice)}</p>}
            {result?.status === 'insufficient_data' && <div className="mt-2 text-sm"><p className="font-medium">Недостаточно данных</p><ul className="list-inside list-disc">{result.missing.map(item => <li key={item}>{item}</li>)}</ul></div>}
            {stale && <p className="mt-2 text-sm text-amber-700 dark:text-amber-400">Данные товара изменились. Подготовьте черновик заново перед применением.</p>}
            {applied && <p className="mt-2 text-sm">Черновик перенесён в описание. Нажмите «Сохранить», чтобы сохранить товар.</p>}
        </div>
        {result?.status === 'ready' && <div className="space-y-2">
            <DescriptionConfidence outdated={stale} confidence={result.confidence} assessment={result.assessment} uncertain={result.uncertain} originalText={result.draft} draft={draft}/>
            <Label htmlFor={id}>Черновик описания</Label>
            <Textarea id={id} rows={7} value={draft} maxLength={20000} disabled={busy || disabled} onChange={event => {setDraft(event.target.value); setApplied(false);}} aria-describedby={id+'-hint'}/>
            <p id={id+'-hint'} className="text-xs text-muted-foreground">Применение заменит текст поля «Описание» обычным текстом без служебных пометок. До сохранения товара изменения остаются только в форме.</p>
            <Button type="button" variant="secondary" disabled={busy || disabled || stale || !draft.trim()} onClick={() => {onApply(draft); setApplied(true);}}>Применить в описание</Button>
        </div>}
        <CatalogApiUsage usage={usage}/>
    </div>;
}
