import { useEffect, useState, useRef } from 'react';
import { ArrowLeft, ArrowRight, Plus, Trash2, ImageIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { ProductGallery } from '@/components/storefront/product-gallery';
import { Input } from '@/components/ui/input';
import { ProgressiveProductImage } from '@/components/storefront/progressive-product-image';
export type Specification = { name: string; value: string };
export type Photo = File | string;

export function Specifications({ value, onChange, readOnly, compact=false }: {value: Specification[]; onChange: (value: Specification[]) => void; readOnly: boolean; compact?:boolean}) {
    if(readOnly&&compact) return value.length ? <dl className="catalog-panel-specifications">{value.map((item,index)=><div key={index}><dt>{item.name}</dt><dd>{item.value}</dd></div>)}</dl> : <p className="text-sm text-muted-foreground">Характеристики пока не добавлены.</p>;
    return <div className="space-y-4">{value.map((item, index) => <div className="admin-specification-row" key={index}>
        <Input aria-label={`Характеристика ${index + 1}`} placeholder="Название, например Интерфейс" value={item.name} readOnly={readOnly} onChange={e => onChange(value.map((row, i) => i === index ? {...row, name:e.target.value} : row))}/>
        <Input aria-label={`Значение ${index + 1}`} placeholder="Значение, например USB" value={item.value} readOnly={readOnly} onChange={e => onChange(value.map((row, i) => i === index ? {...row, value:e.target.value} : row))}/>
        {!readOnly && <Button type="button" variant="ghost" size="icon" aria-label={`Удалить характеристику ${index + 1}`} onClick={() => onChange(value.filter((_, i) => i !== index))}><Trash2/></Button>}
    </div>)}{!value.length && <p className="text-sm text-muted-foreground">Характеристики пока не добавлены.</p>}{!readOnly && <Button type="button" variant="outline" disabled={value.length >= 100} onClick={() => onChange([...value, {name:'', value:''}])}><Plus/>Добавить характеристику</Button>}</div>;
}
function PhotoPreview({photo, url, preview, background}: {photo: Photo; url?: string; preview?:string; background?:string}) {
    const [src, setSrc] = useState(url);
    useEffect(() => {if (photo instanceof File) {const objectUrl=URL.createObjectURL(photo);setSrc(objectUrl);return()=>URL.revokeObjectURL(objectUrl);}setSrc(url);},[photo,url]);
    return src ? <ProgressiveProductImage src={src} preview={preview} background={background} alt="Фото товара" className="admin-product-photo"/> : <ImageIcon/>;
}
export function ProductPhotos({value, originals, urls, cover, catalogImages=[], previews={}, backgrounds={}, productName='Фото товара', onChange, readOnly}: {value: Photo[] | null; originals: string[]; urls: string[]; cover?: string; catalogImages?:string[]; productName?:string; previews?:Record<string,string>; backgrounds?:Record<string,string>; onChange: (value: Photo[]) => void; readOnly: boolean}) {
    const [error,setError]=useState(''); const photoInput=useRef<HTMLInputElement>(null); const photos=value ?? [];
    const automaticImages=catalogImages.length?catalogImages:cover?[cover]:[];
    const currentImage=automaticImages[0];
    function move(index:number, direction:number) {const next=[...photos];[next[index],next[index+direction]]=[next[index+direction],next[index]];onChange(next);}
    return <div className="space-y-4">
        {value === null && currentImage && <div className="space-y-3"><ProductGallery compact product={{name:productName,brand:null,category:null,image:currentImage,images:automaticImages,imagePreviews:previews,imageBackgrounds:backgrounds}}/>{!readOnly&&<><p className="text-sm text-muted-foreground">Загруженные фотографии заменят автоматическую галерею.</p><Button type="button" variant="outline" onClick={()=>onChange([])}>Убрать фотографии из карточки</Button></>}</div>}

        <div className="admin-photo-grid">{photos.map((photo,index)=>{const url=typeof photo==='string'?urls[originals.indexOf(photo)]:undefined;return <div className="admin-photo-item" key={index}><PhotoPreview photo={photo} url={url} preview={url?previews[url]:undefined} background={url?backgrounds[url]:undefined}/><span className="text-xs text-muted-foreground">{index===0 ? 'Обложка' : `Фото ${index+1}`}</span>{!readOnly && <div className="flex gap-1"><Button type="button" size="icon" variant="outline" disabled={index===0} aria-label={`Фото ${index+1}: влево`} onClick={()=>move(index,-1)}><ArrowLeft/></Button><Button type="button" size="icon" variant="outline" disabled={index===photos.length-1} aria-label={`Фото ${index+1}: вправо`} onClick={()=>move(index,1)}><ArrowRight/></Button><Button type="button" size="icon" variant="ghost" aria-label={`Удалить фото ${index+1}`} onClick={()=>onChange(photos.filter((_,i)=>i!==index))}><Trash2/></Button></div>}</div>;})}</div>
        {!photos.length && !cover && <p className="text-sm text-muted-foreground">Фотографий пока нет.</p>}
        {!readOnly && <><Button type="button" variant="outline" onClick={()=>photoInput.current?.click()}><Plus/>Добавить фотографии</Button><Input ref={photoInput} className="hidden" type="file" multiple accept="image/jpeg,image/png,image/webp" aria-label="Добавить фотографии" onChange={e=>{const files=Array.from(e.target.files ?? []);e.target.value='';if(photos.length+files.length>12 || files.some(f=>!['image/jpeg','image/png','image/webp'].includes(f.type)||f.size>10*1024*1024)){setError('Можно загрузить до 12 фото JPEG, PNG или WebP, каждое до 10 МБ.');return;}setError('');onChange([...photos,...files]);}}/></>}
        {error && <p role="alert" className="admin-error">{error}</p>}
    </div>;
}
