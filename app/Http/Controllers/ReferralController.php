<?php

namespace App\Http\Controllers;

use App\Services\Referral\ReferralTracker;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * PIC: Muhammad Fadhil AL Fikry (feature/referral-tracking)
 */
class ReferralController extends Controller
{
    public function redirect(Request $request, string $code, ReferralTracker $tracker): RedirectResponse
    {
        $link = $tracker->eligibleLinks()->where('code', $code)->with('product')->firstOrFail();

        $visitor = $tracker->resolveVisitor($request);
        $click = $tracker->recordClick($link, $request, $visitor['id'], $visitor['from_cookie']);

        $target = $link->product
            ? route('shop.products.show', $link->product)
            : route('shop.home');

        return redirect($target)
            ->withCookie($tracker->makeCookie($link))
            ->withCookie($tracker->makeAttributionCookie($link, $click))
            ->withCookie($tracker->makeVisitorCookie($visitor['id']));
    }
}
