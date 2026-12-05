<?php

namespace App\Admin\Ai;

use App\Models\User;
use Illuminate\Http\Client\Response;

/** Request-local accounting. Only scalar counters leave this class, never provider payloads. */
final class CatalogApiUsage
{
    private const KEY = 'catalog_api_usage';

    public static function canView(?User $user): bool
    {
        // Deliberately independent of canAccessAdmin(): future staff may enter the panel.
        return $user?->is_admin === true;
    }

    public static function begin(): void
    {
        request()->attributes->set(self::KEY, []);
    }

    public static function end(): void
    {
        request()->attributes->remove(self::KEY);
    }

    /** Wrap each actual HTTP attempt, after cache/budget checks and inside retry loops. */
    public static function send(string $service, string $tool, string $destination, callable $send, ?string $model = null): Response
    {
        $operation=$send;
        $send=fn()=>CatalogDescriptionDiagnostics::measure('http.'.$service.'.'.$tool,$operation);
        if (!request()->attributes->has(self::KEY)) return $send();
        $rows = request()->attributes->get(self::KEY);
        $index = count($rows);
        $rows[] = [
            'service' => $service, 'tool' => $tool,
            'accounting_version'=>2,
            'destination' => strtolower((string)parse_url($destination, PHP_URL_HOST)),
            'model' => $model, 'failed' => true, 'estimated_cost_rub' => null,
            'input_tokens' => null, 'output_tokens' => null, 'credits' => null,
            'unpriced_reasons' => ['request_failed'],
        ];
        request()->attributes->set(self::KEY, $rows);
        self::persistAttempt();
        $night = now('Europe/Moscow')->hour < 8;
        $startedAt=now()->toIso8601String();
        try {
            $response = $send();
            $row = $rows[$index];
            $row['failed'] = !$response->successful();
            // Direct website reads are streamed; accounting must not consume their body.
            if (in_array($service, ['reg', 'deepseek', 'tavily'], true) && strlen($response->body()) <= 1500000) {
                $row['input_tokens'] = self::number($response->json('usage.prompt_tokens'));
                $row['output_tokens'] = self::number($response->json('usage.completion_tokens'));
                $row['credits'] = self::number($response->json('usage.credits'));
                // The provider may resolve a requested alias to a different billed model.
                $actualModel = $response->json('model');
                if (in_array($service, ['reg', 'deepseek'], true) && is_string($actualModel) && preg_match('/^[a-zA-Z0-9_.:\/-]{1,150}$/D', $actualModel)) {
                    $row['model'] = $actualModel;
                }
            }
            $row['estimated_cost_rub'] = self::estimate($row, $response->status(), $night);
            $row['pricing'] = $service === 'reg' && $row['estimated_cost_rub'] !== null ? self::regPricing($row['model']) : null;
            unset($row['unpriced_reasons']);
            if($service==='deepseek')$row=array_replace($row,CatalogDeepSeekPricing::quote($row,$response,$startedAt));
            if(isset($row['estimated_cost_usd'])) {
                if($row['estimated_cost_usd']==0)$row['estimated_cost_rub']=0.0;
                elseif($fx=CatalogExchangeRate::usdRub()) {
                    $row['estimated_cost_rub']=$row['estimated_cost_usd']*$fx['rate'];
                    $row['pricing']['exchange_rate']=$fx;
                }
            }
            $row['unpriced_reasons'] = isset($row['estimated_cost_usd'])?[]:($row['unpriced_reasons']??self::unpricedReasons($row));
            if($service!=='deepseek')$row['unpriced_reasons']=self::unpricedReasons($row);
            $rows = request()->attributes->get(self::KEY);
            $rows[$index] = $row;
            request()->attributes->set(self::KEY, $rows);
            self::persistAttempt();
            return $response;
        } catch (\Throwable $error) {
            // The attempt remains counted. A timeout does not prove the provider charged zero.
            throw $error;
        }
    }

    private static function persistAttempt():void
    {
        $execution=request()->attributes->get('catalog_execution_id');
        $conversation=request()->input('conversation_id');
        if(!$execution || !$conversation || !auth()->id())return;
        \Illuminate\Support\Facades\DB::transaction(function()use($execution,$conversation){
            $c=\App\Models\CatalogConversation::where('user_id',auth()->id())->lockForUpdate()->find($conversation);
            if(!$c)return;
            $state=$c->state;
            $state['execution_api_usage'][$execution]=self::snapshot();
            $state['execution_api_usage']=array_slice($state['execution_api_usage'],-10,null,true);
            $c->update(['state'=>$state]);
        });
    }

