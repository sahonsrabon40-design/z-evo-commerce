<?php

namespace Database\Seeders;

// use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     *
     * Two tiers, on purpose:
     *
     *   - REQUIRED: data the shop cannot run without (settings, roles, the
     *     admin user, attributes, notification templates, delivery rates,
     *     districts, CMS templates/pages, report permissions). Safe in every
     *     environment, idempotent, and never invents a sale.
     *   - DEV ONLY: the catalogue/orders/traffic fixtures that make local
     *     screens look alive. In production these rows would be read by the
     *     report pages as real revenue, so they are gated on APP_ENV.
     *
     * A database that already holds fixture orders can be cleaned with
     * `php artisan demo:purge` (dry run) / `demo:purge --force`.
     */
    public function run()
    {
        $this->call([
            GeneralSettingSeeder::class,
            PermissionTableSeeder::class,
            CreateAdminUserSeeder::class,
            AttributeSeeder::class,
            NotificationTemplateSeeder::class,
            SmsGatewaySeeder::class,

            // Committed Adora images; idempotent by SHA-256 and useful in any
            // environment because the settings/catalogue rows reference them.
            SeedAssetSeeder::class,

            // Three fixed delivery rates and the district list: checkout and
            // the geography reports need them before the first real order.
            DevShippingChargeSeeder::class,

            // Landing templates and the CMS pages the footer/register link to.
            TemplateSeeder::class,
            LandingPageSeeder::class,
            StaticPageSeeder::class,

            // Report permissions. Runs after the roles exist, is idempotent,
            // and only adds links (never syncPermissions).
            ReportPermissionSeeder::class,
        ]);

        // Districts only: DevShippingChargeSeeder stays the single owner of
        // the delivery rates, so this pass never writes shipping_charges.
        (new DistrictShippingSeeder())->districtsOnly()->run();

        // Brand settings and the ten hero slides. It creates its own banner
        // category, so it does not depend on the demo decoration pass.
        $this->call(ZevoBrandSeeder::class);

        if (! app()->environment(['local', 'development', 'testing'])) {
            // Production gets a clean, empty shop: the owner imports the real
            // catalogue and the first real order starts the report history.
            return;
        }

        $this->call([
            VisitorsMasterDemoSeeder::class,
            EventLogsDemoSeeder::class,

            // The canonical product catalogue: 12 age categories, 30 products,
            // their gallery images, one default variant, variant_stocks and an
            // OPENING_BALANCE ledger entry per variant. Idempotent by slug/SKU.
            DevCatalogSeeder::class,
        ]);

        // Storefront decoration only (banners, services, homepage switches,
        // theme). DevCatalogSeeder is the single owner of products and
        // categories, so this pass must not seed a second catalog.
        (new StorefrontDemoSeeder())->decorationOnly()->run();

        $this->call([
            // 30 invoices placed through OrderPlacementService and moved
            // through OrderLifecycle, so the ledger and statuses are real.
            // Idempotent by invoice number; demo:purge removes them.
            DevOrderSeeder::class,

            // Returns, coupon attribution and courier shipments. Runs after
            // the orders because every fixture hangs off one of them.
            DevReportFixtureSeeder::class,

            // One live campaign per landing design for the public /campaign
            // pages and the admin campaign screens.
            LandingCampaignSeeder::class,
        ]);
    }
}
