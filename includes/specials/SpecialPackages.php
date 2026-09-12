<?php
/**
 * Class for the page Special:Packages
 *
 * @author Yaron Koren
 */

use MediaWiki\Html\Html;
use Wikimedia\Rdbms\IConnectionProvider;

class SpecialPackages extends SpecialPage {

	private $mInstalledExtensions = [];
	private $mInstalledPackages = [];
	private $mMatchingPackages = [];
	private $mNonMatchingPackages = [];
	private $mUnusablePackages = [];

	public function __construct(
		private readonly IConnectionProvider $dbProvider,
	) {
		parent::__construct( 'Packages' );
	}

	public function execute( $query ) {
		// Check permissions.
		if ( !$this->getUser()->isAllowed( 'pageexchange' ) ) {
			$this->displayRestrictionError();
		}

		$out = $this->getOutput();
		$request = $this->getRequest();
		$user = $this->getUser();

		$this->setHeaders();
		$out->enableOOUI();
		$out->addModules( [ 'ext.pageexchange' ] );
		$out->addModuleStyles( [ 'oojs-ui.styles.icons-alerts' ] );
		$this->mInstalledExtensions = PXUtils::getInstalledExtensions( $this->getConfig() );
		$packageName = $request->getVal( 'name' );
		$directoryNum = $request->getInt( 'directoryNum' );
		$fileNum = $request->getVal( 'fileNum' );

		if ( $packageName !== null && $fileNum !== null ) {
			$out->setPageTitle( $this->msg( 'packages' )->parse() . ': ' . $packageName );
			$this->addBreadcrumb();
			try {
				$package = $this->getRemotePackage( $directoryNum, intval( $fileNum ), $packageName );
			} catch ( MWException $e ) {
				$this->getOutput()->addHtml( Html::element( 'div', [ 'class' => 'error' ], $e->getMessage() ) );
				return;
			}
			if ( $package == null ) {
				$out->addHTML( '<span class="error">' . $this->msg( 'pageexchange-noremotepackage', $packageName )->parse() . '</span>' );
				return;
			} elseif ( $request->getCheck( 'install' ) ) {
				$package->install( $user );
				$text = $this->displaySuccessMessage( $this->msg( 'pageexchange-packageinstalled' )->parse() );
			} else {
				$text = $package->getFullHTML();
			}
		} elseif ( $packageName !== null ) {
			$package = null;
			$this->mInstalledPackages = PXUtils::getInstalledPackages( $user );
			$this->loadAllFiles();
			foreach ( $this->mInstalledPackages as $installedPackage ) {
				if ( $installedPackage->getName() == $packageName ) {
					$this->addBreadcrumb();
					$package = $installedPackage;
					$out->setPageTitle( $this->msg( 'packages' )->parse() . ': ' . $packageName );
					break;
				}
			}
			if ( $package == null ) {
				$out->addHTML( '<span class="error">' . $this->msg( 'pageexchange-nolocalpackage', $packageName )->parse() . '</span>' );
				return;
			}
			if ( $request->getCheck( 'update' ) ) {
				$package->update( $user );
				$text = $this->displaySuccessMessage( $this->msg( 'pageexchange-packageupdated' )->parse() );
			} elseif ( $request->getCheck( 'uninstall' ) ) {
				$deleteAll = $request->getCheck( 'deleteAll' );
				$package->uninstall( $user, $deleteAll );
				$text = $this->displaySuccessMessage( $this->msg( 'pageexchange-packageuninstalled' )->parse() );
			} else {
				$text = $package->getFullHTML();
			}
		} else {
			$this->mInstalledPackages = PXUtils::getInstalledPackages( $user );
			$this->loadAllFiles();
			$text = $this->displayAll();
		}
		$out->addHTML( $text );
	}

	private function loadAllFiles() {
		$packageFiles = [];
		$installedPackageIDs = [];
		foreach ( $this->mInstalledPackages as $installedPackage ) {
			$installedPackageIDs[] = $installedPackage->getGlobalID();
		}

		$fileDirectories = $this->getConfig()->get( 'PageExchangeFileDirectories' );
		foreach ( $fileDirectories as $dirNum => $fileDirectoryURL ) {
			$curPackageFiles = PXUtils::readFileDirectory( $fileDirectoryURL );
			foreach ( $curPackageFiles as $fileNum => $packageURL ) {
				try {
					$packageFiles[] = PXPackageFile::init( $packageURL, $dirNum + 1, $fileNum + 1, $this->mInstalledExtensions, $installedPackageIDs );
				} catch ( MWException $e ) {
					$this->getOutput()->addHtml( Html::element( 'div', [ 'class' => 'error' ], $e->getMessage() ) );
					continue;
				}
			}
		}

		$packageFileURLs = $this->getConfig()->get( 'PageExchangePackageFiles' );
		foreach ( $packageFileURLs as $i => $url ) {
			try {
				$packageFiles[] = PXPackageFile::init( $url, null, $i + 1, $this->mInstalledExtensions, $installedPackageIDs );
			} catch ( MWException $e ) {
				$this->getOutput()->addHtml( Html::element( 'div', [ 'class' => 'error' ], $e->getMessage() ) );
				continue;
			}
		}

		foreach ( $packageFiles as $packageFile ) {
			try {
				$packages = $packageFile->getAllPackages( $this->getUser() );
			} catch ( MWException $e ) {
				$this->getOutput()->addHtml( Html::element( 'div', [ 'class' => 'error' ],
					wfMessage( 'pageexchange-jsonfileerror', $packageFile->getURL(), $e->getMessage() )->text()
				) );
				continue;
			}
			foreach ( $packages as $remotePackage ) {
				$this->loadRemotePackage( $remotePackage );
			}
		}
	}

