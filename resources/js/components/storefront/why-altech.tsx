import { useEffect, useRef } from 'react';
import { Card } from '@/components/ui/card';
import { HomeBenefits } from './home-benefits';


const facts = [
    { value: '50+', title: <>довольных<br />клиентов</>, description: 'Успешно завершенные проекты' },
    { value: '8 лет', title: 'в айти', description: 'Профессиональный опыт' },
    { value: '100%', title: <>подход<br />к качеству</>, description: 'Внимание к деталям' },
];

export function WhyAltech() {
    const surface = useRef<HTMLElement>(null);
    useEffect(() => {
        const element = surface.current;
        if (!element) return;
        const enabled = window.matchMedia('(hover: hover) and (pointer: fine) and (prefers-reduced-motion: no-preference)');
        let frame = 0;
        let x = 0;
        let y = 0;
        const move = (event: PointerEvent) => {
            if (!enabled.matches || event.pointerType === 'touch') return;
            const rect = element.getBoundingClientRect();
            x = event.clientX - rect.left;
            y = event.clientY - rect.top;
            if (!frame) frame = requestAnimationFrame(() => {
                element.style.setProperty('--why-pointer-x', `${x}px`);
                element.style.setProperty('--why-pointer-y', `${y}px`);
                element.style.setProperty('--why-pointer-opacity', '1');
                frame = 0;
            });
        };
        const leave = () => {
            cancelAnimationFrame(frame);
            frame = 0;
            element.style.setProperty('--why-pointer-opacity', '0');
        };
        element.addEventListener('pointermove', move);
        element.addEventListener('pointerleave', leave);
        enabled.addEventListener('change', leave);
        return () => {
            leave();
            element.removeEventListener('pointermove', move);
            element.removeEventListener('pointerleave', leave);
            enabled.removeEventListener('change', leave);
        };
    }, []);
    return <><section ref={surface} id="about" className="storefront-why" aria-labelledby="why-heading">
        <span className="storefront-why-pointer" aria-hidden="true" />
        <img className="storefront-why-glow storefront-why-green" src="/images/figma-why-green.svg" alt="" />
        <img className="storefront-why-glow storefront-why-purple" src="/images/figma-why-purple.svg" alt="" />
        <img className="storefront-why-glow storefront-why-blue" src="/images/figma-why-blue.svg" alt="" />
        <img className="storefront-why-glow storefront-why-amber" src="/images/figma-why-amber.svg" alt="" />
        <div className="storefront-why-heading"><h2 id="why-heading">почему <span>алтех <img src="/images/figma-heading-pointer.svg" width="12" height="16" alt="" /></span></h2><p>Мы используем современные подходы, быстро реагируем на потребности клиентов и обеспечиваем персональный подход к каждому проекту</p></div>
        <div className="storefront-why-facts">{facts.map(fact => <Card className="storefront-why-fact" key={fact.value}><div><p className="storefront-why-value">{fact.value}</p><h3>{fact.title}</h3></div><p>{fact.description}</p></Card>)}</div>
    </section>
        <HomeBenefits />
    </>;
}
