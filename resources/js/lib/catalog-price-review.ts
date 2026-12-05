export type PriceFileReference = { id:string; name:string; price_date?:string|null };

export const priceOutcomes = [
    {key:'updated',label:'С изменениями',tone:'bg-blue-500'},
    {key:'created_drafts',label:'Новые для каталога',tone:'bg-emerald-500'},
    {key:'existing_untouched',label:'Без изменений',tone:'bg-muted-foreground/50'},
    {key:'skipped',label:'Пропущенные',tone:'bg-muted-foreground/50'},
];

export function priceOutcomeCounts(summary:Record<string,number>):Record<string,number> {
    return {...summary, skipped:(summary.held||0)+(summary.excluded||0)+(summary.request_only||0)};
}

// Global file-composition/check counts must open their complete set, not a stale
// combination of an earlier category/search/outcome. Outcome counts are scoped.
export function priceSelection(kind:'outcome'|'membership'|'anomaly',value:string):Record<string,string> {
    if (kind === 'outcome') return {operation:value,membership:'',anomaly:'',reason:''};
    return {operation:'',membership:kind==='membership'?value:'',anomaly:kind==='anomaly'?value:'',category:'',subcategory:'',compare_search:'',reason:''};
}
