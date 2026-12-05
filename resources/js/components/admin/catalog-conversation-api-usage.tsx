import { CatalogApiUsage, type ApiUsage } from './catalog-api-usage';

export type ConversationApiUsage = ApiUsage & { conversation_id: string };

/** Never display a stale total while another conversation is being loaded. */
export function CatalogConversationApiUsage({ conversationId, usage }: { conversationId: string; usage?: ConversationApiUsage }) {
    if (!usage || usage.conversation_id !== conversationId) return null;
    return <CatalogApiUsage key={conversationId} usage={usage} scope="conversation"/>;
}
