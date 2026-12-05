import { useState, type ReactNode } from 'react';
import { ChevronDown, Globe2 } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { ScrollArea } from '@/components/ui/scroll-area';
import regLogo from '../../../images/api-providers/reg.svg?url&no-inline';
import deepseekLogo from '../../../images/api-providers/deepseek.ico?url&no-inline';
import yandexLogo from '../../../images/api-providers/yandex.png?url&no-inline';
import aliceLogo from '../../../images/api-providers/alice.svg?url&no-inline';
import tavilyLogo from '../../../images/api-providers/tavily.svg?url&no-inline';
import wikidataLogo from '../../../images/api-providers/wikidata.png?url&no-inline';

type ExchangeRate = {basis?:string;attribution_url?:string;attribution?:string;rate:number;effective_date:string;fetched_at:string;source:string};
type Pricing = { exchange_rate?: ExchangeRate; source: string; checked_at?: string; currency?: string; band?: string; basis?: string; input_per_million_rub?: number; output_per_million_rub?: number; cache_hit_per_million_usd?: number; cache_miss_per_million_usd?: number; output_per_million_usd?: number; per_successful_request_usd?: number; };
type Costs = { estimated_cost_rub: number | null; known_cost_rub: number; unconverted_cost_usd?: number; unconverted_usd_requests?: number; known_cost_usd?: number; usd_requests?: number; unpriced_requests?: number; unrecorded_turns?: number };
type UsageRow = { accounting_version?: number;
    service: string; tool: string; destination: string; model: string | null;
    requests: number; failed_requests: number; unpriced_requests: number;
    estimated_cost_rub: number | null; known_cost_rub: number;
    input_tokens: number; output_tokens: number; credits: number;
    unpriced_reasons?: string[];
    pricing?: Pricing[]; unconverted_cost_usd?: number; unconverted_usd_requests?: number; known_cost_usd?: number; usd_requests?: number; cache_hit_tokens?: number; cache_miss_tokens?: number; missing_usage_requests?: number;
};
export type ApiUsage = {
    unrecorded_turns?: number; unconverted_cost_usd?: number; unconverted_usd_requests?: number; known_cost_usd?: number; usd_requests?: number;
    rows: UsageRow[]; requests: number; failed_requests: number; unpriced_requests: number;
    estimated_cost_rub: number | null; known_cost_rub: number; currency: 'RUB';
};

