<?php

namespace MediaWiki\Extension\PageExchange;

use MediaWiki\Installer\DatabaseUpdater;

class SchemaHooks implements
	\MediaWiki\Installer\Hook\LoadExtensionSchemaUpdatesHook
{

	/**
	 * @param DatabaseUpdater $updater DatabaseUpdater subclass
	 * @return bool|void True or no return value to continue or false to abort
	 */
	public function onLoadExtensionSchemaUpdates( $updater ) {
		// DB updates.
		// For now, there's just a single SQL file for all DB types.
		$updater->addExtensionTable( 'px_packages', __DIR__ . "/../PageExchange.sql" );
	}

}