    private static function number(mixed $value): ?float
    {
        return is_numeric($value) && is_finite((float)$value) && (float)$value >= 0 ? (float)$value : null;
    }

    private static function estimate(array $row, int $status, bool $night): ?float
    {
        if (in_array($row['service'], ['website', 'wikidata'], true)) return 0.0;
        if ($row['service'] === 'yandex' && (in_array($status, [401, 403], true) || $status >= 500)) return 0.0;
        if ($status < 200 || $status >= 300) return null;
        if ($row['service'] === 'yandex') {
            $key = match ($row['tool']) {
                'web.search' => $night ? 'web_night_rub' : 'web_day_rub',
                'image.search' => 'image_rub',
                'gen.search' => 'generative_rub',
                default => null,
            };
            return $key ? self::number(config('catalog-api-pricing.yandex.'.$key)) : null;
        }
        if ($row['service'] === 'reg') {
            // A model switch must never silently reuse another model's tariff.
            $rates = config('catalog-api-pricing.reg.models', [])[$row['model']] ?? [];
            $input = self::number($rates['input_per_million_rub'] ?? null);
            $output = self::number($rates['output_per_million_rub'] ?? null);
            if ($input === null || $output === null || $row['input_tokens'] === null || $row['output_tokens'] === null) return null;
            return ($input * $row['input_tokens'] + $output * $row['output_tokens']) / 1000000;
        }
        if ($row['service'] === 'tavily') {
            $rate = self::number(config('catalog-api-pricing.tavily.credit_rub'));
            return $rate !== null && $row['credits'] !== null ? $rate * $row['credits'] : null;
        }
        return null;
    }

    private static function unpricedReasons(array $row): array
    {
        if ($row['estimated_cost_rub'] !== null) return [];
        if ($row['failed']) return ['request_failed'];
        if ($row['service'] !== 'reg') return ['missing_usage_or_tariff'];
        $rates = config('catalog-api-pricing.reg.models', [])[$row['model']] ?? [];
        $reasons = [];
        if (self::number($rates['input_per_million_rub'] ?? null) === null || self::number($rates['output_per_million_rub'] ?? null) === null) $reasons[] = 'missing_model_tariff';
        if ($row['input_tokens'] === null || $row['output_tokens'] === null) $reasons[] = 'missing_tokens';
        return $reasons;
    }

    private static function regPricing(?string $model): ?array
    {
        $rates = config('catalog-api-pricing.reg.models', [])[$model] ?? [];
        $input = self::number($rates['input_per_million_rub'] ?? null);
        $output = self::number($rates['output_per_million_rub'] ?? null);
        if ($input === null || $output === null) return null;
        return ['model' => $model, 'input_per_million_rub' => $input, 'output_per_million_rub' => $output,
            'source' => $rates['source'] ?? 'configured_contract', 'cached_input_policy' => 'base_input_rate'];
    }

    /** Backfill only wholly unpriced REG aggregates. Legacy sums do not prove token coverage. */
    public static function reestimateHistoricalTokens(array $usage): array
    {
        foreach ($usage['rows'] as &$row) {
            if (($row['service'] ?? null) !== 'reg' || isset($row['historical_token_estimate'])
                || ($row['known_cost_rub'] ?? 0) != 0 || ($row['requests'] ?? 0) < 1
                || ($row['unpriced_requests'] ?? 0) !== $row['requests']) continue;
            $pricing = self::regPricing($row['model'] ?? null);
            $input = self::number($row['input_tokens'] ?? null);
            $output = self::number($row['output_tokens'] ?? null);
            if (!$pricing || $input === null || $output === null || $input + $output <= 0) continue;
            $row['historical_token_estimate'] = ['basis' => 'saved_aggregate_tokens', 'estimated_at' => now()->toIso8601String(),
                'original_known_cost_rub' => $row['known_cost_rub'], 'original_unpriced_requests' => $row['unpriced_requests'],
                'pricing' => $pricing];
            $row['known_cost_rub'] = round(($input * $pricing['input_per_million_rub'] + $output * $pricing['output_per_million_rub']) / 1000000, 6);
            $row['pricing'] = [$pricing];
            // Missing token counters were historically summed as zero. Never mark this as a full total.
            $row['estimated_cost_rub'] = null;
            $row['unpriced_reasons'] = ['historical_token_coverage_unknown'];
            if (($row['failed_requests'] ?? 0) > 0) $row['unpriced_reasons'][] = 'request_failed';
        }
        unset($row);
        $usage['known_cost_rub'] = round(array_sum(array_column($usage['rows'], 'known_cost_rub')), 6);
        $usage['estimated_cost_rub'] = ($usage['unpriced_requests']||($usage['unconverted_usd_requests']??$usage['usd_requests']??0)) ? null : $usage['known_cost_rub'];
        return $usage;
    }

