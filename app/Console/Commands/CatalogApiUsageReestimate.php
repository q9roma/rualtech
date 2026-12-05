<?php

namespace App\Console\Commands;

use App\Admin\Ai\CatalogApiUsage;
use App\Models\CatalogConversation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CatalogApiUsageReestimate extends Command
{
    protected $signature = 'catalog:api-usage-reestimate {conversation} {--apply : Save the local partial estimate}';
    protected $description = 'Estimate previously unpriced saved REG token totals locally, without provider calls';

    public function handle(): int
    {
        if (!app()->environment(['local', 'testing'])) {
            $this->error('This command is restricted to local/testing environments.');
            return self::FAILURE;
        }
        return DB::transaction(function () {
            $conversation = CatalogConversation::query()->lockForUpdate()->findOrFail($this->argument('conversation'));
            $history = $conversation->history ?? [];
            $state = $conversation->state ?? [];
            $update = static function (array $turns): array {
                foreach ($turns as &$turn) {
                    if (isset($turn['api_usage']['rows'])) $turn['api_usage'] = CatalogApiUsage::reestimateHistoricalTokens($turn['api_usage']);
                }
                return $turns;
            };
            $history = $update($history);
            $state['turns'] = $update($state['turns'] ?? []);
            if ($this->option('apply')) $conversation->fill(['history' => $history, 'state' => $state])->save();
            $this->line(json_encode(['saved' => (bool)$this->option('apply'), 'turns' => array_map(static fn ($turn) => [
                'known_cost_rub' => $turn['api_usage']['known_cost_rub'] ?? null,
                'estimated_cost_rub' => $turn['api_usage']['estimated_cost_rub'] ?? null,
            ], $history)], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return self::SUCCESS;
        });
    }
}
