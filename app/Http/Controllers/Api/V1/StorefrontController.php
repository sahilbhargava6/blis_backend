<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\Storefront;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class StorefrontController extends Controller
{
    /**
     * Public endpoint to fetch storefront details and active products.
     */
    public function showPublicStorefront($store_slug)
    {
        $storefront = Storefront::where('store_slug', $store_slug)->first();

        if (!$storefront) {
            return response()->json(['message' => 'Storefront not found.'], 404);
        }

        $products = $storefront->products()->where('is_active', true)->get();

        return response()->json([
            'storefront' => $storefront,
            'products' => $products
        ]);
    }

    /**
     * Create or update storefront details for the authenticated member.
     */
    public function upsertStorefront(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $user = $request->user();
        $title = $request->input('title');
        
        // Auto-generate slug based on store name
        $slug = Str::slug($title);
        
        // Ensure slug is unique
        $originalSlug = $slug;
        $count = 1;
        while (Storefront::where('store_slug', $slug)->where('user_id', '!=', $user->id)->exists()) {
            $slug = $originalSlug . '-' . $count;
            $count++;
        }

        $storefront = Storefront::updateOrCreate(
            ['user_id' => $user->id],
            [
                'title' => $title,
                'description' => $request->input('description'),
                'store_slug' => $slug,
            ]
        );

        return response()->json([
            'message' => 'Storefront saved successfully.',
            'storefront' => $storefront
        ]);
    }

    /**
     * Upload product / menu items (handles local uploads).
     */
    public function uploadProduct(Request $request)
    {
        $user = $request->user();
        $storefront = Storefront::where('user_id', $user->id)->first();

        if (!$storefront) {
            return response()->json(['message' => 'Please create a storefront before uploading products.'], 422);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'price' => 'required|numeric|min:0',
            'image' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048', // 2MB max
            'is_active' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $imageUrl = null;
        if ($request->hasFile('image')) {
            // Upload to local storage 'public/products' disk directory
            $path = $request->file('image')->store('products', 'public');
            $imageUrl = Storage::url($path);
        }

        $product = Product::create([
            'storefront_id' => $storefront->id,
            'name' => $request->input('name'),
            'description' => $request->input('description'),
            'price' => $request->input('price'),
            'image_url' => $imageUrl,
            'is_active' => $request->input('is_active', true),
        ]);

        return response()->json([
            'message' => 'Product uploaded successfully.',
            'product' => $product
        ], 201);
    }
}
