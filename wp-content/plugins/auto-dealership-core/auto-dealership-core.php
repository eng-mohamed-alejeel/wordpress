<?php
/**
 * Plugin Name: Auto Dealership Core
 * Description: Shared business capabilities and audit foundation for the dealership platform.
	 * Author: Mohamed Alejeel
	 * Author URI: https://mohamedalejeel.odoo.com/
	 * Copyright: Copyright (c) 2026 Mohamed Alejeel
	 * License: GPL-2.0-or-later
	 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Version: 1.78.5
 * Requires at least: 6.7
 * Requires PHP: 8.0
 * Text Domain: auto-dealership-core
 */

defined( 'ABSPATH' ) || exit;

define( 'ADC_VERSION', '1.78.5' );
define( 'ADC_FILE', __FILE__ );
define( 'ADC_PATH', plugin_dir_path( __FILE__ ) );

// Third-party libraries are packaged with the plugin for production-safe server rendering.
if ( is_readable( ADC_PATH . 'vendor/autoload.php' ) ) {
	require_once ADC_PATH . 'vendor/autoload.php';
}

require_once ADC_PATH . 'src/Cache/CacheManager.php';
require_once ADC_PATH . 'src/Core/ProductSetup.php';
require_once ADC_PATH . 'src/Content/TextCatalog.php';

// Keep the previous PHP class name available to third-party extensions during the transition.
if ( ! class_exists( 'AutoDealership\\Content\\CopyCatalog', false ) ) {
	class_alias( 'AutoDealership\\Content\\TextCatalog', 'AutoDealership\\Content\\CopyCatalog' );
}

\AutoDealership\Content\TextCatalog::boot();
require_once ADC_PATH . 'src/Core/CurrencySettings.php';
require_once ADC_PATH . 'src/Core/BranchLocations.php';
\AutoDealership\Core\BranchLocations::boot();
require_once ADC_PATH . 'src/Core/AboutPage.php';
\AutoDealership\Core\AboutPage::boot();
require_once ADC_PATH . 'src/Content/SiteContent.php';
require_once ADC_PATH . 'src/Content/StructuredPage.php';
require_once ADC_PATH . 'src/Content/HomeDiscovery.php';
require_once ADC_PATH . 'src/Content/ContentTransfer.php';
require_once ADC_PATH . 'src/Admin/SiteContentPage.php';
require_once ADC_PATH . 'src/Admin/EditorialContentPage.php';
\AutoDealership\Content\SiteContent::boot();
\AutoDealership\Content\StructuredPage::boot();
\AutoDealership\Content\ContentTransfer::boot();
\AutoDealership\Admin\SiteContentPage::boot();
\AutoDealership\Admin\EditorialContentPage::boot();
require_once ADC_PATH . 'src/Core/UpdateCompatibility.php';
\AutoDealership\Core\UpdateCompatibility::boot();
require_once ADC_PATH . 'src/Mail/Transport.php';
require_once ADC_PATH . 'src/Mail/PasswordReset.php';
\AutoDealership\Core\ProductSetup::boot();
\AutoDealership\Core\CurrencySettings::boot();

