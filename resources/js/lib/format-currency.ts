/** Values are major currency units; never converts currencies. */
export function formatCurrency(value:unknown,currency:string):string {
 if(value===null||value===undefined||value==='')return 'Нет';
 const normalized=typeof value==='number'?value:Number(String(value).replace(/[\s\u00a0]/g,'').replace(',','.'));
 if(!Number.isFinite(normalized)||!/^([A-Z]{3})$/.test(currency))return String(value);
 return new Intl.NumberFormat('ru-RU',{style:'currency',currency,minimumFractionDigits:0,maximumFractionDigits:2}).format(normalized);
}
