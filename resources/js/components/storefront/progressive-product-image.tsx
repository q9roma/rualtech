import { useEffect, useRef, useState, type CSSProperties } from 'react';
import { fillProductImageBackground } from '@/lib/product-image';

/** Inline preview is available with the page, without waiting for another image request. */
export function ProgressiveProductImage({ src, preview, background, alt, className = '', loading = 'eager', onError }: {
    src: string; preview?: string; background?: string; alt: string; className?: string;
    loading?: 'eager' | 'lazy'; onError?: () => void;
}) {
    const [readySource, setReadySource] = useState<string|null>(null);
    const imageRef = useRef<HTMLImageElement>(null);
    const ready = readySource === src;
    async function reveal(image: HTMLImageElement) {
        try { await image.decode(); } catch { /* A failed load stays on its preview. */ }
        if (image === imageRef.current && image.getAttribute('src') === src && image.naturalWidth > 0) setReadySource(src);
    }
    useEffect(() => {
        const image = imageRef.current;
        if (image?.complete && image.naturalWidth > 0) void reveal(image);
    }, [src]);
    return <div className={`progressive-product-image ${className}`} data-ready={ready} style={{ '--product-image-bg': (fillProductImageBackground && background) || '#fff' } as CSSProperties}>
        <div className="progressive-product-backdrop" aria-hidden="true" />
        {preview && <img className="progressive-product-preview" src={preview} alt="" aria-hidden="true" />}
        <img key={src} ref={imageRef} className="progressive-product-full" src={src} alt={alt} loading={loading} decoding="async"
            onLoad={event => void reveal(event.currentTarget)} onError={onError} />
    </div>;
}
