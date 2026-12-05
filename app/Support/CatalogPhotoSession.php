<?php
namespace App\Support;

use Illuminate\Database\Query\Builder;

/** Explicit provenance only: legacy web work is never inferred from product membership. */
final class CatalogPhotoSession
{
    public static function scope(Builder $query, string $uploadId, string $prefix=''): Builder
    {
        return $query->where(fn($q)=>$q->where($prefix.'upload_id',$uploadId)
            ->orWhere(fn($web)=>$web->where($prefix.'upload_id','like','web:%')->where($prefix.'payload->web_import_id',$uploadId)));
    }

    public static function owns(object $task, string $uploadId): bool
    {
        return $task->upload_id===$uploadId || (str_starts_with($task->upload_id,'web:')
            && (json_decode($task->payload??'{}',true)['web_import_id']??null)===$uploadId);
    }
}