require_once ADC_PATH . 'src/Core/Capabilities.php';
require_once ADC_PATH . 'src/Core/Localization.php';
require_once ADC_PATH . 'src/Core/SuccessNotices.php';
\AutoDealership\Core\SuccessNotices::boot();
\AutoDealership\Core\Localization::boot();
require_once ADC_PATH . 'src/Core/Typography.php';
\AutoDealership\Core\Typography::boot();
require_once ADC_PATH . 'src/Core/BrandIdentity.php';
require_once ADC_PATH . 'src/Core/BrandLogo.php';
\AutoDealership\Core\BrandLogo::boot();
require_once ADC_PATH . 'src/Core/BrandPalette.php';
\AutoDealership\Core\BrandPalette::boot();
require_once ADC_PATH . 'src/Core/BrandCustomizer.php';
\AutoDealership\Core\BrandCustomizer::boot();
require_once ADC_PATH . 'src/Core/BrandColorLibrary.php';
\AutoDealership\Core\BrandColorLibrary::boot();
\AutoDealership\Core\BrandIdentity::boot();
require_once ADC_PATH . 'src/Core/ConfigurationService.php';
require_once ADC_PATH . 'src/Accounts/CustomerAccount.php';
require_once ADC_PATH . 'src/Accounts/PasswordRecovery.php';
\AutoDealership\Accounts\PasswordRecovery::boot();
require_once ADC_PATH . 'src/Accounts/BrandedMail.php';
require_once ADC_PATH . 'src/Accounts/EmailVerification.php';
require_once ADC_PATH . 'src/Accounts/VerificationExperience.php';
\AutoDealership\Accounts\EmailVerification::protect_accounts();
require_once ADC_PATH . 'src/Leads/NewsletterService.php';
require_once ADC_PATH . 'src/Admin/NewsletterPage.php';
require_once ADC_PATH . 'src/Accounts/CustomerRequestView.php';
require_once ADC_PATH . 'src/Content/ContentRegistry.php';
require_once ADC_PATH . 'src/Content/EditorialPageSetup.php';
require_once ADC_PATH . 'src/Content/PublicShortcodes.php';
require_once ADC_PATH . 'src/Content/ComponentEditor.php';
\AutoDealership\Content\ComponentEditor::boot();
require_once ADC_PATH . 'src/Content/PublicEditorialTranslations.php';
require_once ADC_PATH . 'src/Content/StoredTranslations.php';
require_once ADC_PATH . 'src/Content/TermTranslations.php';
require_once ADC_PATH . 'src/Admin/StoredTranslationsPage.php';
require_once ADC_PATH . 'src/Admin/TextStudioPage.php';
if ( ! class_exists( 'AutoDealership\\Admin\\CopyStudioPage', false ) ) {
	class_alias( 'AutoDealership\\Admin\\TextStudioPage', 'AutoDealership\\Admin\\CopyStudioPage' );
}
require_once ADC_PATH . 'src/Content/PublicStructuredData.php';
require_once ADC_PATH . 'src/SEO/PublicSeo.php';
require_once ADC_PATH . 'src/SEO/SeoHealth.php';
require_once ADC_PATH . 'src/Content/PublicOfferView.php';
require_once ADC_PATH . 'src/Cache/OfferCache.php';
require_once ADC_PATH . 'src/Content/PublicVehicleView.php';
require_once ADC_PATH . 'src/Content/HomePageView.php';
require_once ADC_PATH . 'src/Audit/AuditLog.php';
require_once ADC_PATH . 'src/Content/PostMetaStore.php';
require_once ADC_PATH . 'src/Content/VehiclePostEditor.php';
require_once ADC_PATH . 'src/Content/CatalogPublishingService.php';
require_once ADC_PATH . 'src/Admin/CatalogPublishingPage.php';
require_once ADC_PATH . 'src/Content/OfferPublishingService.php';
require_once ADC_PATH . 'src/Admin/OfferPublishingPage.php';
\AutoDealership\Admin\OfferPublishingPage::boot();
\AutoDealership\Admin\CatalogPublishingPage::boot();
require_once ADC_PATH . 'src/Content/OfferPostEditor.php';
require_once ADC_PATH . 'src/Database/SchemaInspector.php';
require_once ADC_PATH . 'src/Database/Schema.php';
require_once ADC_PATH . 'src/Database/Transaction.php';
require_once ADC_PATH . 'src/Database/SchemaGuard.php';
require_once ADC_PATH . 'src/Operations/OutboxService.php';
require_once ADC_PATH . 'src/Operations/FollowUpNotifications.php';
require_once ADC_PATH . 'src/Operations/AdministrativeAlert.php';
require_once ADC_PATH . 'src/Operations/JobRuntime.php';
require_once ADC_PATH . 'src/Operations/AdminDiagnostics.php';
\AutoDealership\Operations\JobRuntime::boot();
require_once ADC_PATH . 'src/Sales/OnyxDocuments.php';
require_once ADC_PATH . 'src/Sales/SaudiInvoiceDraftValidator.php';
require_once ADC_PATH . 'src/Sales/SaudiInvoiceProfile.php';
require_once ADC_PATH . 'src/Sales/SaudiInvoiceDraftService.php';
require_once ADC_PATH . 'src/Integrations/AdapterContract.php';
require_once ADC_PATH . 'src/Integrations/AdapterReadinessContract.php';
require_once ADC_PATH . 'src/Integrations/ReconciliationContract.php';
require_once ADC_PATH . 'src/Integrations/ProviderResult.php';
require_once ADC_PATH . 'src/Integrations/IntegrationRegistry.php';
require_once ADC_PATH . 'src/Integrations/IntegrationActivation.php';
require_once ADC_PATH . 'src/Integrations/AcknowledgementService.php';
require_once ADC_PATH . 'src/Integrations/DomainEventPublisher.php';
require_once ADC_PATH . 'src/Security/BranchScope.php';
require_once ADC_PATH . 'src/Security/CustomerScope.php';
require_once ADC_PATH . 'src/Security/ClientAddress.php';
require_once ADC_PATH . 'src/Security/PublicRequestGuard.php';
require_once ADC_PATH . 'src/Security/AuthenticationGuard.php';
\AutoDealership\Security\AuthenticationGuard::boot();
require_once ADC_PATH . 'src/Security/SecurityAudit.php';
require_once ADC_PATH . 'src/Reference/ReferenceService.php';
require_once ADC_PATH . 'src/Purchasing/SupplierService.php';
require_once ADC_PATH . 'src/Purchasing/SupplierNameDirectory.php';
require_once ADC_PATH . 'src/Purchasing/PurchaseOrderService.php';
require_once ADC_PATH . 'src/Admin/PurchaseOrderPage.php';
require_once ADC_PATH . 'src/Operations/ReleaseEvidence.php';
require_once ADC_PATH . 'src/Admin/ReleaseEvidencePage.php';
require_once ADC_PATH . 'src/Inventory/OnyxOperationalPolicy.php';
require_once ADC_PATH . 'src/Inventory/InventoryWorkspace.php';
require_once ADC_PATH . 'src/Admin/InventoryWorkspacePage.php';
require_once ADC_PATH . 'src/Admin/InventoryListState.php';
require_once ADC_PATH . 'src/Inventory/VehicleService.php';
require_once ADC_PATH . 'src/Inventory/OnyxWorkbook.php';
require_once ADC_PATH . 'src/Inventory/OnyxModelDrafts.php';
require_once ADC_PATH . 'src/Inventory/OnyxPublicationSync.php';
require_once ADC_PATH . 'src/Inventory/OnyxCatalogConfigurations.php';
require_once ADC_PATH . 'src/Inventory/OnyxImportService.php';
require_once ADC_PATH . 'src/Inventory/InventoryIdentityLookup.php';
\AutoDealership\Inventory\InventoryIdentityLookup::boot();
require_once ADC_PATH . 'src/Admin/OnyxInventoryPage.php';
\AutoDealership\Admin\OnyxInventoryPage::boot();
require_once ADC_PATH . 'src/Inventory/VehicleSpecifications.php';
require_once ADC_PATH . 'src/Inventory/VehicleAcquisitionService.php';
require_once ADC_PATH . 'src/Inventory/VehicleAcquisitionDocuments.php';
require_once ADC_PATH . 'src/Inventory/VehicleIntakeService.php';
require_once ADC_PATH . 'src/Inventory/VehicleIssueService.php';
require_once ADC_PATH . 'src/Inventory/VehicleReturnService.php';
require_once ADC_PATH . 'src/Inventory/TransferService.php';
require_once ADC_PATH . 'src/Inventory/PublicCatalog.php';
require_once ADC_PATH . 'src/Inventory/GroupedModelCatalog.php';
require_once ADC_PATH . 'src/Inventory/VehicleColors.php';
\AutoDealership\Inventory\VehicleColors::boot();
require_once ADC_PATH . 'src/Inventory/VehicleTechnicalDetails.php';
\AutoDealership\Inventory\VehicleTechnicalDetails::boot();
require_once ADC_PATH . 'src/Core/SocialChannels.php';
\AutoDealership\Core\SocialChannels::boot();
require_once ADC_PATH . 'src/Inventory/OnyxCatalogNames.php';
\AutoDealership\Inventory\OnyxCatalogNames::boot();
\AutoDealership\Inventory\GroupedModelCatalog::boot();
require_once ADC_PATH . 'src/Inventory/CatalogPresentation.php';
require_once ADC_PATH . 'src/Inventory/CatalogMappingService.php';
require_once ADC_PATH . 'src/Reservations/ReservationService.php';
require_once ADC_PATH . 'src/Branches/BranchService.php';
require_once ADC_PATH . 'src/Leads/LeadService.php';
require_once ADC_PATH . 'src/Leads/LeadStageHistoryBackfill.php';
\AutoDealership\Leads\LeadStageHistoryBackfill::boot();
require_once ADC_PATH . 'src/Leads/ContactIdentity.php';
require_once ADC_PATH . 'src/Leads/CustomerIdentity.php';
require_once ADC_PATH . 'src/Leads/LegacyCrmBridge.php';
require_once ADC_PATH . 'src/Leads/LegacyEngagementStore.php';
require_once ADC_PATH . 'src/Leads/PublicIntake.php';
require_once ADC_PATH . 'src/Leads/MarketingSubscription.php';
require_once ADC_PATH . 'src/Leads/RequestWorkflow.php';
require_once ADC_PATH . 'src/Leads/EngagementQuery.php';
require_once ADC_PATH . 'src/Pricing/Money.php';
require_once ADC_PATH . 'src/Pricing/PlateFeeService.php';
require_once ADC_PATH . 'src/Pricing/PublicVehiclePrice.php';
require_once ADC_PATH . 'src/Pricing/ProfitMargin.php';
require_once ADC_PATH . 'src/Pricing/PricingPolicy.php';
require_once ADC_PATH . 'src/Pricing/QuoteHistory.php';
require_once ADC_PATH . 'src/Pricing/QuoteDocument.php';
require_once ADC_PATH . 'src/Pricing/DocumentArchive.php';
require_once ADC_PATH . 'src/Pricing/ArchivedQuotationTemplateV2.php';
require_once ADC_PATH . 'src/Tools/FinanceConfiguration.php';
require_once ADC_PATH . 'src/Tools/LoanCalculator.php';
require_once ADC_PATH . 'src/Admin/FinanceCalculatorPage.php';
require_once ADC_PATH . 'src/Tools/VehicleComparison.php';
require_once ADC_PATH . 'src/Tools/PublicTools.php';
require_once ADC_PATH . 'src/Sales/SalesService.php';
require_once ADC_PATH . 'src/Marketing/AffiliateCommissionService.php';
\AutoDealership\Marketing\AffiliateCommissionService::boot();
require_once ADC_PATH . 'src/Marketing/AffiliateReferralService.php';
\AutoDealership\Marketing\AffiliateReferralService::boot();
require_once ADC_PATH . 'src/Marketing/AffiliateCommissionMigration.php';
require_once ADC_PATH . 'src/Marketing/AffiliateCommissionReconciliation.php';
require_once ADC_PATH . 'src/Marketing/AffiliateCommissionHealth.php';
require_once ADC_PATH . 'src/Marketing/AffiliateCommissionPerformance.php';
require_once ADC_PATH . 'src/Marketing/AffiliateNotificationPreferences.php';
require_once ADC_PATH . 'src/Marketing/AffiliateCommissionNotificationTemplate.php';
require_once ADC_PATH . 'src/Sales/SaleCancellationService.php';
require_once ADC_PATH . 'src/Payments/PaymentService.php';
require_once ADC_PATH . 'src/Payments/RefundService.php';
require_once ADC_PATH . 'src/Delivery/DeliveryService.php';
require_once ADC_PATH . 'src/Core/VehicleMigrationCommand.php';
require_once ADC_PATH . 'src/Core/LegacyLeadMigrationCommand.php';
require_once ADC_PATH . 'src/Migration/CompatibilityRetirement.php';
require_once ADC_PATH . 'src/Migration/MigrationInventory.php';
require_once ADC_PATH . 'src/Migration/LegacyVehicleMapper.php';
require_once ADC_PATH . 'src/Core/MigrationReportCommand.php';
require_once ADC_PATH . 'src/Privacy/PrivacyTools.php';
require_once ADC_PATH . 'src/Privacy/RetentionService.php';
require_once ADC_PATH . 'src/Reports/FinancialExport.php';
require_once ADC_PATH . 'src/Reports/ReportDateRange.php';
require_once ADC_PATH . 'src/Reports/AffiliateCommissionReport.php';
require_once ADC_PATH . 'src/Reports/AffiliateCommissionExport.php';
require_once ADC_PATH . 'src/Reports/OperationalReport.php';
require_once ADC_PATH . 'src/Reports/LeadPerformanceReport.php';
require_once ADC_PATH . 'src/Admin/AreaReportsPage.php';
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\AreaReportsPage', 'boot' ) );
require_once ADC_PATH . 'src/Admin/SettingsPage.php';
require_once ADC_PATH . 'src/Admin/PlateFeeProfilesPage.php';
\AutoDealership\Admin\PlateFeeProfilesPage::boot();
require_once ADC_PATH . 'src/Admin/ProfitMarginPage.php';
\AutoDealership\Admin\ProfitMarginPage::boot();
require_once ADC_PATH . 'src/Admin/AuditPage.php';
require_once ADC_PATH . 'src/Admin/DiagnosticsPage.php';
require_once ADC_PATH . 'src/Admin/ReportView.php';
require_once ADC_PATH . 'src/Admin/AdministrativeAlertPage.php';
require_once ADC_PATH . 'src/Admin/OutboxPage.php';
require_once ADC_PATH . 'src/Admin/IntegrationPage.php';
require_once ADC_PATH . 'src/Admin/SecurityPage.php';
require_once ADC_PATH . 'src/Admin/Navigation.php';
require_once ADC_PATH . 'src/Admin/AffiliateLinksPage.php';
\AutoDealership\Admin\AffiliateLinksPage::boot();
require_once ADC_PATH . 'src/Admin/SeoSettingsPage.php';
require_once ADC_PATH . 'src/Admin/AdminStructure.php';
require_once ADC_PATH . 'src/Admin/WorkspacePage.php';
require_once ADC_PATH . 'src/Admin/WorkspaceOverview.php';
require_once ADC_PATH . 'src/Admin/WorkspaceOverviewView.php';
require_once ADC_PATH . 'src/Admin/UserPermissions.php';
require_once ADC_PATH . 'src/Admin/OrganizationalCapabilityMap.php';
require_once ADC_PATH . 'src/Admin/RoleManager.php';
require_once ADC_PATH . 'src/Security/AccessPolicy.php';
register_deactivation_hook( ADC_FILE, array( 'AutoDealership\\Security\\AccessPolicy', 'deactivate' ) );
require_once ADC_PATH . 'src/Admin/AccessReviewPage.php';
require_once ADC_PATH . 'src/Admin/PolicyProfileService.php';
require_once ADC_PATH . 'src/Admin/PolicyProfilePage.php';
\AutoDealership\Admin\PolicyProfilePage::boot();
require_once ADC_PATH . 'src/Admin/EditorialSetupPage.php';
require_once ADC_PATH . 'src/Admin/OperationsPages.php';
require_once ADC_PATH . 'src/Admin/RequestPage.php';
require_once ADC_PATH . 'src/Admin/EngagementPages.php';
require_once ADC_PATH . 'src/Admin/CustomerIdentityPage.php';
require_once ADC_PATH . 'src/Admin/QueueTable.php';
require_once ADC_PATH . 'src/Admin/WorkflowPages.php';
require_once ADC_PATH . 'src/Admin/PaymentPages.php';
require_once ADC_PATH . 'src/Admin/RefundPage.php';
require_once ADC_PATH . 'src/Admin/SaleCancellationPage.php';
require_once ADC_PATH . 'src/Admin/TransferPages.php';
require_once ADC_PATH . 'src/Admin/QuotePages.php';
require_once ADC_PATH . 'src/Admin/SalesJourneyPage.php';
require_once ADC_PATH . 'src/Admin/SaudiInvoiceDraftPage.php';
require_once ADC_PATH . 'src/Admin/AffiliateCommissionPage.php';
require_once ADC_PATH . 'src/Admin/AffiliateCommissionReportPage.php';
require_once ADC_PATH . 'src/Admin/CustomerWorkspacePage.php';
require_once ADC_PATH . 'src/Admin/FollowUpPage.php';
require_once ADC_PATH . 'src/Content/ReservationPolicyView.php';
require_once ADC_PATH . 'src/Admin/FinancialExportPage.php';
require_once ADC_PATH . 'src/Admin/OperationalReportPage.php';
require_once ADC_PATH . 'src/Admin/ReferencePage.php';
require_once ADC_PATH . 'src/Admin/CatalogCutoverPage.php';
require_once ADC_PATH . 'src/Admin/InventoryIdentityPage.php';
require_once ADC_PATH . 'src/Admin/VehicleSpecificationsPage.php';
require_once ADC_PATH . 'src/Admin/VehicleIssuePage.php';
require_once ADC_PATH . 'src/Admin/VehicleReturnPage.php';
require_once ADC_PATH . 'src/Admin/SupplierPage.php';
require_once ADC_PATH . 'src/Admin/VehicleAcquisitionPage.php';
require_once ADC_PATH . 'src/API/ResponseContract.php';
require_once ADC_PATH . 'src/API/OpenApiSpecification.php';
require_once ADC_PATH . 'src/API/CurrencyContract.php';
require_once ADC_PATH . 'src/API/Routes.php';
foreach ( array('PortalAccess','Conversations','Reviews','PortalMail','PortalPrivacy','AccountOverview','AccountDashboard','WorkDashboard','WorkDashboardView','AccountFilters','PortalView','PortalAdmin','PortalMigration','StaffPresence','LiveChat','CustomerJourney','PortalOperations','Portal') as $portal_class ) {
	require_once ADC_PATH . 'src/Portal/' . $portal_class . '.php';
}
\AutoDealership\Portal\Portal::boot();
\AutoDealership\Marketing\AffiliateCommissionMigration::boot();
\AutoDealership\Marketing\AffiliateCommissionReconciliation::boot();
\AutoDealership\Operations\AdministrativeAlert::boot();
\AutoDealership\Admin\AdministrativeAlertPage::boot();
\AutoDealership\Admin\AffiliateCommissionPage::boot();
\AutoDealership\Admin\AffiliateCommissionReportPage::boot();