const displayRates = (rates: Pricing[] = []) => {
    const key = (rate: Pricing) => JSON.stringify([rate.exchange_rate?.rate,rate.exchange_rate?.effective_date,rate.currency,rate.source,rate.checked_at,rate.band,rate.input_per_million_rub,rate.output_per_million_rub,rate.cache_hit_per_million_usd,rate.cache_miss_per_million_usd,rate.output_per_million_usd,rate.per_successful_request_usd]);
    return rates.filter((rate,index)=>rates.findIndex(other=>key(other)===key(rate))===index);
};
const services: Record<string, string> = { deepseek: 'DeepSeek', reg: 'REG.ru', yandex: 'Яндекс', alice: 'Алиса AI', tavily: 'Tavily', website: 'Сайт', wikidata: 'Wikidata' };
const logos: Record<string, string> = { reg: regLogo, deepseek: deepseekLogo, yandex: yandexLogo, alice: aliceLogo, tavily: tavilyLogo, wikidata: wikidataLogo };
const tools: Record<string, string> = { 'chat.completions': 'Ответ модели', 'web.search': 'Поиск', 'web.fetch': 'Чтение', 'image.search': 'Изображения', 'gen.search': 'Генеративный поиск', search: 'Поиск', extract: 'Чтение', read: 'Чтение', identity: 'Проверка' };
const money = (value: number) => value > 0 && value < 0.01 ? '< 0,01 ₽' : value.toLocaleString('ru-RU', { minimumFractionDigits: value >= 0.01 ? 2 : 0, maximumFractionDigits: 2 }) + ' ₽';
const usdMoney = (value: number) => value > 0 && value < 0.01 ? '< 0,01 USD' : value.toLocaleString('ru-RU', { minimumFractionDigits: value > 0 ? 2 : 0, maximumFractionDigits: 2 }) + ' USD';
const usdRate = (value: number) => value.toLocaleString('ru-RU', { maximumFractionDigits: 6 }) + ' USD';
const cost = (value: Costs, detailed = false) => {
    const remainingUsd=value.unconverted_cost_usd??value.known_cost_usd??0;
    const remainingRequests=value.unconverted_usd_requests??value.usd_requests??0;
    const amounts = [value.known_cost_rub > 0 ? money(value.known_cost_rub) : '', remainingRequests > 0 || remainingUsd > 0 ? usdMoney(remainingUsd) : ''].filter(Boolean);
    const partial = (value.unpriced_requests ?? 0) > 0 || (value.unrecorded_turns ?? 0) > 0;
    if (amounts.length) return (partial ? 'Частично ≈ ' : amounts.length===1 && (amounts[0].startsWith('<') || amounts[0]==='0 USD') ? '' : '≈ ') + amounts.join(' + ');
    return partial || value.estimated_cost_rub === null ? (detailed ? 'Стоимость не рассчитана' : 'Нет оценки') : '0 ₽';
};
const reasons: Record<string, string> = { missing_or_inconsistent_cache_usage: 'Нет полной согласованной разбивки входа по кешу', missing_model_tariff: 'Не задан тариф для этой модели', missing_tokens: 'Провайдер не вернул счетчики токенов', request_failed: 'Стоимость не подтверждена из-за ошибки запроса', missing_usage_or_tariff: 'Нет данных об использовании или тарифе', historical_token_coverage_unknown: 'Оценка по сохраненным токенам; полнота счетчиков не подтверждена' };
const marks = (row: UsageRow) => row.service === 'reg' && row.model?.toLowerCase().startsWith('deepseek') ? ['deepseek'] : [row.service];
const requests = (count: number) => `${count} ${count % 100 >= 11 && count % 100 <= 14 ? 'запросов' : count % 10 === 1 ? 'запрос' : count % 10 >= 2 && count % 10 <= 4 ? 'запроса' : 'запросов'}`;
/** Keep only each numeric amount and its currency together; labels and mixed totals may wrap. */
export function ApiMoneyText({value}:{value:string}) {
    const parts:ReactNode[]=[];let cursor=0;
    for(const match of value.matchAll(/(?:<\s+)?\d[\d\u00a0\u202f]*(?:[,.]\d+)?\s+(?:₽|USD)/g)) {
        const start=match.index!;
        if(start>cursor)parts.push(value.slice(cursor,start));
        parts.push(<span key={start} className="catalog-api-money">{match[0]}</span>);
        cursor=start+match[0].length;
    }
    if(cursor<value.length)parts.push(value.slice(cursor));
    return <>{parts}</>;
}
const incompleteText = (row: UsageRow) => row.unpriced_requests > 0
    ? `Итог неполный: без полной оценки — ${requests(row.unpriced_requests)}. ` + (row.unpriced_reasons?.length ? [...new Set(row.unpriced_reasons)].map(reason => reasons[reason] ?? 'Недостаточно данных для расчета').join('; ') + '.' : 'Причина в сохраненных данных не указана.')
    : '';

function ProviderMark({ service }: { service: string }) {
    const [failed, setFailed] = useState(false);
    return <span className={'catalog-api-mark' + (service === 'reg' ? ' catalog-api-mark-reg' : '')} aria-hidden="true">{logos[service] && !failed
        ? <img src={logos[service]} width={service === 'reg' ? 44 : 20} height={20} alt="" onError={() => setFailed(true)}/>
        : <Globe2 size={18}/>}</span>;
}

