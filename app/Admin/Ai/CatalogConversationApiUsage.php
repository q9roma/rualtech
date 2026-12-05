<?php

namespace App\Admin\Ai;

use App\Models\{CatalogConversation, User};

/** Sum persisted turns only: never reprice, count state copies or replay cached research. */
final class CatalogConversationApiUsage
{
    public static function forViewer(CatalogConversation $conversation, ?User $user): array
    {
        if (!CatalogApiUsage::canView($user) || $conversation->user_id != $user->id) return [];
        return ['conversation_api_usage' => ['conversation_id' => $conversation->id, ...self::aggregate($conversation->history ?? [])]];
    }

    public static function aggregate(array $history): array
    {
        $seen = []; $groups = []; $missing = 0;
        // The latest persisted copy of an execution wins, including historical backfills.
        foreach (array_reverse($history) as $turn) {
            $execution = $turn['execution_id'] ?? null;
            if (is_string($execution) && $execution !== '') {
                if (isset($seen[$execution])) continue;
                $seen[$execution] = true;
            }
            if (!isset($turn['api_usage']['rows']) || !is_array($turn['api_usage']['rows'])) { $missing++; continue; }
            foreach ($turn['api_usage']['rows'] as $row) {
                if (in_array($row['service'], ['website', 'wikidata'], true)) continue;
                $key = json_encode([$row['service'], $row['tool'], $row['destination'], $row['model']]);
                $group = $groups[$key] ?? [...array_intersect_key($row, array_flip(['service','tool','destination','model'])),
                    'requests'=>0, 'failed_requests'=>0, 'unpriced_requests'=>0, 'known_cost_rub'=>0.0,
                    'unconverted_cost_usd'=>0.0,'unconverted_usd_requests'=>0,'known_cost_usd'=>0.0,'usd_requests'=>0,'cache_hit_tokens'=>0,'cache_miss_tokens'=>0,'missing_usage_requests'=>0,
                    'input_tokens'=>0, 'output_tokens'=>0, 'credits'=>0, 'unpriced_reasons'=>[], 'pricing'=>[]];
                foreach (['requests','failed_requests','unpriced_requests','known_cost_rub','known_cost_usd','usd_requests','cache_hit_tokens','cache_miss_tokens','missing_usage_requests','input_tokens','output_tokens','credits'] as $metric) $group[$metric] += $row[$metric] ?? 0;
                $group['unconverted_cost_usd']+=$row['unconverted_cost_usd']??$row['known_cost_usd']??0;
                $group['unconverted_usd_requests']+=$row['unconverted_usd_requests']??$row['usd_requests']??0;
                $group['accounting_version']=max($group['accounting_version']??0,$row['accounting_version']??0);
                $group['unpriced_reasons'] = array_values(array_unique([...$group['unpriced_reasons'], ...($row['unpriced_reasons'] ?? [])]));
                foreach ($row['pricing'] ?? [] as $rate) if (!in_array($rate, $group['pricing'], true)) $group['pricing'][] = $rate;
                $groups[$key] = $group;
            }
        }
        $rows = array_values(array_map(static function ($row) {
            $row['known_cost_rub'] = round($row['known_cost_rub'], 12);
            $row['known_cost_usd']=round($row['known_cost_usd'],10);
            $row['estimated_cost_rub'] = ($row['unpriced_requests']||$row['unconverted_usd_requests']) ? null : $row['known_cost_rub'];
            return $row;
        }, $groups));
        $known = round(array_sum(array_column($rows, 'known_cost_rub')), 12);
        $usd=round(array_sum(array_column($rows,'known_cost_usd')),10);$usdRequests=array_sum(array_column($rows,'usd_requests'));
        $unconverted=array_sum(array_column($rows,'unconverted_cost_usd'));$unconvertedRequests=array_sum(array_column($rows,'unconverted_usd_requests'));
        $unpriced = array_sum(array_column($rows, 'unpriced_requests'));
        return ['rows'=>$rows, 'requests'=>array_sum(array_column($rows, 'requests')),
            'failed_requests'=>array_sum(array_column($rows, 'failed_requests')), 'unpriced_requests'=>$unpriced,
            'unconverted_cost_usd'=>$unconverted,'unconverted_usd_requests'=>$unconvertedRequests,'known_cost_usd'=>$usd,'usd_requests'=>$usdRequests,'unrecorded_turns'=>$missing, 'known_cost_rub'=>$known, 'estimated_cost_rub'=>($missing || $unpriced || $unconvertedRequests) ? null : $known, 'currency'=>'RUB'];
    }
}
