import type { brandIdentity } from './brand-identity';

type Identity = NonNullable<ReturnType<typeof brandIdentity>>;

/** Crop only transparent padding; preserve proportions and center visible artwork. */
export function BrandLogo({ identity, label, onError }: { identity: Identity; label: string; onError?: () => void }) {
    const bounds = identity.bounds;
    // SSR must have bounded artwork even before the containing card's CSS applies.
    // The normal logo container is at most 160px, so its existing optical scale stays intact.
    const style = { width: `min(${identity.size}%, 160px)`, maxHeight: 160, height: 'auto', filter: identity.monochrome ? 'brightness(0)' : undefined };
    if (!bounds) return <img src={identity.logo} alt={label} width={160} height={160} style={style} onError={onError} />;
    return <svg className="product-brand-art" width={160} height={160 * bounds.h / bounds.w} viewBox={`${bounds.x} ${bounds.y} ${bounds.w} ${bounds.h}`} role="img" aria-label={label} style={style}>
        <image href={identity.logo} width={bounds.width} height={bounds.height} onError={onError} />
    </svg>;
}
