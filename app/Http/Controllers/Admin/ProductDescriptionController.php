<?php

namespace App\Http\Controllers\Admin;

use App\Admin\Descriptions\DescriptionGenerator;
use App\Admin\Ai\CatalogApiUsage;
use App\Http\Controllers\Controller;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

class ProductDescriptionController extends Controller
{
    public function __invoke(Request $request, DescriptionGenerator $generator): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'mode' => ['nullable', 'in:auto,demo'],
            'product_id' => ['nullable', 'integer', 'min:1'],
            'name' => ['nullable', 'string', 'max:255'],
            'brand' => ['nullable', 'string', 'max:255'],
            'specifications' => ['present', 'array', 'max:100'],
            'specifications.*' => ['array:name,value'],
            'specifications.*.name' => ['required', 'string', 'max:255'],
            'specifications.*.value' => ['required', 'string', 'max:2000'],
        ], [
            'specifications.*.name.required' => 'Заполните название каждой характеристики или удалите пустую строку.',
            'specifications.*.value.required' => 'Заполните значение каждой характеристики или удалите пустую строку.',
            'specifications.max' => 'Допустимо не более 100 характеристик.',
        ]);
        $validator->after(function ($validator) use ($request) {
            if ($validator->errors()->isNotEmpty()) return;
            $length = mb_strlen($request->input('name') ?? '') + mb_strlen($request->input('brand') ?? '');
            foreach ($request->input('specifications', []) as $row) $length += mb_strlen($row['name']) + mb_strlen($row['value']);
            if ($length > 18000) $validator->errors()->add('specifications', 'Слишком много текста для черновика. Сократите характеристики до 18 000 символов.');
        });
        $data = $validator->validate();
        if (! empty($data['product_id'])) Gate::authorize('update', Product::findOrFail($data['product_id']));
        else Gate::authorize('create', Product::class);

        // Unsaved form values are intentional. Never save a product or send its existing description.
        $facts = ['name' => $data['name'] ?? null, 'brand' => $data['brand'] ?? null, 'specifications' => $data['specifications']];
        CatalogApiUsage::begin();
        try {
            if (($data['mode'] ?? 'auto') === 'demo') $generator = app(\App\Admin\Descriptions\DemoDescriptionGenerator::class);
            return response()->json([...$generator->generate($facts)->jsonSerialize(),'answered_at'=>now()->toIso8601String(),...CatalogApiUsage::forViewer($request->user())]);
        } catch (\App\Admin\Descriptions\DescriptionProviderException $error) {
            return response()->json(['message' => $error->getMessage(),...CatalogApiUsage::forViewer($request->user())], 503);
        } catch (\RuntimeException $error) {
            return response()->json(['message' => 'Не удалось подготовить черновик. Попробуйте ещё раз.',...CatalogApiUsage::forViewer($request->user())], 503);
        } finally {
            CatalogApiUsage::end();
        }
    }
}
