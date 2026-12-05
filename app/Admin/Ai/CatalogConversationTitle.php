<?php

namespace App\Admin\Ai;

use App\Models\CatalogConversation;
use Illuminate\Support\Facades\DB;

/** Local, bounded title extraction. No provider calls or full-history processing. */
final class CatalogConversationTitle
{
    public const EARLY_TURNS = 3;
    public const MAX_LENGTH = 64;

    /** Call after persisting a completed turn, in the conversation's execution lock. */
    public function update(CatalogConversation $conversation): void
    {
        DB::transaction(function () use ($conversation) {
            $fresh = CatalogConversation::whereKey($conversation->id)->lockForUpdate()->firstOrFail();
            $state = $fresh->state ?? [];
            $meta = $state['automatic_title'] ?? null;
            $history = $fresh->history ?? [];
            if (!$history || count($history) > self::EARLY_TURNS || ($meta['locked'] ?? false)) return;
            // An existing title without our provenance belongs to the user/import/legacy code.
            if ($meta === null && !in_array(trim($fresh->title ?? ''), ['', 'Новый диалог'], true)) return;
            if ($meta !== null && $fresh->title !== ($meta['title'] ?? null)) return;

            $title = $this->suggest($history);
            if ($title !== null) $fresh->title = $title;
            $state['automatic_title'] = ['title' => $fresh->title, 'locked' => count($history) >= self::EARLY_TURNS];
            $fresh->state = $state;
            $fresh->save();
            $conversation->setRawAttributes($fresh->getAttributes(), true);
        });
    }

    /** For a future rename endpoint: explicit provenance also protects an identical title. */
    public function rename(CatalogConversation $conversation, string $title): void
    {
        $title = $this->limit($this->clean($title));
        if ($title === '') throw new \InvalidArgumentException('Название не должно быть пустым.');
        DB::transaction(function () use ($conversation, $title) {
            $fresh = CatalogConversation::whereKey($conversation->id)->lockForUpdate()->firstOrFail();
            $state = $fresh->state ?? [];
            $state['automatic_title'] = ['title' => $title, 'locked' => true];
            $fresh->fill(['title' => $title, 'state' => $state])->save();
            $conversation->setRawAttributes($fresh->getAttributes(), true);
        });
    }

    /** Input is visible history ({user, answer}), never tool/system messages. */
    public function suggest(array $history): ?string
    {
        $earlyIntent = '';
        foreach (array_slice($history, 0, self::EARLY_TURNS) as $turn) {
            $user = $this->clean(is_string($turn['user'] ?? null) ? $turn['user'] : '');
            $answer = $this->clean(is_string($turn['answer'] ?? null) ? $turn['answer'] : '');
            $intent = match (true) {
                (bool) preg_match('/описан|опиши/iu', $user) => 'Описание',
                (bool) preg_match('/сравн/iu', $user) => 'Сравнение',
                (bool) preg_match('/фото|изображен/iu', $user) => 'Фото',
                (bool) preg_match('/импорт|прайс|загруз/iu', $user) => 'Импорт',
                (bool) preg_match('/най[тд]|поиск|подбер|подбор/iu', $user) => 'Поиск',
                default => '',
            };
            if ($earlyIntent === '') $earlyIntent = $intent;
            $intent = $earlyIntent;
            $subject = $this->keywords($user);
            // An early answer can resolve "этот товар" to a concrete product/model.
            if (!$this->service($answer)) {
                if (preg_match('/[«“"]([^»”"\n]{3,100})[»”"]/u', $answer, $match)) {
                    $product = $this->keywords($match[1]);
                } elseif (preg_match('/\b[A-Z][A-Za-z0-9-]*(?:\s+[A-Za-z0-9][A-Za-z0-9.+-]*){1,4}/u', $answer, $match)) {
                    $product = $this->keywords($match[0]);
                } else {
                    $product = '';
                }
                if ($product !== '' && ($subject === '' || !preg_match('/[a-z0-9]/iu', $subject))) $subject = $product;
                if ($subject === '') $subject = $this->keywords($answer);
            }
            if ($subject === '') continue;
            $title = $intent . ($intent !== '' && $subject !== '' ? ': ' : '') . $subject;
            return $this->limit(mb_strtoupper(mb_substr($title, 0, 1)) . mb_substr($title, 1));
        }
        return $earlyIntent !== '' ? $earlyIntent : null;
    }

    private function service(string $text): bool
    {
        return (bool) preg_match('/^(?:ошибка|произошла ошибка|error|не удалось|выполнение остановлено|сервис недоступен|превышен|тайм.?аут|timeout)\b/iu', $text);
    }

    private function keywords(string $text): string
    {
        if ($this->service($text)) return '';
        $text = preg_replace('/\b(?:добрый (?:день|вечер)|доброе утро|до свидания|всегда пожалуйста)\b/iu', ' ', $text);
        $text = preg_replace('/\b(?:привет\w*|здравствуй\w*|пожалуйста|спасибо|ок|окей|да|нет|хорошо|ответ|готово|помоги|помочь|можешь|можете|нужно|надо|хочу|мне|нам|для|по|на|в|и|с|о|об|это[тй]?|эту|этого|товар\w*|напиши|сделай|создай|подготов\w*|описан\w*|опиши|най[тд]\w*|поиск|подбер\w*|подбор|сравн\w*|фото\w*|изображен\w*|импорт\w*|загруз\w*|прайс\w*|покажи|расскажи|вы|ты|я|чем|как|какой|какая|какие|какое|сегодня|уточните|укажи\w*|выбери\w*|могу|буду|рад|вас|ваш\w*|помощ\w*)\b/iu', ' ', $text);
        preg_match_all('/[\p{L}\p{N}]+(?:[.+\/-][\p{L}\p{N}]+)*/u', $text, $matches);
        return implode(' ', array_slice(array_values(array_unique($matches[0])), 0, 7));
    }

    private function clean(string $text): string
    {
        $text = mb_substr($text, 0, 4000);
        $text = preg_replace('/```[\s\S]*?```|https?:\/\/\S+/u', ' ', $text);
        return trim(preg_replace('/[\p{C}\s]+/u', ' ', strip_tags($text)));
    }

    private function limit(string $title): string
    {
        if (mb_strlen($title) <= self::MAX_LENGTH) return $title;
        $prefix = mb_substr($title, 0, self::MAX_LENGTH - 1);
        $space = mb_strrpos($prefix, ' ');
        if ($space !== false && $space > self::MAX_LENGTH / 2) $prefix = mb_substr($prefix, 0, $space);
        return rtrim($prefix, ' :') . '…';
    }
}
