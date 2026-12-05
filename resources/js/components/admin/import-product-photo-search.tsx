import { useRef, useState } from 'react';
import axios from 'axios';
import { Button } from '@/components/ui/button';

export function ImportProductPhotoSearch({base,product}:{base:string;product:{id:number;name:string;sku:string}}) {
 return <ProductPhotoSearchSession key={`${base}:${product.id}`} base={base} product={product}/>;
}
function ProductPhotoSearchSession({base,product}:{base:string;product:{id:number;name:string;sku:string}}) {
 const [confirm,setConfirm]=useState(false),[busy,setBusy]=useState(false),[error,setError]=useState(''),[url,setUrl]=useState(''),[started,setStarted]=useState(false);
 const lock=useRef(false);
 async function start(){
  if(lock.current)return;lock.current=true;setBusy(true);setError('');
  try{
   let requestUrl=url;
   if(!requestUrl){const response=await axios.post<{card:{url:string}}>(base.split('/imports/')[0]+'/web-photos',{product_ids:[product.id],import_id:base.split('/imports/')[1]},{timeout:15000});requestUrl=response.data.card.url;setUrl(requestUrl);}
   await axios.post(requestUrl+'/start',{confirmed:true,product_ids:[product.id]},{timeout:15000});setStarted(true);setConfirm(false);
  }catch(e){setError(axios.isAxiosError<{message?:string}>(e)?e.response?.data?.message||'Не удалось запустить поиск. Попробуйте ещё раз.':'Не удалось запустить поиск.');}
  finally{lock.current=false;setBusy(false);}
 }
 if(started)return <p role="status" className="catalog-photo-direct-result catalog-photo-help">Поиск запущен для этого товара. Результат обновится в карточке автоматически.</p>;
 return <div className="catalog-photo-direct">
 {!confirm?<Button type="button" variant="outline" onClick={()=>setConfirm(true)}>Найти фото в интернете</Button>:<div className="catalog-photo-direct-confirm">
 <p className="catalog-photo-direct-title">Найти фото для этого товара?</p><p>{product.name}</p><p className="catalog-photo-meta">{product.sku} · 1 товар</p>
 <p className="catalog-photo-help">Поиск платный. Проверенные совпадения добавятся в карточку, спорные варианты потребуют проверки. Текущие фото сохранятся. Товар не будет опубликован.</p>
 <div className="catalog-photo-actions"><Button type="button" disabled={busy} onClick={()=>void start()}>{busy?'Запускаю поиск…':'Подтвердить поиск'}</Button><Button type="button" variant="ghost" disabled={busy} onClick={()=>{setConfirm(false);setError('');}}>Отмена</Button></div>
 {error&&<p role="alert" className="text-destructive">{error}</p>}
 </div>}
 </div>;
}
