export function difference(field:string,before:string|null,after:string|null) {
    if (before===after || (!before && !after)) return {label:'Без изменений',kind:'same'};
    const numeric=(v:string|null)=>v!==null && /^-?\d+(?:\.\d+)?$/.test(v);
    if (field!=='currency' && numeric(before) && numeric(after)) {
        const delta=Math.round((Number(after)-Number(before))*100)/100;
        if (!delta) return {label:'Без изменений',kind:'same'};
        return {label:`${delta>0 ? '+' : '−'}${Math.abs(delta).toLocaleString('ru-RU')} ${field==='price' ? '₽' : 'шт.'}`,kind:delta>0 ? 'up' : 'down'};
    }
    return {label:'Изменилось',kind:'changed'};
}
