<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use App\Models\Catalog\Brand;
use App\Models\Catalog\Category;
use App\Models\Catalog\Product;
use Illuminate\Http\Request;
use Inertia\Inertia;

class StorefrontController extends Controller
{
    public function index(Request $request)
    {
        $organizationId = $this->storefrontOrganizationId();

        // Start building the query
        $query = Product::withoutGlobalScope('organization')->with([...$this->unscopedRelations(), 'primaryImage'])
            ->forOrganization($organizationId)
            ->active()
            ->inStock();

        // Search
        if ($request->filled('search')) {
            $query->search($request->search);
        }

        // Filter by category
        if ($request->filled('category')) {
            $query->byCategory($request->category);
        }

        // Filter by brand
        if ($request->filled('brand')) {
            $query->byBrand($request->brand);
        }

        // Filter by price range
        if ($request->filled('min_price') || $request->filled('max_price')) {
            $min = $request->min_price ?? 0;
            $max = $request->max_price ?? 999999;
            $query->priceRange($min, $max);
        }

        // Filter by product type
        if ($request->filled('type')) {
            $query->byType($request->type);
        }

        // Filter on sale items
        if ($request->boolean('on_sale')) {
            $query->where('msrp', '>', 0)
                ->whereColumn('msrp', '>', 'selling_price');
        }

        // Sorting
        $sortBy = $request->get('sort', 'newest');
        switch ($sortBy) {
            case 'price_low':
                $query->orderBy('selling_price', 'asc');
                break;
            case 'price_high':
                $query->orderBy('selling_price', 'desc');
                break;
            case 'name':
                $query->orderBy('name', 'asc');
                break;
            case 'popularity':
                $query->orderBy('total_sales', 'desc');
                break;
            case 'rating':
                $query->orderBy('average_rating', 'desc');
                break;
            case 'newest':
            default:
                $query->orderBy('created_at', 'desc');
                break;
        }

        // Pagination
        $perPage = min(max($request->integer('per_page', 12), 1), 48);
        $products = $query->paginate($perPage)->withQueryString()
            ->through(fn (Product $product) => $this->publicProduct($product));

        // Get filters data
        $categories = Category::withoutGlobalScope('organization')->forOrganization($organizationId)
            ->active()
            ->rootCategories()
            ->orderBy('name')
            ->get(['id', 'name', 'slug']);

        $brands = Brand::withoutGlobalScope('organization')->forOrganization($organizationId)
            ->active()
            ->orderBy('name')
            ->get(['id', 'name', 'slug']);

        return Inertia::render('Storefront/Index', [
            'products' => $products,
            'categories' => $categories,
            'brands' => $brands,
            'filters' => [
                'search' => $request->search,
                'category' => $request->category,
                'brand' => $request->brand,
                'min_price' => $request->min_price,
                'max_price' => $request->max_price,
                'type' => $request->type,
                'on_sale' => $request->boolean('on_sale'),
                'sort' => $sortBy,
                'per_page' => $perPage,
            ],
        ]);
    }

    public function show(Request $request, string $slug)
    {
        $organizationId = $this->storefrontOrganizationId();

        $product = Product::withoutGlobalScope('organization')->with([...$this->unscopedRelations(), 'images'])
            ->forOrganization($organizationId)
            ->active()
            ->where('slug', $slug)
            ->firstOrFail();

        $product->incrementViews();

        // Get related products (same category)
        $relatedProducts = Product::withoutGlobalScope('organization')->with([...$this->unscopedRelations(), 'primaryImage'])
            ->forOrganization($organizationId)
            ->active()
            ->inStock()
            ->where('category_id', $product->category_id)
            ->where('id', '!=', $product->id)
            ->limit(4)
            ->get()
            ->map(fn (Product $related) => $this->publicProduct($related));

        return Inertia::render('Storefront/Show', [
            'product' => $this->publicProduct($product, withDetails: true),
            'relatedProducts' => $relatedProducts,
        ]);
    }

    /**
     * The storefront belongs to the organization of the request's subdomain (set by
     * EnsureOrganizationExists), never to the visitor's own organization or the first one.
     */
    protected function storefrontOrganizationId(): int
    {
        abort_unless(app()->bound('current_organization'), 404);

        return (int) app('current_organization')->id;
    }

    /**
     * Category and brand carry the signed-in user's organization scope; a visitor from
     * another organization must still see this store's category and brand.
     */
    protected function unscopedRelations(): array
    {
        $unscoped = fn ($query) => $query->withoutGlobalScope('organization');

        return ['category' => $unscoped, 'brand' => $unscoped];
    }

    /**
     * The fields a public visitor may see; product rows also hold cost, supplier and
     * warehouse data that must never reach the storefront.
     */
    protected function publicProduct(Product $product, bool $withDetails = false): array
    {
        $data = [
            'id' => $product->id,
            'name' => $product->name,
            'slug' => $product->slug,
            'short_description' => $product->short_description,
            'msrp' => $product->msrp,
            'selling_price' => $product->selling_price,
            'formatted_price' => $product->formatted_price,
            'discount_percentage' => $product->discount_percentage,
            'is_on_sale' => $product->is_on_sale,
            'is_in_stock' => $product->is_in_stock,
            'primary_image_url' => $product->primary_image_url,
            'category' => $product->category?->only(['id', 'name', 'slug']),
            'brand' => $product->brand?->only(['id', 'name', 'slug']),
        ];

        if (! $withDetails) {
            return $data;
        }

        return $data + [
            'description' => $product->description,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'manage_stock' => $product->manage_stock,
            'stock_quantity' => $product->stock_quantity,
            'weight' => $product->weight,
            'length' => $product->length,
            'width' => $product->width,
            'height' => $product->height,
            'featured_image' => $product->featured_image,
            'images' => $product->images
                ->map(fn ($image) => $image->only(['id', 'url', 'thumbnail_url', 'alt_text']))
                ->values()
                ->all(),
        ];
    }
}