register_activation_hook( ADC_FILE, array( 'AutoDealership\\Core\\Capabilities', 'activate' ) );
register_activation_hook( ADC_FILE, array( 'AutoDealership\\Database\\Schema', 'install' ) );
register_activation_hook( ADC_FILE, array( 'AutoDealership\\Content\\ContentRegistry', 'activate' ) );
register_activation_hook( ADC_FILE, array( 'AutoDealership\\Leads\\LegacyEngagementStore', 'install' ) );

\AutoDealership\Content\ContentRegistry::boot();
\AutoDealership\Content\PublicShortcodes::boot();
\AutoDealership\Content\PublicEditorialTranslations::boot();
\AutoDealership\Content\TermTranslations::boot();
\AutoDealership\Content\PublicOfferView::boot();
\AutoDealership\Cache\OfferCache::boot();
\AutoDealership\Inventory\CatalogPresentation::boot();
\AutoDealership\SEO\PublicSeo::boot();
\AutoDealership\Content\PublicStructuredData::boot();
\AutoDealership\Content\VehiclePostEditor::boot();
\AutoDealership\Content\OfferPostEditor::boot();

/** Public ownership facade for replaceable themes and compatibility adapters. */
if ( ! function_exists( 'adc_core_owns_content_registry' ) ) {
	function adc_core_owns_content_registry( string $object = '' ): bool {
		return \AutoDealership\Content\ContentRegistry::owns( $object );
	}
}
if ( ! function_exists( 'adc_core_owns_vehicle_post_editor' ) ) {
	function adc_core_owns_vehicle_post_editor(): bool {
		return \AutoDealership\Content\VehiclePostEditor::owns_theme_editor();
	}
}
if ( ! function_exists( 'adc_core_owns_offer_post_editor' ) ) {
	function adc_core_owns_offer_post_editor(): bool {
		return \AutoDealership\Content\OfferPostEditor::owns_theme_editor();
	}
}
if ( ! function_exists( 'adc_core_owns_public_shortcodes' ) ) {
	function adc_core_owns_public_shortcodes(): bool {
		return \AutoDealership\Content\PublicShortcodes::owns_theme_registration();
	}
}
if ( ! function_exists( 'adc_catalog_language' ) ) {
	function adc_catalog_language(): string {
		return \AutoDealership\Inventory\CatalogPresentation::language();
	}
}
if ( ! function_exists( 'adc_catalog_is_request' ) ) {
	function adc_catalog_is_request(): bool {
		return \AutoDealership\Inventory\CatalogPresentation::is_catalog_request();
	}
}
if ( ! function_exists( 'adc_core_owns_catalog_presentation' ) ) {
	function adc_core_owns_catalog_presentation(): bool {
		return \AutoDealership\Inventory\CatalogPresentation::enabled();
	}
}
if ( ! function_exists( 'adc_core_owns_structured_data' ) ) {
	function adc_core_owns_structured_data(): bool {
		return \AutoDealership\Content\PublicStructuredData::enabled();
	}
}
if ( ! function_exists( 'adc_core_owns_public_offer_view' ) ) {
	function adc_core_owns_public_offer_view(): bool {
		return \AutoDealership\Content\PublicOfferView::enabled();
	}
}
if ( ! function_exists( 'adc_public_offer_view' ) ) {
	function adc_public_offer_view( int $post_id ): ?array {
		return \AutoDealership\Content\PublicOfferView::enabled() ? \AutoDealership\Content\PublicOfferView::for_post( $post_id ) : null;
	}
}
if ( ! function_exists( 'adc_public_related_offer_ids' ) ) {
	/** @return int[] */
	function adc_public_related_offer_ids( int $car_id, int $limit = 3 ): array {
		return \AutoDealership\Content\PublicOfferView::related_ids( $car_id, $limit );
	}
}
if ( ! function_exists( 'adc_public_offer_display' ) ) {
	function adc_public_offer_display( int $post_id ): ?array {
		return \AutoDealership\Content\PublicOfferView::enabled() ? \AutoDealership\Content\PublicOfferView::for_display( $post_id ) : null;
	}
}
if ( ! function_exists( 'adc_public_offer_preview' ) ) {
	function adc_public_offer_preview( int $post_id ): ?array {
		return \AutoDealership\Content\PublicOfferView::enabled() ? \AutoDealership\Content\PublicOfferView::for_preview( $post_id ) : null;
	}
}
if ( ! function_exists( 'adc_cache_purge_urls' ) ) {
	/** @param string[] $urls @param int[] $post_ids */
	function adc_cache_purge_urls( array $urls, array $post_ids = array(), string $context = 'public' ): void {
		\AutoDealership\Cache\CacheManager::purge_urls( $urls, $post_ids, $context );
	}
}
if ( ! function_exists( 'adc_cache_purge_all' ) ) {
	function adc_cache_purge_all( string $reason = '' ): void {
		\AutoDealership\Cache\CacheManager::purge_all( $reason );
	}
}
if ( ! function_exists( 'adc_cache_providers' ) ) {
	/** @return string[] */
	function adc_cache_providers(): array {
		return \AutoDealership\Cache\CacheManager::providers();
	}
}
if ( ! function_exists( 'adc_public_vehicle_view' ) ) {
	function adc_public_vehicle_view( int $post_id, bool $preview = false ): ?array {
		return \AutoDealership\Content\PublicVehicleView::for_post( $post_id, $preview );
	}
}
if ( ! function_exists( 'adc_home_page_view' ) ) {
	function adc_home_page_view(): array {
		return \AutoDealership\Content\HomePageView::view();
	}
}
if ( ! function_exists( 'adc_core_owns_customer_request_view' ) ) {
	function adc_core_owns_customer_request_view(): bool {
		return \AutoDealership\Accounts\CustomerRequestView::enabled();
	}
}
if ( ! function_exists( 'adc_customer_request_page' ) ) {
	function adc_customer_request_page( string $type, int $page = 1 ) {
		return \AutoDealership\Accounts\CustomerRequestView::page( $type, $page );
	}
}
if ( ! function_exists( 'adc_catalog_localized_url' ) ) {
	function adc_catalog_localized_url( string $url, string $language = '' ): string {
		return \AutoDealership\Inventory\CatalogPresentation::localized_url( $url, $language );
	}
}
if ( ! function_exists( 'adc_catalog_language_url' ) ) {
	function adc_catalog_language_url( string $language ): string {
		return \AutoDealership\Inventory\CatalogPresentation::language_url( $language );
	}
}
if ( ! function_exists( 'adc_catalog_filter_options' ) ) {
	function adc_catalog_filter_options(): array {
		return \AutoDealership\Inventory\PublicCatalog::presentation_filter_options();
	}
}
if ( ! function_exists( 'adc_core_owns_customer_account_actions' ) ) {
	function adc_core_owns_customer_account_actions(): bool {
		return \AutoDealership\Accounts\CustomerAccount::owns_theme_actions();
	}
}
if ( ! function_exists( 'adc_customer_account_kind' ) ) {
	function adc_customer_account_kind( \WP_User $user ): string {
		return \AutoDealership\Accounts\CustomerAccount::kind( $user );
	}
}
if ( ! function_exists( 'adc_customer_account_should_redirect_admin' ) ) {
	function adc_customer_account_should_redirect_admin( \WP_User $user ): bool {
		return \AutoDealership\Accounts\CustomerAccount::should_redirect_admin( $user );
	}
}
if ( ! function_exists( 'adc_customer_account_process' ) ) {
	function adc_customer_account_process( string $view ): string {
		return \AutoDealership\Accounts\CustomerAccount::process_request( $view );
	}
}
if ( ! function_exists( 'adc_customer_workspace_targets' ) ) {
	function adc_customer_workspace_targets( \WP_User $user ): array {
		return \AutoDealership\Accounts\CustomerAccount::workspace_targets( $user );
	}
}
if ( ! function_exists( 'adc_customer_current_preferences' ) ) {
	function adc_customer_current_preferences() {
		return \AutoDealership\Leads\CustomerIdentity::current_preferences();
	}
}
if ( ! function_exists( 'adc_public_comparison_ids' ) ) {
	function adc_public_comparison_ids(): array {
		return \AutoDealership\Tools\VehicleComparison::current();
	}
}
if ( ! function_exists( 'adc_core_owns_legacy_crm_workflow' ) ) {
	function adc_core_owns_legacy_crm_workflow(): bool {
		return \AutoDealership\Leads\LegacyCrmBridge::owns_theme_workflow();
	}
}
if ( ! function_exists( 'adc_core_owns_public_tools_actions' ) ) {
	function adc_core_owns_public_tools_actions(): bool {
		return \AutoDealership\Tools\PublicTools::owns_theme_actions();
	}
}

