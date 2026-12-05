
export function HeadingBrand({ children = 'Алтех' }: { children?: string }) {
    return <span className="storefront-heading-brand">{children}<img src="/images/figma-heading-pointer.svg" width="12" height="16" alt="" aria-hidden="true" /></span>;
}
