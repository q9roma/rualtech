export type ProviderProgress = {
    provider: string; phase: string; changed_at?: string; request_number?: number;
    purpose?: string; http_status?: number; error_category?: string;
};

const errors: Record<string,string> = {
    dns_error:`Не удалось определить адрес сервиса ИИ.`,
    connect_error:`Не удалось установить соединение с сервисом ИИ.`,
    tls_error:`Ошибка защищённого соединения с сервисом ИИ.`,
    connect_timeout:`Истекло время подключения к сервису ИИ.`,
    response_timeout:`Сервис ИИ не ответил за отведённое время после подключения.`,
    transport_error:`Ошибка передачи данных между сервером и сервисом ИИ.`,
    access_denied:`Сервис ИИ отклонил доступ.`,
    rate_limit:`Сервис ИИ ограничил запросы или квоту.`,
    provider_http_error:`Сервис ИИ вернул ошибку HTTP.`,
    completion_limit:`Ответ сервиса ИИ прерван лимитом длины.`,
};

/** Only server-observed events; a transport response is not a usable generated draft. */
export function providerProgressText(progress?: ProviderProgress | null): {title:string; detail:string} | null {
    if(!progress || !['reg','deepseek'].includes(progress.provider))return null;
    if(progress.purpose==='assessment' && !['failed','completed'].includes(progress.phase))return {title:'Оцениваем описание…',detail:'Проверяем утверждения и цитаты по источникам.'};
    const provider=progress.provider==='deepseek'?'DeepSeek':'REG.ru';
    const purpose=progress.purpose==='routing'?'Обработка запроса':progress.purpose==='assessment'||progress.purpose==='verification'||progress.purpose==='claim_review'?'Проверка описания':'Подготовка описания';
    switch(progress.phase){
        case 'connecting':return {title:`Подключаемся к ${provider}…`,detail:purpose};
        case 'waiting_response':return {title:`${provider}: ожидаем ответ…`,detail:'Соединение подтверждено, отправка запроса началась. '+purpose+'.'};
        case 'receiving':return {title:`Получаем ответ ${provider}…`,detail:purpose+(progress.http_status?' · HTTP '+progress.http_status:'')};
        case 'completed':return {title:`Ответ ${provider} получен`,detail:'Сервер обрабатывает ответ. Это ещё не означает, что черновик готов.'};
        case 'failed':return {title:`Ошибка обращения к ${provider}`,detail:(errors[progress.error_category??'']??`${provider} не завершил запрос.`)+(progress.http_status?' HTTP '+progress.http_status+'.':'')};
        default:return null;
    }
}
