<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
class CatalogSpecificationProposal extends Model {
    use HasUuids;
    protected $guarded=[];
    protected $casts=['payload'=>'encrypted:array','expires_at'=>'datetime','applied_at'=>'datetime'];
}