/** Public ownership facades keep themes independent from plugin implementation classes. */
if ( ! function_exists( 'adc_core_owns_public_intake_actions' ) ) {
	function adc_core_owns_public_intake_actions(): bool {
		return \AutoDealership\Leads\PublicIntake::owns_theme_actions();
	}
}
if ( ! function_exists( 'adc_core_owns_legacy_engagement_schema' ) ) {
	function adc_core_owns_legacy_engagement_schema(): bool {
		return \AutoDealership\Leads\LegacyEngagementStore::owns_schema();
	}
}
if ( ! function_exists( 'adc_core_owns_marketing_subscription_actions' ) ) {
	function adc_core_owns_marketing_subscription_actions(): bool {
		return \AutoDealership\Leads\MarketingSubscription::owns_theme_actions();
	}
}
if ( ! function_exists( 'adc_core_owns_engagement_admin_pages' ) ) {
	function adc_core_owns_engagement_admin_pages(): bool {
		return \AutoDealership\Admin\EngagementPages::owns_theme_pages();
	}
}

add_action( 'plugins_loaded', static function (): void {
	\AutoDealership\Core\Capabilities::sync_administrator();
	\AutoDealership\Core\Capabilities::migrate_sales_permissions();
	\AutoDealership\Core\Capabilities::migrate_purchase_permissions();
	\AutoDealership\Core\Capabilities::migrate_newsletter_permissions();
	\AutoDealership\Core\Capabilities::migrate_marketing_permissions();
	\AutoDealership\Core\Capabilities::migrate_marketing_team_permissions();
	\AutoDealership\Core\Capabilities::migrate_affiliate_commission_permissions();
	\AutoDealership\Core\Capabilities::migrate_affiliate_link_permissions();
	\AutoDealership\Core\Capabilities::migrate_lead_queue_permissions();
	\AutoDealership\Core\Capabilities::migrate_intake_permissions();
	\AutoDealership\Portal\PortalAccess::migrate_permissions();
	if ( ! wp_next_scheduled( 'adc_release_stale_lead_claims' ) ) { wp_schedule_event( time() + 10 * MINUTE_IN_SECONDS, 'adc_fifteen_minutes', 'adc_release_stale_lead_claims' ); }
	if ( get_option( 'adc_roles_version' ) !== ADC_VERSION ) {
		\AutoDealership\Core\Capabilities::activate();
		update_option( 'adc_roles_version', ADC_VERSION, false );
	}
	if ( get_option( 'adc_db_version' ) !== \AutoDealership\Database\Schema::VERSION && ! get_transient( 'adc_schema_retry_pending' ) ) {
		\AutoDealership\Database\Schema::install();
	} elseif ( false === get_transient( 'adc_schema_contract_verified' ) ) {
		if ( \AutoDealership\Database\Schema::verify() ) {
			\AutoDealership\Database\Schema::install( false );
		} else {
			set_transient( 'adc_schema_contract_verified', 1, 6 * HOUR_IN_SECONDS );
		}
	}
} );

