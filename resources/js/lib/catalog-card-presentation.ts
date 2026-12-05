/** Deduplicate only product covers inside one assistant answer; retain every tool result. */
export function productCardPresentation<T extends {product?:{id:number};products?:{id:number}[]}>(cards:T[]) {
    const seen=new Set<number>();
    return cards.map(card=>{
        const products=card.products?.filter(product=>{
            if(seen.has(product.id))return false;
            seen.add(product.id);return true;
        });
        const showProduct=!!card.product&&!seen.has(card.product.id);
        if(card.product)seen.add(card.product.id);
        return {card,products,showProduct};
    });
}
