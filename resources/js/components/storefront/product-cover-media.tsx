import { ProgressiveProductImage } from './progressive-product-image';
import { ProductPlaceholder } from './product-placeholder';
import { productImage } from '@/lib/product-image';

/** Shared photo/verified brand artwork/category fallback for product cards and cart previews. */
export function ProductCoverMedia({ image, preview, background, brand, category, alt, size = 'card', className, loading = 'eager', onError }: {
    image?: string | null; preview?: string | null; background?: string | null; brand: string | null; category: string | null; alt: string;
    size?: 'card' | 'thumb'; className?: string; loading?: 'eager' | 'lazy'; onError?: () => void;
}) {
    return image ? <ProgressiveProductImage src={productImage(image, size)} preview={preview ?? undefined} background={background ?? undefined} alt={alt} className={className} loading={loading} onError={onError} />
        : <ProductPlaceholder brand={brand} category={category} />;
}