/** Server-only authorization: no usage payload is sent to non-administrator staff. */
export function CatalogApiUsage({ usage: recorded, scope = 'turn' }: { usage?: ApiUsage; scope?: 'turn' | 'conversation' }) {
    if (!recorded) return null;
    // Source reads stay in internal history. Keep all metered providers, including old Tavily calls.
    const rows = recorded.rows.filter(row => !['website', 'wikidata'].includes(row.service));
    const known = rows.reduce((sum, row) => sum + row.known_cost_rub, 0);
    const knownUsd = rows.reduce((sum, row) => sum + (row.known_cost_usd ?? 0), 0);
    const usdRequests = rows.reduce((sum, row) => sum + (row.usd_requests ?? 0), 0);
    const unconverted=rows.reduce((sum,row)=>sum+(row.unconverted_cost_usd??row.known_cost_usd??0),0);
    const unconvertedRequests=rows.reduce((sum,row)=>sum+(row.unconverted_usd_requests??row.usd_requests??0),0);
    const unpriced = rows.reduce((sum, row) => sum + row.unpriced_requests, 0);
    const incomplete = unpriced > 0 || (recorded.unrecorded_turns ?? 0) > 0;
    const period = scope === 'conversation' ? 'весь диалог' : 'этот ход';
    const usage = { ...recorded, rows, requests: rows.reduce((sum, row) => sum + row.requests, 0), unpriced_requests: unpriced, known_cost_rub: known, known_cost_usd: knownUsd, unconverted_cost_usd: unconverted, unconverted_usd_requests: unconvertedRequests, usd_requests: usdRequests, estimated_cost_rub: incomplete ? null : known };
    // Hide only a genuinely empty, known-zero summary, before creating any trigger.
    if (usage.requests === 0 && !incomplete && known === 0 && knownUsd === 0 && unconverted === 0
        && recorded.estimated_cost_rub === 0 && rows.every(row => row.failed_requests === 0 && row.estimated_cost_rub === 0)) return null;
    const summaryMarks = [...new Set(usage.rows.flatMap(marks))].slice(0, 4);
    if (usage.requests > 0 && usage.requests === unpriced && known === 0 && knownUsd === 0 && rows.every(row=>(row.accounting_version??0)<2 && !row.pricing?.length)) return <Button type="button" variant="outline" className="catalog-api-trigger" disabled title="Нет данных для расчёта стоимости">{scope === 'conversation' ? 'За весь диалог' : 'API'} · {requests(usage.requests)} · Нет оценки</Button>;
    return <Popover>
        <PopoverTrigger asChild>
            <Button type="button" variant="outline" className="catalog-api-trigger" aria-label={'Использование API: ' + usage.requests + ' обращений, ' + cost(usage)}>
                {summaryMarks.length > 0 && <span className="catalog-api-marks">{summaryMarks.map(service => <ProviderMark key={service} service={service}/>)}</span>}
                <span>{scope === 'conversation' ? 'За весь диалог' : 'API'}</span><span className="catalog-api-count" aria-hidden="true">{requests(usage.requests)}</span><span><ApiMoneyText value={cost(usage)}/></span><ChevronDown className="catalog-api-chevron" aria-hidden="true"/>
            </Button>
        </PopoverTrigger>
        <PopoverContent align="start" sideOffset={8} className="catalog-api-popover" aria-label="Использование API">
            <ScrollArea type="auto" className="catalog-api-scroll" viewportProps={{tabIndex:0,'aria-label':'Подробности использования API'}}><div className="catalog-api-content">
            <div className="catalog-api-header"><h3>Использование API</h3><span>{requests(usage.requests)} за {period}</span></div>
            {!!recorded.unrecorded_turns && <p className="catalog-api-description">В истории есть ответы без сохраненного учета API: {recorded.unrecorded_turns}. Их стоимость неизвестна.</p>}
            {usage.requests === 0 ? <p className="catalog-api-hint"><ApiMoneyText value={incomplete ? 'Недостаточно данных для полной оценки' : 'Без вызовов API · 0 ₽'}/></p> : <div className="catalog-api-tokens">
                {usage.rows.map((row,index) => <div className="catalog-api-token" key={index} title={(services[row.service] ?? row.service) + ' · ' + (tools[row.tool] ?? row.tool) + (row.model ? ' · ' + row.model : '')}>
                    <div className="catalog-api-row-heading">
                        <div className="catalog-api-provider-label">
                            <div className="catalog-api-provider-title"><span className="catalog-api-marks catalog-api-provider-marks">{marks(row).map(service => <ProviderMark key={service} service={service}/>)}</span><h4>{row.service === 'reg' && marks(row).includes('deepseek') ? 'DeepSeek через REG.ru' : services[row.service] ?? row.service}</h4></div>
                            <span className="catalog-api-provider-meta"><span>{requests(row.requests)}</span><span aria-hidden="true">·</span><span>{tools[row.tool] ?? row.tool}</span></span>
                        </div>
                        <div className="catalog-api-row-amount"><strong className="catalog-api-row-cost"><ApiMoneyText value={cost(row)}/></strong>{row.estimated_cost_rub === null && row.known_cost_rub > 0 && <span>Частичная оценка</span>}</div>
                    </div>
                    {(row.unpriced_requests > 0 || row.failed_requests > 0) && <p className="catalog-api-description">
                        {incompleteText(row)}
                        {row.failed_requests > 0 && !row.unpriced_reasons?.includes('request_failed') && <> С ошибкой завершились: {requests(row.failed_requests)}.</>}
                    </p>}
                    {row.service === 'deepseek' && !!row.pricing?.length && <details className="catalog-api-details"><summary>Расчёт стоимости</summary>
                        {row.tool === 'chat.completions' && <p className="catalog-api-hint">Модель: {row.model}. Вход: {row.input_tokens.toLocaleString('ru-RU')}; выход: {row.output_tokens.toLocaleString('ru-RU')}. Кеш: {row.cache_hit_tokens?.toLocaleString('ru-RU') ?? 'нет данных'}; без кеша: {row.cache_miss_tokens?.toLocaleString('ru-RU') ?? 'нет данных'}.{!!row.missing_usage_requests && ' Часть счетчиков отсутствует; сумма неполная.'}</p>}
                        {displayRates(row.pricing).map((rate, i) => <p className="catalog-api-hint" key={i}>{rate.per_successful_request_usd !== undefined ? <>Тариф: <ApiMoneyText value={usdRate(rate.per_successful_request_usd)}/> за успешный непустой ответ. Ошибки HTTP и пустые результаты не оплачиваются.</> : rate.cache_hit_per_million_usd !== undefined ? <>За миллион токенов: кеш — <ApiMoneyText value={rate.cache_hit_per_million_usd+' USD'}/>; без кеша — <ApiMoneyText value={(rate.cache_miss_per_million_usd??'')+' USD'}/>; выход — <ApiMoneyText value={(rate.output_per_million_usd??'')+' USD'}/>. {rate.band === 'peak_upper_bound' ? 'Верхняя оценка для пикового времени: праздники Китая не учтены.' : 'Внепиковый тариф.'}</> : <>Нет подтверждённых данных для расчёта.</>} Проверено {rate.checked_at}. <a href={rate.source} target="_blank" rel="noreferrer">Источник тарифа</a>.</p>)}
                        <p className="catalog-api-hint">Исходная стоимость: <ApiMoneyText value={usdMoney(row.known_cost_usd??0)}/>. {displayRates(row.pricing).filter(rate=>rate.exchange_rate).map((rate,i)=><span key={i}>{rate.exchange_rate!.basis==='exchangerate_api_reference_rate'?'Справочный курс ExchangeRate-API':'Курс ЦБ'}: <ApiMoneyText value="1 USD"/> = <ApiMoneyText value={rate.exchange_rate!.rate.toLocaleString('ru-RU',{maximumFractionDigits:6})+' ₽'}/> на {rate.exchange_rate!.effective_date}. <a href={rate.exchange_rate!.source} target="_blank" rel="noreferrer">Источник курса</a>. {rate.exchange_rate!.basis==='exchangerate_api_reference_rate'&&<a href="https://www.exchangerate-api.com" target="_blank" rel="noreferrer">Rates By Exchange Rate API</a>} </span>)}{(row.unconverted_usd_requests??row.usd_requests??0)>0&&'Для части расходов курс не сохранён; они показаны в USD.'}</p>
                    </details>}
                    {row.service === 'reg' && <details className="catalog-api-details">
                        <summary>Токены и тариф</summary>
                        <p className="catalog-api-hint">Сохраненные счетчики: {row.input_tokens.toLocaleString('ru-RU')} токенов на входе и {row.output_tokens.toLocaleString('ru-RU')} на выходе.{row.unpriced_requests > 0 && ' Счетчики могут быть неполными; нулевое значение не подтверждает отсутствие расхода.'}{row.model && <> Модель: {row.model}.</>}{' '}
                            {displayRates(row.pricing).map((rate, index) => <span key={index}>Тариф{rate.source.startsWith('user_provided') ? ' пользователя' : ''}: <ApiMoneyText value={(rate.input_per_million_rub??'')+' ₽'}/> за млн входных и <ApiMoneyText value={(rate.output_per_million_rub??'')+' ₽'}/> за млн выходных токенов. Кеш учитывается по ставке входа. </span>)}
                        </p>
                    </details>}
                </div>)}
            </div>}
            {usage.requests > 0 && <div className="catalog-api-footer"><div className="catalog-api-total"><h4>Итого за {period}</h4><strong><ApiMoneyText value={cost(usage)}/></strong></div><p>{incomplete ? 'Учтена только известная часть стоимости. ' : ''}Оценка по доступным данным, не подтвержденное списание.</p></div>}
            </div></ScrollArea>
        </PopoverContent>
    </Popover>;
}
