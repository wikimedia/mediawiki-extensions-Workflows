<?php

namespace MediaWiki\Extension\Workflows\MediaWiki\Maintenance;

use MediaWiki\Maintenance\LoggedUpdateMaintenance;

$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false ) {
	$IP = __DIR__ . '/../../../../..';
}
require_once "$IP/maintenance/Maintenance.php";

class PopulateWorkflowsStateActor extends LoggedUpdateMaintenance {

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Populates workflows_state.wfs_initiator_actor from workflows_state.wfs_initiator' );
		$this->setBatchSize( 100 );
		$this->requireExtension( 'Workflows' );
	}

	/**
	 * @return string
	 */
	protected function getUpdateKey() {
		return 'Workflows-' . __CLASS__;
	}

	/**
	 * @return bool
	 */
	protected function doDBUpdates() {
		$dbw = $this->getPrimaryDB();
		if ( !$dbw->fieldExists( 'workflows_state', 'wfs_initiator_actor', __METHOD__ ) ) {
			$this->output( "Field workflows_state.wfs_initiator_actor does not exist, run update.php first\n" );
			return false;
		}
		$userIdentityLookup = $this->getServiceContainer()->getUserIdentityLookup();
		$actorNormalization = $this->getServiceContainer()->getActorNormalization();

		$updated = 0;
		$unknown = 0;
		$lastUserId = 0;
		while ( true ) {
			$userIds = $dbw->newSelectQueryBuilder()
				->select( 'wfs_initiator' )
				->distinct()
				->from( 'workflows_state' )
				->where( [
					'wfs_initiator_actor' => 0,
					$dbw->expr( 'wfs_initiator', '>', $lastUserId ),
				] )
				->orderBy( 'wfs_initiator' )
				->limit( $this->getBatchSize() )
				->caller( __METHOD__ )
				->fetchFieldValues();
			if ( !$userIds ) {
				break;
			}
			foreach ( $userIds as $userId ) {
				$lastUserId = (int)$userId;
				$user = $userIdentityLookup->getUserIdentityByUserId( $lastUserId );
				if ( !$user ) {
					$this->output( "User with ID $lastUserId does not exist, skipping\n" );
					$unknown++;
					continue;
				}
				$actorId = $actorNormalization->acquireActorId( $user, $dbw );
				$dbw->newUpdateQueryBuilder()
					->update( 'workflows_state' )
					->set( [ 'wfs_initiator_actor' => $actorId ] )
					->where( [ 'wfs_initiator' => $lastUserId, 'wfs_initiator_actor' => 0 ] )
					->caller( __METHOD__ )
					->execute();
				$updated += $dbw->affectedRows();
			}
			$this->waitForReplication();
		}

		$this->output( "Populated wfs_initiator_actor for $updated rows, $unknown unknown user IDs skipped\n" );
		return true;
	}
}

$maintClass = PopulateWorkflowsStateActor::class;
require_once RUN_MAINTENANCE_IF_MAIN;