	private function loadRemotePackage( $remotePackage ) {
		// Check if it matches an installed package.
		foreach ( $this->mInstalledPackages as &$installedPackage ) {
			if (
				$installedPackage->getGlobalID() !== null &&
				$installedPackage->getGlobalID() == $remotePackage->getGlobalID()
			) {
				$installedPackage->setAssociatedRemotePackage( $remotePackage );
				return;
			}
		}

		if ( $remotePackage->isUninstallable() ) {
			$this->mUnusablePackages[] = $remotePackage;
		} elseif ( $remotePackage->isMatch() ) {
			$this->mMatchingPackages[] = $remotePackage;
		} else {
			$this->mNonMatchingPackages[] = $remotePackage;
		}
	}

	private function getRemotePackage( ?int $directoryNum, int $fileNum, $packageName ) {
		if ( $directoryNum == null ) {
			$packageFiles = $this->getConfig()->get( 'PageExchangePackageFiles' );
		} else {
			$fileDirectories = $this->getConfig()->get( 'PageExchangeFileDirectories' );
			if ( count( $fileDirectories ) < $directoryNum ) {
				return null;
			}
			$packageFiles = PXUtils::readFileDirectory( $fileDirectories[$directoryNum - 1] );
		}

		if ( count( $packageFiles ) < $fileNum ) {
			return null;
		}

		$fileURL = $packageFiles[$fileNum - 1];

		$dbr = $this->dbProvider->getReplicaDatabase();
		$res = $dbr->select( 'px_packages', 'pxp_global_id', '', __METHOD__ );
		$installedPackageIDs = [];
		while ( $row = $res->fetchRow() ) {
			$installedPackageIDs[] = $row[0];
		}

		$pxFile = PXPackageFile::init( $fileURL, $directoryNum, $fileNum, $this->mInstalledExtensions, $installedPackageIDs );

		return $pxFile->getPackage( $packageName, $this->getUser() );
	}

	private function displayAll() {
		$clearBothTag = '<br style="clear: both;" />';
		$text = '';
		$installedPackagesText = '';
		foreach ( $this->mInstalledPackages as $package ) {
			$installedPackagesText .= $package->displayCard();
		}

		if ( $installedPackagesText != '' ) {
			$text .= Html::element( 'h2', [], wfMessage( 'pageexchange-installed' )->text() ) . "\n";
			$text .= $installedPackagesText . "\n" . $clearBothTag . "\n";
		}

		$matchingPackagesText = '';
		foreach ( $this->mMatchingPackages as $package ) {
			$matchingPackagesText .= $package->displayCard();
		}
		if ( $matchingPackagesText != '' ) {
			$text .= Html::element( 'h2', [], wfMessage( 'pageexchange-available' )->text() ) . "\n";
			$text .= Html::rawElement( 'p', [], wfMessage( 'pageexchange-alreadyexist' )->parse() ) . "\n";
			$text .= $matchingPackagesText . "\n" . $clearBothTag . "\n";
		}

		$nonMatchingPackagesText = '';
		foreach ( $this->mNonMatchingPackages as $package ) {
			$nonMatchingPackagesText .= $package->displayCard();
		}
		if ( $nonMatchingPackagesText != '' ) {
			$text .= Html::element( 'h2', [], wfMessage( 'pageexchange-nonmatching' )->text() ) . "\n";
			$text .= Html::rawElement( 'p', [], wfMessage( 'pageexchange-alreadyexist' )->parse() ) . "\n";
			$text .= $nonMatchingPackagesText . "\n" . $clearBothTag . "\n";
		}

		$unusablePackagesText = '';
		foreach ( $this->mUnusablePackages as $package ) {
			$unusablePackagesText .= $package->displayCard();
		}
		if ( $unusablePackagesText !== '' ) {
			$text .= Html::element( 'h2', [], wfMessage( 'pageexchange-unusable' )->text() ) . "\n";
			$text .= $unusablePackagesText . "\n" . $clearBothTag . "\n";
		}

		return $text;
	}

	private function addBreadcrumb() {
		$linkRenderer = $this->getLinkRenderer();
		$mainPageLink =
			$linkRenderer->makeLink( $this->getPageTitle(),
				htmlspecialchars( $this->getDescription() ) );
		$this->getOutput()->setSubtitle( '< ' . $mainPageLink );
	}

	private function displaySuccessMessage( $msg ) {
		$text = Html::element( 'p', [], $msg ) . "\n";
		$linkRenderer = $this->getLinkRenderer();
		$mainPageLink = $linkRenderer->makeLink(
			$this->getPageTitle(),
			$this->msg( 'returnto', $this->getDescription()->plain() )->text()
		);
		$text .= Html::rawElement( 'p', [], $mainPageLink );
		return $text;
	}
}
