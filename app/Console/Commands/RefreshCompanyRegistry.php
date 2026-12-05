<?php

namespace App\Console\Commands;

use App\Support\CompanyRegistry;
use Illuminate\Console\Command;

class RefreshCompanyRegistry extends Command
{
    protected $signature = 'company:refresh-registry';
    protected $description = 'Обновить публичные сведения ООО АЛТЕХ из поиска ЕГРЮЛ ФНС';

    public function handle(CompanyRegistry $registry): int
    {
        try {
            $data = $registry->refresh();
            $this->info('Сведения ФНС обновлены: '.$data['checkedAt']);
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Обновление не выполнено; последняя проверка сохранена. '.$e->getMessage());
            return self::FAILURE;
        }
    }
}
