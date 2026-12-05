import { useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Sheet, SheetContent, SheetHeader, SheetTitle, SheetDescription, SheetClose } from '@/components/ui/sheet';
import { ScrollArea } from '@/components/ui/scroll-area';
import { ArrowLeft, ArrowRight, X } from 'lucide-react';

/** Split draft text so uncertain substrings can be highlighted without changing the plain draft used on apply. */
export function highlightUncertain(text: string, uncertain: string[] = []): Array<{ text: string; uncertain: boolean }> {
    if (!text || !uncertain.length) return [{ text, uncertain: false }];
    const phrases = [...new Set(uncertain.filter(Boolean))].sort((a, b) => b.length - a.length);
    const parts: Array<{ text: string; uncertain: boolean }> = [{ text, uncertain: false }];
    for (const phrase of phrases) {
        const next: Array<{ text: string; uncertain: boolean }> = [];
        for (const part of parts) {
            if (part.uncertain || !part.text.includes(phrase)) {
                next.push(part);
                continue;
            }
            let rest = part.text;
            while (rest.includes(phrase)) {
                const index = rest.indexOf(phrase);
                if (index > 0) next.push({ text: rest.slice(0, index), uncertain: false });
                next.push({ text: phrase, uncertain: true });
                rest = rest.slice(index + phrase.length);
            }
            if (rest) next.push({ text: rest, uncertain: false });
        }
        parts.splice(0, parts.length, ...next);
    }
    return parts.filter((part) => part.text !== '');
}

export function descriptionNotice(notice: string): string {return notice.replace(/Общая уверенность модели:\s*\d+%\.?/g, '').trim();}

export type ClaimAssessment = { review_status?: 'completed'|'incomplete'|'failed'; review_error?: string|null; source_coverage?: {score:number;method:string;supported_characters:number;total_characters:number}|null; confidence_rating?: {version:number;score:number|null;reason:string;text_hash:string;sources_hash:string;source_ids:string[]}; version: number; text: string; state: 'current' | 'stale'; claims: Array<{text: string; status: 'confirmed' | 'needs_review' | 'contradicted'; reason: string; matched: boolean; evidence: Array<{id: string; url?: string | null; quote: string; scope?: string}>}> };
const labels = {confirmed: 'Подтверждено материалами', needs_review: 'Требует проверки', contradicted: 'Противоречит источникам'};
export function descriptionClaims(draft: string, assessment?: ClaimAssessment | null, uncertain: string[] = []): ClaimAssessment['claims'] {
    if (assessment?.claims.length) return assessment.claims;
    const legacy = [...new Set(uncertain.filter(phrase => typeof phrase === 'string' && phrase.trim()))];
    const claims: ClaimAssessment['claims'] = legacy.map(text => ({text, status:'needs_review', matched:draft.includes(text), reason:'Пометка из прежнего черновика. Проверка по утверждениям не выполнена; источник и причина в старом формате не сохранены.', evidence:[]}));
    for (const sentence of draft.split(/(?<=[.!?])\s+|\n+/u).filter(Boolean)) {
        let remaining = sentence;
        for (const phrase of legacy) remaining = remaining.replaceAll(phrase, '');
        if (/[\p{L}\p{N}]/u.test(remaining)) claims.push({text:sentence,status:'needs_review',matched:true,reason:'Проверка этого текста по утверждениям не выполнена. Достоверность не установлена.',evidence:[]});
    }
    return claims;
}

export type DescriptionReview = { claims: ClaimAssessment['claims']; index: number; unknown: boolean; stale: boolean };

export function isUncoveredClaim(claim: ClaimAssessment['claims'][number]): boolean {return claim.status==='needs_review'&&!claim.evidence.length&&/Проверка не охватила|Проверка этого текста/.test(claim.reason);}

