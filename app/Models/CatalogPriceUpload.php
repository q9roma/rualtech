<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CatalogPriceUpload extends Model
{
    public $incrementing = false;
    protected $keyType = 'string';
    protected $guarded = [];
    protected $casts = ['summary' => 'array', 'safety' => 'array', 'data'=>'array', 'archived_at'=>'datetime'];
    public function hasAppliedResults(): bool {
        $batch=$this->summary['batch_id']??null;
        return $this->status==='completed' || ($batch && \Illuminate\Support\Facades\DB::table('catalog_import_batches')->where('id',$batch)->exists());
    }
    public function directory(): string { return $this->storage_directory ?: 'catalog-prices/'.$this->user_id.'/'.$this->id; }
}