    public static function snapshot(): array
    {
        $groups = [];
        foreach (request()->attributes->get(self::KEY, []) as $row) {
            $key = json_encode([$row['service'], $row['tool'], $row['destination'], $row['model']]);
            $group = $groups[$key] ?? [
                ...array_intersect_key($row, array_flip(['service', 'tool', 'destination', 'model','accounting_version'])),
                'requests' => 0, 'failed_requests' => 0, 'unpriced_requests' => 0,
                'known_cost_rub' => 0.0, 'input_tokens' => 0, 'output_tokens' => 0, 'credits' => 0,
                'known_cost_usd'=>0.0,'usd_requests'=>0,'cache_hit_tokens'=>0,'cache_miss_tokens'=>0,'missing_usage_requests'=>0,
                'unconverted_cost_usd'=>0.0,'unconverted_usd_requests'=>0,
                'unpriced_reasons' => [],
                'pricing' => [],
            ];
            $group['requests']++;
            $group['failed_requests'] += (int)$row['failed'];
            $group['unpriced_requests'] += (int)($row['estimated_cost_rub'] === null && !isset($row['estimated_cost_usd']));
            $group['known_cost_rub'] += $row['estimated_cost_rub'] ?? 0;
            $group['known_cost_usd'] += $row['estimated_cost_usd'] ?? 0;
            $group['usd_requests'] += (int)isset($row['estimated_cost_usd']);
            if(isset($row['estimated_cost_usd'])&&$row['estimated_cost_rub']===null){$group['unconverted_cost_usd']+=$row['estimated_cost_usd'];$group['unconverted_usd_requests']++;}
            if($row['tool']==='chat.completions' && ($row['input_tokens']===null||$row['output_tokens']===null||($row['service']==='deepseek'&&(!isset($row['cache_hit_tokens'])||!isset($row['cache_miss_tokens'])))))$group['missing_usage_requests']++;
            $group['unpriced_reasons'] = array_values(array_unique([...$group['unpriced_reasons'], ...$row['unpriced_reasons']]));
            if (($row['pricing'] ?? null) && !in_array($row['pricing'], $group['pricing'], true)) $group['pricing'][] = $row['pricing'];
            foreach (['input_tokens', 'output_tokens', 'credits','cache_hit_tokens','cache_miss_tokens'] as $metric) $group[$metric] += $row[$metric] ?? 0;
            $groups[$key] = $group;
        }
        $rows = array_values(array_map(function ($row) {
            $row['known_cost_rub'] = round($row['known_cost_rub'], 12);
            $row['known_cost_usd']=round($row['known_cost_usd'],10);
            $row['estimated_cost_rub'] = ($row['unpriced_requests']||$row['unconverted_usd_requests']) ? null : $row['known_cost_rub'];
            return $row;
        }, $groups));
        $unknown = array_sum(array_column($rows, 'unpriced_requests'));
        $known = round(array_sum(array_column($rows, 'known_cost_rub')), 12);
        $usd=round(array_sum(array_column($rows,'known_cost_usd')),10);$usdRequests=array_sum(array_column($rows,'usd_requests'));
        $unconverted=array_sum(array_column($rows,'unconverted_cost_usd'));$unconvertedRequests=array_sum(array_column($rows,'unconverted_usd_requests'));
        return ['rows' => $rows, 'requests' => array_sum(array_column($rows, 'requests')),
            'failed_requests' => array_sum(array_column($rows, 'failed_requests')),
            'unpriced_requests' => $unknown, 'known_cost_rub' => $known,
            'known_cost_usd'=>$usd,'usd_requests'=>$usdRequests,
            'unconverted_cost_usd'=>$unconverted,'unconverted_usd_requests'=>$unconvertedRequests,
            'estimated_cost_rub' => ($unknown||$unconvertedRequests) ? null : $known, 'currency' => 'RUB'];
    }

    public static function forViewer(?User $user): array
    {
        return self::canView($user) ? ['api_usage' => self::snapshot()] : [];
    }

    /** Also removes older research counters from cards for future non-admin staff. */
    public static function redact(array $value): array
    {
        foreach ($value as $key => $item) {
            if (in_array($key, ['api_usage', 'usage', 'estimated_cost_rub'], true)) unset($value[$key]);
            elseif (is_array($item)) $value[$key] = self::redact($item);
        }
        return $value;
    }
}
