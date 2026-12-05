<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class CatalogKnowledgeDocument extends Model {
    protected $guarded=[];
    protected $casts=['text'=>'encrypted'];
}
