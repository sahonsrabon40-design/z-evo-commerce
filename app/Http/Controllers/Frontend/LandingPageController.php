<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Models\LandingPage;
use App\Models\Template;

class LandingPageController extends Controller
{
    public function show($slug)
    {
        $landingPage = LandingPage::with('template')
            ->where('slug', $slug)
            ->where('status', 1)
            ->firstOrFail();

        // Get template view name
        $templateView = 'templates.' . $landingPage->template->view_name;
        
        // Check if template view exists, otherwise stop with a 404.
        if (!view()->exists($templateView)) {
            abort(404, 'Template view not found: ' . $templateView);
        }

        $tpl = \App\Support\LandingTemplateVars::make($landingPage, $landingPage->template, null);

        // Direct landing pages previously passed no campaign context, so the
        // event layer skipped ViewContent and Lead entirely. The page's own
        // slug/product/price are the honest attribution here; campaign_id is
        // null unless the page's extra_fields names a real campaign.
        $campaignTracking = [
            'id' => $tpl->campaignId(),
            'slug' => $landingPage->slug,
            'name' => $landingPage->title,
            'template' => $landingPage->template->view_name ?? 'default',
            'product_id' => $tpl->productId(),
            'product_name' => $tpl->productName(),
            'price' => $tpl->priceCurrentNumber(),
            'regular_price' => $tpl->priceOldNumber(),
            'price_source' => 'landing',
            'campaign_active' => true,
            'currency' => 'BDT',
        ];

        $seoModel = $landingPage;

        return view($templateView, compact('landingPage', 'tpl', 'campaignTracking', 'seoModel'));
    }

    public function index()
    {
        $landingPages = LandingPage::with('template')
            ->where('status', 1)
            ->orderBy('sort_order', 'asc')
            ->get();

        return view('frontend.landing-pages.index', compact('landingPages'));
    }
}
