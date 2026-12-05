export function sourceStatusLabel(source: {match?:string;identity_only?:boolean;read_status?:string;rejection?:string}): string {
    if(source.read_status==='failed')return 'Не удалось прочитать источник';
    if(source.rejection==='uncorroborated_claims')return 'Источник прочитан; характеристики не подтверждены независимым источником';
    if(source.rejection==='outside_evidence_bundle')return 'Источник прочитан; не включён в материалы описания';
    if(source.identity_only && ['exact_sku','corroborated_exact_sku','corroborated_model'].includes(source.match??''))return 'Идентификатор подтверждён; характеристики не выделены';
    switch(source.match){
        case 'exact_sku': return 'Полный артикул подтверждён на официальном сайте';
        case 'corroborated_exact_sku': return 'Полный артикул подтверждён независимыми источниками';
        case 'corroborated_model': return 'Модель подтверждена; доступны общие сведения модели';
        default: return 'Кандидат — модификация не подтверждена';
    }
}