export function DescriptionReviewContent({ review }: { review: DescriptionReview }) {
    const [selection, setSelection] = useState({review,index:review.index});
    const index=selection.review===review?selection.index:review.index;
    const setIndex=(index:number)=>setSelection({review,index});
    const heading = useRef<HTMLHeadingElement>(null);
    useEffect(()=>{heading.current?.focus({preventScroll:true});},[review]);
    const claim = review.claims[index];
    return <div className="space-y-6 p-5 text-sm leading-5 [overflow-wrap:anywhere]">
        {review.stale ? <div className="space-y-2"><h3 ref={heading} tabIndex={-1} className="font-medium outline-none">Проверка устарела</h3><p className="text-[var(--admin-text-prose-color)]">Текст изменён. Прежние выводы больше не относятся к этой версии. Сохраните черновик и попросите помощника проверить его заново.</p></div> : claim && !isUncoveredClaim(claim) ? <>
            <div className="flex items-center justify-between gap-2"><span className="text-xs leading-4 text-muted-foreground">Фрагмент {index+1} из {review.claims.length}</span><div className="flex gap-1"><Button variant="ghost" size="icon" disabled={index===0} aria-label="Предыдущий фрагмент" onClick={()=>setIndex(index-1)}><ArrowLeft/></Button><Button variant="ghost" size="icon" disabled={index===review.claims.length-1} aria-label="Следующий фрагмент" onClick={()=>setIndex(index+1)}><ArrowRight/></Button></div></div>
            <div className="space-y-2"><h3 ref={heading} tabIndex={-1} className={'font-medium outline-none '+(claim.status==='contradicted'?'text-destructive':'text-foreground')}>{labels[claim.status]}</h3><blockquote className="border-l-2 border-border pl-3 text-[var(--admin-text-prose-color)]">{claim.text}</blockquote></div>
            <div className="space-y-2"><h4 className="font-medium">Основание</h4><p className="text-[var(--admin-text-prose-color)]">{claim.reason}</p>{!claim.matched&&<p className="text-[var(--admin-text-prose-color)]">Фрагмент не найден в текущем тексте. Пометка сохранена для проверки.</p>}</div>
            <div className="space-y-3"><h4 className="font-medium">Источники</h4>{claim.evidence.length ? claim.evidence.map((source,i)=><div key={i} className="space-y-2 border-t pt-3"><p className="text-[var(--admin-text-prose-color)]">{source.quote}</p>{source.url && /^https?:\/\//.test(source.url)?<a className="underline underline-offset-4 focus-visible:outline-2 focus-visible:outline-ring" href={source.url} target="_blank" rel="noopener noreferrer">{new URL(source.url).hostname} ↗</a>:<p className="text-xs leading-4 text-muted-foreground">Материал карточки · {source.id}</p>}</div>):<p className="text-[var(--admin-text-prose-color)]">{review.unknown?'В прежнем черновике цитата и связь с источником не сохранены.':'Проверяемая цитата отсутствует.'} Это не подтверждение утверждения.</p>}</div>
        </> : <div className="space-y-2"><h3 ref={heading} tabIndex={-1} className="font-medium outline-none">Проверка не выполнена</h3><p className="text-[var(--admin-text-prose-color)]">Проверка не вернула выводы по этому тексту или не охватила его. Это общий пробел проверки, а не обнаруженная ошибка конкретного утверждения. Причину сбоя по этим данным установить нельзя; источники отдельным фразам не приписываются.</p></div>}

    </div>;
}

/** Display density only; never a factual score or a model confidence estimate. */
export function descriptionHighlightPolicy(draft: string, issues: ClaimAssessment['claims']) {
    const intervals: Array<[number,number]> = [];
    issues.filter(c=>c.status==='needs_review'&&c.matched&&c.text).forEach(claim=>{
        let start=draft.indexOf(claim.text);
        while(start>=0){intervals.push([start,start+claim.text.length]);start=draft.indexOf(claim.text,start+claim.text.length);}
    });
    intervals.sort((a,b)=>a[0]-b[0]);let covered=0,end=0;
    for(const [start,stop] of intervals){covered+=Math.max(0,stop-Math.max(start,end));end=Math.max(end,stop);}
    const broad=!!draft.length&&covered/draft.length>=0.75;
    const generic=/Проверка не охватила|Нет проверяемой опоры|Нужна редакторская проверка|Проверка этого текста|Требуется повторная проверка/i;
    return {broad, highlight:(claim:ClaimAssessment['claims'][number])=>claim.matched && !isUncoveredClaim(claim)};
}

export function DescriptionConfidence({ confidence, outdated = false, assessment, uncertain = [], originalText, draft, showText = true, onReview }: { outdated?: boolean; confidence?: number | null; uncertain?: string[]; assessment?: ClaimAssessment | null; originalText?: string; draft: string; showText?: boolean; onReview?: (review: DescriptionReview) => void }) {
    const [review, setReview] = useState<DescriptionReview | null>(null);
    const trigger = useRef<HTMLElement | null>(null);
    const stale = outdated || (assessment ? assessment.state === 'stale' || assessment.text !== draft : originalText !== undefined && originalText !== draft);

    // Unknown text is one unreviewed document, not a collection of invented warnings.
    const score=assessment?.source_coverage?.score;
    const level=score===undefined?'unknown':score<50?'low':score<80?'medium':'high';
    const levelLabel={unknown:'',low:'Низкое подтверждение',medium:'Среднее подтверждение',high:'Высокое подтверждение'}[level];
    const claims = assessment?.claims.length ? assessment.claims : descriptionClaims(draft,null,uncertain).filter(c=>uncertain.includes(c.text));
    const issues = claims.filter(c=>c.status!=='confirmed');
    const uncovered=issues.filter(isUncoveredClaim);
    const highlightPolicy=descriptionHighlightPolicy(draft,issues);
    const generalReview=stale||!assessment?.claims.length||uncovered.length>0||highlightPolicy.broad;
    useEffect(()=>{setReview(null);},[draft,assessment]);
    function open(index: number) {const selected=issues[index];const addressed=issues.filter(c=>!isUncoveredClaim(c));const value={claims:addressed,index:Math.max(0,addressed.indexOf(selected)),unknown:!assessment?.claims.length,stale};trigger.current=document.activeElement as HTMLElement; if(onReview)onReview(value);else setReview(value);}
    const ranges=stale?[]:issues.flatMap((claim,index)=>{if(!claim.matched||!claim.text||!highlightPolicy.highlight(claim))return [];const result=[];let start=draft.indexOf(claim.text);while(start>=0){result.push({start,end:start+claim.text.length,index});start=draft.indexOf(claim.text,start+claim.text.length);}return result;});
    const boundaries=[...new Set([0,draft.length,...ranges.flatMap(r=>[r.start,r.end])])].sort((a,b)=>a-b);
    return <div className="space-y-3 text-sm leading-5" data-description-review={generalReview?'general':'addressed'}>

        <section className="description-review-score" data-level={level} aria-label="Оценка описания">
            {!stale && assessment?.review_status==='completed' && assessment.source_coverage ? <>
                <div className="description-review-score-heading"><div><p className="description-review-score-label">Подтверждено источниками</p><p className="description-review-score-method">{levelLabel}</p></div><strong className="description-review-score-value">{assessment.source_coverage.score}%</strong></div>
                <div className="description-review-meter" role="meter" aria-label="Доля текста с подтверждёнными утверждениями" aria-valuemin={0} aria-valuemax={100} aria-valuenow={assessment.source_coverage.score} title="Доля букв и цифр в подтверждённых утверждениях"><span style={{width:assessment.source_coverage.score+'%'}}/></div>
            </> : <div role="status"><p className="description-review-score-label">{stale?'Текст изменён после оценки':assessment?.review_error==='deadline_exhausted'?'Не хватило времени на оценку':assessment?.review_error==='provider_error'?'Сервис вернул ошибку проверки':assessment?.review_error==='provider_unavailable'?'Сервис оценки не ответил':assessment?.review_error==='response_limit'?'Ответ проверки превысил лимит':assessment?.review_status==='incomplete'?'Оценка получена не полностью':'Оценка не сохранена'}</p><p className="description-review-score-method">Черновик сохранён без численной оценки.</p></div>}
        </section>
        {showText&&<p className="whitespace-pre-wrap text-[var(--admin-text-prose-color)] [overflow-wrap:anywhere]">{boundaries.slice(0,-1).map((start,i)=>{const end=boundaries[i+1],matches=ranges.filter(r=>r.start<=start&&r.end>=end);const match=matches.find(r=>issues[r.index].status==='contradicted')??matches.sort((a,b)=>(a.end-a.start)-(b.end-b.start))[0];return match?<span role="button" tabIndex={0} key={start} title={labels[issues[match.index].status]+': '+issues[match.index].reason} aria-label={labels[issues[match.index].status]+': '+draft.slice(start,end)} onClick={()=>{if(!window.getSelection()?.toString())open(match.index);}} onKeyDown={event=>{if(event.key==='Enter'||event.key===' '){event.preventDefault();open(match.index);}}} className={'inline cursor-pointer rounded-sm text-left [font:inherit] description-review-uncertain focus-visible:outline-2 focus-visible:outline-ring '+(issues[match.index].status==='contradicted'?'text-destructive':'text-inherit')}>{draft.slice(start,end)}</span>:<span key={start}>{draft.slice(start,end)}</span>;})}</p>}
        <Sheet open={!!review} onOpenChange={open=>{if(!open)setReview(null);}}><SheetContent side="right" showCloseButton={false} className="w-full gap-0 sm:max-w-md" onCloseAutoFocus={event=>{event.preventDefault();trigger.current?.focus({preventScroll:true});}}><SheetHeader className="flex-row items-center justify-between border-b p-5"><div className="space-y-1"><SheetTitle className="text-base leading-6">Проверка описания</SheetTitle><SheetDescription className="text-xs leading-4">Причина и материалы выбранного фрагмента</SheetDescription></div><SheetClose asChild><Button variant="ghost" size="icon" aria-label="Закрыть проверку"><X/></Button></SheetClose></SheetHeader><ScrollArea className="min-h-0 flex-1">{review&&<DescriptionReviewContent review={review}/>}</ScrollArea></SheetContent></Sheet>
    </div>;
}
