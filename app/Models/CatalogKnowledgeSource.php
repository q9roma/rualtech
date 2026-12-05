<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class CatalogKnowledgeSource extends Model {
    protected $guarded=[];
    protected $casts=['metadata'=>'encrypted:array','discovered_at'=>'datetime','fetched_at'=>'datetime','verified_at'=>'datetime','expires_at'=>'datetime'];
    public function document() { return $this->belongsTo(CatalogKnowledgeDocument::class,'document_id'); }
}
