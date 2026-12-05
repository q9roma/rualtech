export function includedBrands(available: string[], selected: string[]): string[] {
    return selected.length ? selected.filter(brand=>available.includes(brand)) : available;
}

// API [] means all, so never encode the removal of the final included brand as [].
export function toggleIncludedBrand(available: string[], selected: string[], brand: string): string[] | null {
    if (!available.includes(brand)) return null;
    const included = includedBrands(available, selected);
    if (included.length === 1 && included.includes(brand)) return null;
    const next = included.includes(brand) ? included.filter(value => value !== brand) : [...included, brand];
    return next.length === available.length ? [] : next;
}
