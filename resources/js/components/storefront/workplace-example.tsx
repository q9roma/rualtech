import { ContactDialog } from '@/components/storefront/contact-dialog';

export function WorkplaceExample({ service }: { service: string }) {
    return <section className="workplace-example" aria-labelledby="workplace-example-title">
        <header className="service-detail-section-head"><h2 id="workplace-example-title">Пять новых сотрудников, мониторы уже есть</h2></header>
        <p data-service-text="prose">Например, два бухгалтера работают в офисе, а три менеджера часто ездят к клиентам. Соберём разные комплекты под их задачи и сохраним подходящую технику.</p>
        <div className="workplace-example-grid">
            <div className="service-detail-copy">
                <h3 data-service-text="heading">Что уточним</h3>
                <p data-service-text="prose">Программы бухгалтеров и способ работы с 1С; задачи менеджеров, вес ноутбука и время без розетки. Ещё — бюджет, срок поставки и модели имеющихся мониторов.</p>
            </div>
            <div className="service-detail-copy">
                <h3 data-service-text="heading">Что оставим</h3>
                <p data-service-text="prose">Исправные мониторы, клавиатуры и мыши. Проверим разъёмы и кабели: при необходимости добавим переходник или док-станцию, а не новый экран.</p>
            </div>
        </div>
        <div className="workplace-example-result">
            <h3 data-service-text="heading">Пример итогового списка</h3>
            <div className="workplace-example-grid">
                <div className="service-detail-copy"><h4 data-service-text="heading">Бухгалтерам в офис — 2 места</h4><p data-service-text="prose">2 настольных ПК под 1С и таблицы. Подключение к существующим мониторам; клавиатуры и мыши — только если их не хватает.</p></div>
                <div className="service-detail-copy"><h4 data-service-text="heading">Менеджерам в разъездах — 3 места</h4><p data-service-text="prose">3 ноутбука для CRM, документов и видеосвязи. Сумки для поездок; док-станции — если нужен один кабель для подключения к рабочему столу.</p></div>
            </div>
            <p data-service-text="meta">Это пример состава. Модели, лицензии, совместимость и стоимость уточним по вашей задаче.</p>
        </div>
        <ContactDialog service={service} label="Подобрать рабочие места" initialMessage="Нужно 5 рабочих мест: 2 для бухгалтеров в офисе и 3 для менеджеров в разъездах. Мониторы уже есть." />
    </section>;
}
