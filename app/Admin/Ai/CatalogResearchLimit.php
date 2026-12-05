<?php
namespace App\Admin\Ai;

use App\Admin\Descriptions\DescriptionProviderException;

final class CatalogResearchLimit extends DescriptionProviderException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason==='request_limit'
            ?'Достигнут локальный лимит поисковых запросов.'
            :'Завершён выделенный интервал поиска. Найденные материалы сохранены.');
    }
}
