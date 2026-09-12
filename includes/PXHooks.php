<?php

class PXHooks implements
	\MediaWiki\Installer\Hook\LoadExtensionSchemaUpdatesHook,
	\MediaWiki\ResourceLoader\Hook\ResourceLoaderSiteModulePagesHook,
	\MediaWiki\ResourceLoader\Hook\ResourceLoaderSiteStylesModulePagesHook
{

	public function onLoadExtensionSchemaUpdates( $updater ) {
		// DB updates.
		// For now, there's just a single SQL file for all DB types.
		$updater->addExtensionTable( 'px_packages', __DIR__ . "/../PageExchange.sql" );
	}

	/**
	 * Called by the MediaWiki "ResourceLoaderSiteModulePages" hook.
	 */
	public function onResourceLoaderSiteModulePages( $skin, array &$pages ): void {
		$jsPages = [];

		$dbr = PXUtils::getReadDB();
		$res = $dbr->select( 'px_packages', 'pxp_js_pages', 'pxp_js_pages IS NOT NULL', __METHOD__ );
		while ( $row = $res->fetchRow() ) {
			$curJSPages = explode( ',', $row[0] );
			foreach ( $curJSPages as $curJSPage ) {
				// Ignore "Group-" pages - these have their own loading mechanism.
				if ( ucfirst( substr( $curJSPage, 0, 6 ) ) === 'Group-' ) {
					continue;
				}
				$jsPages[] = $curJSPage;
			}
		}

		foreach ( $jsPages as $jsPage ) {
			$pages['MediaWiki:' . $jsPage] = [ 'type' => 'script' ];
		}
	}

	/**
	 * Called by the MediaWiki "ResourceLoaderSiteStylesModulePages" hook.
	 */
	public function onResourceLoaderSiteStylesModulePages( $skin, array &$pages ): void {
		$cssPages = [];

		$dbr = PXUtils::getReadDB();
		$res = $dbr->select( 'px_packages', 'pxp_css_pages', 'pxp_css_pages IS NOT NULL', __METHOD__ );
		while ( $row = $res->fetchRow() ) {
			$curCSSPages = explode( ',', $row[0] );
			foreach ( $curCSSPages as $curCSSPage ) {
				// Ignore "Group-" pages - these have their own loading mechanism.
				if ( ucfirst( substr( $curCSSPage, 0, 6 ) ) === 'Group-' ) {
					continue;
				}
				$cssPages[] = $curCSSPage;
			}
		}
		foreach ( $cssPages as $cssPage ) {
			$pages['MediaWiki:' . $cssPage] = [ 'type' => 'style' ];
		}
	}

	/**
	 * Implements AdminLinks hook from the Admin Links extension.
	 *
	 * @param ALTree &$adminLinksTree
	 * @return bool
	 */
	public function onAdminLinks( ALTree &$adminLinksTree ) {
		$generalSection = $adminLinksTree->getSection( wfMessage( 'adminlinks_general' )->text() );
		$extensionsRow = $generalSection->getRow( 'extensions' );

		if ( $extensionsRow === null ) {
			$extensionsRow = new ALRow( 'extensions' );
			$generalSection->addRow( $extensionsRow );
		}

		$extensionsRow->addItem( ALItem::newFromSpecialPage( 'Packages' ) );

		return true;
	}

}
