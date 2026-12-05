import { Banknote, Boxes, FileCheck2, Handshake, Truck, Zap } from 'lucide-react';
import { HeadingBrand } from './heading-brand';

const benefits = [
    { icon: Zap, title: 'Быстрое реагирование', text: 'Берём заявку в работу и уточняем требования к оборудованию. Предлагаем подходящие варианты и даём обратную связь по вашему запросу.' },
    { icon: Banknote, title: 'Гибкие финансовые условия', text: 'Обсуждаем скидки, разбивку платежа и постоплату под ваш заказ. Согласуем финансовые условия с учётом выбранного оборудования и формата закупки.' },
    { icon: Handshake, title: 'Индивидуальный подход', text: 'Подбираем оборудование под ваши требования, включая нестандартные комплектации. Можем проработать индивидуальное оформление — например, гравировку корпусов ПК в фирменном дизайне.' },
    { icon: Truck, title: 'Доставка на ваш выбор', text: 'Доставляем своими курьерами или передаём заказ выбранной вами транспортной компании. Способ получения, сроки и стоимость согласуем при оформлении заказа.' },
    { icon: FileCheck2, title: 'Удобная документация', text: 'Оформляем счёт и УПД для закупки оборудования. Поддерживаем электронный обмен через Контур Диадок, чтобы согласование документов обходилось без бумажной пересылки.' },
    { icon: Boxes, title: 'Широкий выбор вендоров', text: 'Работаем с разными вендорами и дистрибьюторами под задачи заказчика. Прорабатываем запросы на ИТ-оборудование, промышленную технику Allen-Bradley и измерительные приборы Testo.' },
];

export function HomeBenefits() {
    return <section id="benefits" className="storefront-benefits-section storefront-benefits-app" aria-labelledby="benefits-heading">
        <header className="home-benefits-intro">
            <h2 id="benefits-heading" className="storefront-section-title">преимущества работы с <HeadingBrand>алтехом</HeadingBrand></h2>
            <p className="home-benefits-lead">От подбора оборудования до доставки и документов.</p>
        </header>
        <div className="home-benefits-grid">{benefits.map(({ icon: Icon, title, text }) => <article className="home-benefits-item" key={title}>
            <h3><Icon size={24} aria-hidden="true"/>{title}</h3>
            <p>{text}</p>
        </article>)}</div>
    </section>;
}