add_action( 'admin_notices', static function (): void {
	if ( current_user_can( 'manage_options' ) && get_option( 'adc_db_version' ) !== \AutoDealership\Database\Schema::VERSION ) {
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$section = isset( $_GET['section'] ) && is_string( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		if ( 'adc-outbox' === $page || ( 'adc-platform-setup' === $page && 'readiness' === $section ) ) { return; }
		echo '<div class="notice notice-error"><p>' . esc_html__( 'تعذر التحقق من بنية قاعدة بيانات منصة المعرض. راجع فحص الجداول والفهارس قبل تنفيذ العمليات التشغيلية.', 'auto-dealership-core' ) . '</p></div>';
	}
} );
add_action( 'admin_notices', array( 'AutoDealership\\Core\\Capabilities', 'migration_notice' ) );

add_action( 'rest_api_init', array( 'AutoDealership\\API\\Routes', 'register' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\API\\ResponseContract', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\API\\OpenApiSpecification', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Security\\SecurityAudit', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Leads\\CustomerIdentity', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Leads\\LegacyCrmBridge', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Leads\\LegacyEngagementStore', 'boot' ), 5 );
add_action( 'plugins_loaded', array( 'AutoDealership\\Leads\\PublicIntake', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Leads\\MarketingSubscription', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Leads\\NewsletterService', 'boot' ), 15 );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\NewsletterPage', 'boot' ) );
add_action( 'adc_mail_wake', array( 'AutoDealership\\Leads\\NewsletterService', 'run_mail' ) );
add_action( 'wp_enqueue_scripts', array( 'AutoDealership\\Leads\\PublicIntake', 'enqueue' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Tools\\PublicTools', 'boot' ) );
add_action( 'wp_enqueue_scripts', array( 'AutoDealership\\Tools\\PublicTools', 'enqueue' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Database\\SchemaGuard', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Inventory\\PublicCatalog', 'boot' ) );
add_action( 'car_dealer_engagement_created', array( 'AutoDealership\\Leads\\LeadService', 'capture_theme_request' ), 10, 2 );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\SettingsPage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\StoredTranslationsPage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\TextStudioPage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Operations\\AdminDiagnostics', 'boot' ), 1 );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\AuditPage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\OutboxPage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\IntegrationPage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\SecurityPage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\Navigation', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\ReportView', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\SeoSettingsPage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\AdminStructure', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\WorkspacePage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\EditorialSetupPage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\OperationsPages', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\RequestPage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\EngagementPages', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\CustomerIdentityPage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\WorkflowPages', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\PaymentPages', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\RefundPage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\SaleCancellationPage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\TransferPages', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\QuotePages', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\SalesJourneyPage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\AffiliateCommissionPage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\CustomerWorkspacePage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\FollowUpPage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Operations\\FollowUpNotifications', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Sales\\OnyxDocuments', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\SaudiInvoiceDraftPage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Content\\ReservationPolicyView', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\FinancialExportPage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\OperationalReportPage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\ReferencePage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\CatalogCutoverPage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\InventoryIdentityPage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\VehicleSpecificationsPage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\VehicleIssuePage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\VehicleReturnPage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\SupplierPage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\PurchaseOrderPage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\ReleaseEvidencePage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Pricing\\DocumentArchive', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\VehicleAcquisitionPage', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Privacy\\PrivacyTools', 'boot' ) );
add_action( 'plugins_loaded', static function (): void {
	do_action( 'adc_integrations_register' );
}, 20 );
add_action( 'plugins_loaded', array( 'AutoDealership\\Integrations\\AcknowledgementService', 'boot' ), 21 );

add_filter( 'cron_schedules', static function ( array $schedules ): array {
	$schedules['adc_five_minutes'] = array( 'interval' => 5 * MINUTE_IN_SECONDS, 'display' => __( 'Every 5 minutes', 'auto-dealership-core' ) );
	$schedules['adc_fifteen_minutes'] = array( 'interval' => 15 * MINUTE_IN_SECONDS, 'display' => __( 'Every 15 minutes', 'auto-dealership-core' ) );
	return $schedules;
} );
add_action( 'init', static function (): void {
	if ( ! wp_next_scheduled( 'adc_expire_reservations' ) ) {
		wp_schedule_event( time() + 15 * MINUTE_IN_SECONDS, 'adc_fifteen_minutes', 'adc_expire_reservations' );
	}
	if ( ! wp_next_scheduled( 'adc_privacy_retention' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'adc_privacy_retention' );
	}
	if ( ! wp_next_scheduled( 'adc_process_outbox' ) ) {
		wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'adc_five_minutes', 'adc_process_outbox' );
	}
	if ( ! wp_next_scheduled( 'adc_scan_followups' ) ) {
		wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'adc_five_minutes', 'adc_scan_followups' );
	}
	if ( ! wp_next_scheduled( 'adc_affiliate_commission_reconciliation' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'adc_affiliate_commission_reconciliation' );
	}
	if ( ! wp_next_scheduled( 'adc_archive_closed_leads' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'adc_archive_closed_leads' );
	}
	if ( ! wp_next_scheduled( 'adc_prune_request_limits' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'adc_prune_request_limits' );
	}
} );
add_action( 'adc_expire_reservations', array( 'AutoDealership\\Reservations\\ReservationService', 'expire_due' ) );
add_action( 'adc_privacy_retention', array( 'AutoDealership\\Privacy\\RetentionService', 'run' ) );
add_action( 'adc_process_outbox', array( 'AutoDealership\\Operations\\OutboxService', 'run' ) );
add_action( 'adc_release_stale_lead_claims', array( 'AutoDealership\\Leads\\LeadService', 'release_stale_claims' ) );
add_action( 'adc_release_stale_lead_claims', array( 'AutoDealership\\Leads\\LeadService', 'distribute_pending' ), 20 );
add_action( 'adc_prune_request_limits', array( 'AutoDealership\\Security\\PublicRequestGuard', 'prune' ) );
add_action( 'adc_archive_closed_leads', array( 'AutoDealership\\Leads\\LeadService', 'archive_closed_leads' ) );
register_deactivation_hook( ADC_FILE, static function (): void {
	wp_clear_scheduled_hook( 'adc_expire_reservations' );
	wp_clear_scheduled_hook( 'adc_offer_cache_expire' );
	wp_clear_scheduled_hook( 'adc_offer_cache_reconcile' );
	wp_clear_scheduled_hook( 'adc_privacy_retention' );
	wp_clear_scheduled_hook( 'adc_process_outbox' );
	wp_clear_scheduled_hook( 'adc_affiliate_commission_reconciliation' );
	wp_clear_scheduled_hook( 'adc_mail_wake' );
	wp_clear_scheduled_hook( 'adc_verification_prune' );
	wp_clear_scheduled_hook( 'adc_scan_followups' );
	wp_clear_scheduled_hook( 'adc_archive_closed_leads' );
	wp_clear_scheduled_hook( 'adc_prune_request_limits' );
	wp_clear_scheduled_hook( 'adc_migrate_affiliate_commissions' );
	wp_clear_scheduled_hook( 'adc_affiliate_commission_entry_metadata_backfill' );
} );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	\WP_CLI::add_command( 'adc migrate-vehicles', 'AutoDealership\\Core\\VehicleMigrationCommand' );
	\WP_CLI::add_command( 'adc migrate-leads', 'AutoDealership\\Core\\LegacyLeadMigrationCommand' );
	\WP_CLI::add_command( 'adc migration-report', 'AutoDealership\\Core\\MigrationReportCommand' );
}

add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\FinanceCalculatorPage', 'boot' ) );

add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\UserPermissions', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\RoleManager', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Security\\AccessPolicy', 'boot' ) );
add_action( 'plugins_loaded', array( 'AutoDealership\\Admin\\AccessReviewPage', 'boot' ) );
add_action( 'init', array( 'AutoDealership\\Core\\Capabilities', 'localize_roles' ), 20 );
