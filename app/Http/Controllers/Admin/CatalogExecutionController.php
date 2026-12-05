<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller;
use App\Models\{CatalogConversation,Product};
use App\Admin\Ai\CatalogExecution;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
final class CatalogExecutionController extends Controller {
    private function conversation(Request $r,string $id):CatalogConversation {
        Gate::authorize('viewAny',Product::class);
        return CatalogConversation::where('user_id',$r->user()->id)->findOrFail($id);
    }
    public function create(Request $r,string $conversation){
        $data=$r->validate(['execution_id'=>['sometimes','uuid']]);
        $run=CatalogExecution::register($data['execution_id']??(string)Str::uuid(),$this->conversation($r,$conversation));
        return response()->json(['execution'=>CatalogExecution::publicState($run)],201);
    }
    public function run(Request $r,string $conversation,string $execution){
        $input=$r->validate(['active_import_id'=>['nullable','uuid'],'message'=>['required','string','min:2','max:1000'],
            'draft_choice'=>['sometimes','array:product_id,draft_token,version'],'draft_choice.product_id'=>['required_with:draft_choice','integer'],
            'draft_choice.draft_token'=>['required_with:draft_choice','string','max:100'],'draft_choice.version'=>['required_with:draft_choice','string','size:64'],
            'selected_draft_token'=>['sometimes','uuid'],
            'selected_product_ids'=>['sometimes','array','max:1'],'selected_product_ids.*'=>['required','integer','min:1'],
            'quoted_context'=>['nullable','array:text,conversation_id,turn_index,role'],
            'quoted_context.text'=>['required_with:quoted_context','string','min:1','max:1500'],
            'quoted_context.conversation_id'=>['nullable','uuid'],'quoted_context.turn_index'=>['required_with:quoted_context','integer','min:0'],
            'quoted_context.role'=>['required_with:quoted_context','in:user,assistant']]);
        $c=$this->conversation($r,$conversation);
        foreach($input['selected_product_ids']??[] as $id)Gate::authorize('view',Product::findOrFail($id));
        return response()->json(['execution'=>CatalogExecution::publicState(CatalogExecution::enqueue($execution,$c,$input))],202);
    }
    public function show(Request $r,string $conversation,string $execution){return response()->json(['execution'=>CatalogExecution::publicState(CatalogExecution::owned($execution,$this->conversation($r,$conversation)))]);}
    public function cancel(Request $r,string $conversation,string $execution){
        $run=CatalogExecution::cancel($execution,$this->conversation($r,$conversation));
        return response()->json(['execution'=>CatalogExecution::publicState($run)],$run['status']==='cancel_requested'?202:200);
    }
}
