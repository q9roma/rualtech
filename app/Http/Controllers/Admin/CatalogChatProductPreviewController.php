<?php
namespace App\Http\Controllers\Admin;

use App\Admin\Ai\CatalogChatTools;
use App\Http\Controllers\Controller;
use App\Models\Product;
use Illuminate\Support\Facades\Gate;

class CatalogChatProductPreviewController extends Controller
{
    public function __invoke(Product $product)
    {
        Gate::authorize('viewAny', Product::class);
        Gate::authorize('view', $product);
        $product->loadMissing('catalogCategory.parent');
        $dto=\App\Support\Storefront::product($product);
        $descriptionText=\App\Admin\Search\CatalogText::forProduct($product);
        return response()->json(['form'=>app(ResourceController::class)->embeddedProductData($product),'product'=>[...app(CatalogChatTools::class)->card($product),
            'description_origin'=>$descriptionText['origin'],'existing_description'=>$descriptionText['effective'],
            ...array_intersect_key($dto,array_flip(['images','imagePreviews','imageBackgrounds','category','categoryTone'])),
            'image'=>$dto['images'][0]??null], 'description'=>(string)$product->description, 'specifications'=>$product->specifications??[]]);
    }
}
