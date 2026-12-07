<?php

namespace App\Http\Controllers\Affiliate;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\Referral\ReferralLinkService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ProductController extends Controller
{
    /**
     * Tampilkan katalog produk digital aktif untuk afiliator.
     */
    public function index(Request $request): View
    {
        $search = mb_substr(trim(is_string($q = $request->query('q')) ? $q : ''), 0, 100);
        $selectedCategory = trim(is_string($cat = $request->query('category')) ? $cat : '');

        $categories = Product::active()
            ->whereNotNull('category')
            ->where('category', '!=', '')
            ->distinct()
            ->orderBy('category')
            ->pluck('category');

        if ($selectedCategory !== '' && ! $categories->contains($selectedCategory)) {
            $selectedCategory = '';
        }

        $products = Product::active()
            ->withCount('promoMaterials')
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%")
                    ->orWhere('category', 'like', "%{$search}%");
            }))
            ->when($selectedCategory !== '', fn (Builder $query) => $query->where('category', $selectedCategory))
            ->latest()
            ->paginate(9)
            ->withQueryString();

        $user = $request->user();
        $userLinks = $user->referralLinks()
            ->get()
            ->keyBy('product_id');

        return view('affiliate.products.index', compact(
            'products',
            'categories',
            'search',
            'selectedCategory',
            'userLinks',
        ));
    }

    /**
     * Generate referral link unik untuk produk bagi afiliator yang sedang login.
     */
    public function generateLink(Request $request, Product $product, ReferralLinkService $linkService): RedirectResponse
    {
        if (! $product->is_active) {
            return back()->with('error', 'Produk ini sedang tidak aktif dan belum dapat dipromosikan.');
        }

        $user = $request->user();

        $existingLink = $user->referralLinks()->where('product_id', $product->id)->first();
        if ($existingLink) {
            return back()
                ->with('status', 'Link referral sudah tersedia')
                ->with('status_detail', "Link referral Anda: {$existingLink->url()}");
        }

        $linkService->createOrGetForAffiliate($user, $product);

        return back()
            ->with('status', 'Link referral berhasil dibuat!')
            ->with('status_detail', "Link referral unik Anda untuk \"{$product->name}\" siap dibagikan.");
    }
}
