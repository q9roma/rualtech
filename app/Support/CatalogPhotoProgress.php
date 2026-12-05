<?php
namespace App\Support;

use Illuminate\Support\Collection;

/** One current state per product; task attempts and image candidates are not products. */
final class CatalogPhotoProgress
{
    public static function representatives(Collection $tasks): Collection
    {
        // An unfinished task must not disappear behind a later failed search.
        $priority=array_flip(['processing','queued','retry','review','ready']);
        return $tasks->reject(fn($task)=>$task->status==='superseded')->groupBy('product_id')
            ->map(fn($group)=>$group->sort(function($a,$b)use($priority){
                return (($priority[$a->status]??5)<=>($priority[$b->status]??5)) ?: ($b->id<=>$a->id);
            })->first());
    }

    public static function totals(array $counts): array
    {
        $total=array_sum(array_diff_key($counts,['superseded'=>true]));
        $pending=array_sum(array_intersect_key($counts,array_flip(['queued','processing','retry'])));
        $notStarted=(int)($counts['not_started']??0);
        return ['total'=>$total,'started'=>$total-$notStarted,'pending'=>$pending,'notStarted'=>$notStarted,
            'completed'=>$total-$pending-$notStarted];
    }
}
