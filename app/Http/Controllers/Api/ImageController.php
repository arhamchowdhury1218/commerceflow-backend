<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use Illuminate\Http\Request;
use CloudinaryLabs\CloudinaryLaravel\Facades\Cloudinary;

class ImageController extends Controller
{
    // POST /api/products/{product}/images
    // Upload one image and add it to the product's images array
    public function upload(Request $request, Product $product)
    {
        // Authorization check
        if ($product->business_id !== $request->user()->business->id) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $request->validate([
            'image' => 'required|image|mimes:jpeg,png,jpg,webp|max:5120',
            // max:5120 = 5MB maximum file size
        ]);

        try {
            // Upload to Cloudinary
            // folder: organizes images in Cloudinary dashboard
            $result = Cloudinary::upload(
                $request->file('image')->getRealPath(),
                [
                    'folder'         => 'commerceflow/products',
                    'transformation' => [
                        'quality' => 'auto',
                        // auto quality reduces file size without visible loss
                        'fetch_format' => 'auto',
                        // auto format serves WebP to browsers that support it
                    ],
                ]
            );

            $imageUrl = $result->getSecurePath();
            // getSecurePath() returns the HTTPS URL of the uploaded image

            // Add to product's images array
            $images   = $product->images ?? [];
            $images[] = $imageUrl;

            $product->update(['images' => $images]);

            return response()->json([
                'message'   => 'Image uploaded successfully',
                'image_url' => $imageUrl,
                'images'    => $images,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'error'   => 'Upload failed',
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    // DELETE /api/products/{product}/images
    // Remove one image from the product's images array
    public function delete(Request $request, Product $product)
    {
        if ($product->business_id !== $request->user()->business->id) {
            return response()->json(['error' => 'Unauthorized'], 403);
        }

        $request->validate([
            'image_url' => 'required|string',
        ]);

        // Remove the URL from the images array
        $images = collect($product->images ?? [])
            ->filter(fn($url) => $url !== $request->image_url)
            ->values()
            ->toArray();

        $product->update(['images' => $images]);

        // Optionally delete from Cloudinary too
        // Extract public_id from URL and delete
        try {
            $publicId = $this->extractPublicId($request->image_url);
            if ($publicId) {
                Cloudinary::destroy($publicId);
            }
        } catch (\Exception $e) {
            // If Cloudinary delete fails, still return success
            // The image is already removed from our database
        }

        return response()->json([
            'message' => 'Image removed',
            'images'  => $images,
        ]);
    }

    // Helper — extract Cloudinary public_id from URL
    // URL: https://res.cloudinary.com/cloud/image/upload/v123/commerceflow/products/abc.jpg
    // Returns: commerceflow/products/abc
    private function extractPublicId(string $url): ?string
    {
        preg_match('/upload\/(?:v\d+\/)?(.+)\.[a-z]+$/', $url, $matches);
        return $matches[1] ?? null;
    }
}
