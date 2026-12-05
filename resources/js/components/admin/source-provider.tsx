import deepseekLogo from '../../../images/api-providers/deepseek.ico?url&no-inline';
import yandexLogo from '../../../images/api-providers/yandex.png?url&no-inline';

export type SourceProvenance = { search_provider?: string | null; search_providers?: string[] };

// Discovery provenance only: a reader or the answer model is not a search provider.
export function SourceProvider({ source }: { source: SourceProvenance }) {
    const providers = [...new Set([source.search_provider, ...(source.search_providers ?? [])])]
        .filter((provider): provider is 'deepseek' | 'yandex' => provider === 'deepseek' || provider === 'yandex');
    if (!providers.length) return null;
    return <span className="source-provider-marks inline-flex shrink-0 items-center gap-2">
        {providers.map(provider => {
            const label = `Найдено через ${provider === 'deepseek' ? 'DeepSeek' : 'Яндекс'}`;
            return <img key={provider} src={provider === 'deepseek' ? deepseekLogo : yandexLogo} width={20} height={20} className="size-5 object-contain" alt={label} title={label}/>;
        })}
    </span>;
}
