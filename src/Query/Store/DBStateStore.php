<?php

namespace MediaWiki\Extension\Workflows\Query\Store;

use EventSauce\EventSourcing\Message;
use Exception;
use MediaWiki\Extension\Workflows\Query\Model\DBStateModel;
use MediaWiki\Extension\Workflows\Query\WorkflowStateModel;
use MediaWiki\Extension\Workflows\Query\WorkflowStateStore;
use MediaWiki\Extension\Workflows\Storage\AggregateRoot\Id\WorkflowId;
use MediaWiki\Extension\Workflows\Storage\Event\Event;
use MediaWiki\Extension\Workflows\Storage\WorkflowEventClassInflector;
use MediaWiki\Extension\Workflows\Workflow;
use MediaWiki\HookContainer\HookContainer;
use MediaWiki\User\ActorNormalization;
use MediaWiki\User\User;
use Wikimedia\Rdbms\ILoadBalancer;

final class DBStateStore implements WorkflowStateStore {
	private const TABLE = 'workflows_state';

	/** @var ILoadBalancer */
	private $lb;
	/** @var HookContainer */
	private $hookContainer;
	/** @var ActorNormalization */
	private $actorNormalization;
	/** @var WorkflowEventClassInflector */
	private $inflector;
	/** @var WorkflowStateModel[] */
	private $models = [];
	/** @var WorkflowId[] */
	private $inserted = [];
	/** @var array */
	private $conditions = [];
	/** @var array */
	private $options = [];

	/**
	 * @param ILoadBalancer $loadBalancer
	 * @param HookContainer $hookContainer
	 * @param ActorNormalization $actorNormalization
	 */
	public function __construct(
		ILoadBalancer $loadBalancer, HookContainer $hookContainer, ActorNormalization $actorNormalization
	) {
		$this->lb = $loadBalancer;
		$this->hookContainer = $hookContainer;
		$this->actorNormalization = $actorNormalization;
		$this->inflector = new WorkflowEventClassInflector();
	}

	/**
	 * @inheritDoc
	 */
	public function all(): WorkflowStateStore {
		// No condition added
		return $this;
	}

	/**
	 * @inheritDoc
	 */
	public function active(): WorkflowStateStore {
		$this->conditions['wfs_state'] = Workflow::STATE_RUNNING;
		return $this;
	}

	/**
	 * @inheritDoc
	 */
	public function onEvent( $event ): WorkflowStateStore {
		$this->conditions['wfs_last_event'] = $this->inflector->classNameToType( $event );
		return $this;
	}

	/**
	 * @inheritDoc
	 */
	public function initiatedByUser( User $user ): WorkflowStateStore {
		$actorId = $this->actorNormalization->findActorId( $user, $this->lb->getConnection( DB_REPLICA ) );
		// Users without an actor cannot have initiated a workflow; -1 never matches
		$this->conditions['wfs_initiator_actor'] = $actorId ?? -1;
		return $this;
	}

	/**
	 * @inheritDoc
	 */
	public function complexQuery( $filter, $returnModel = false ): array {
		$ids = $this->query( $returnModel );
		$workSet = [];
		if ( $returnModel ) {
			$workSet = $ids;
		} else {
			foreach ( $ids as $id ) {
				$workSet[] = $this->getModel( $id );
			}
		}

		$filtered = [];
		foreach ( $workSet as $model ) {
			if ( $this->matchesFilter( $model, $filter ) ) {
				$filtered[] = $returnModel ? $model : $model->getWorkflowId();
			}
		}

		return $filtered;
	}

	/**
	 * @param array $sort
	 * @return void
	 */
	public function setSort( array $sort ): void {
		$dbSort = [];
		foreach ( $sort as $field => $dir ) {
			$dbSort[] = $field . ' ' . strtoupper( $dir );
		}
		$this->options['ORDER BY'] = implode( ', ', $dbSort );
	}

	/**
	 * @inheritDoc
	 */
	public function query( $returnModel = false ): array {
		$db = $this->lb->getConnection( DB_REPLICA );
		$res = $db->newSelectQueryBuilder()
			->from( static::TABLE )
			->fields( [ '*' ] )
			->where( $this->conditions )
			->options( $this->options )
			->caller( __METHOD__ )
			->fetchResultSet();

		$return = [];
		foreach ( $res as $row ) {
			$id = WorkflowId::fromString( $row->wfs_workflow_id );
			if ( $returnModel ) {
				$stateModel = DBStateModel::newFromRow( $row );
				if ( !isset( $this->models[$id->toString()] ) ) {
					$this->models[$id->toString()] = $stateModel;
				}
				$return[] = $stateModel;
			} else {
				$return[] = $id;
			}
		}

		// reset conditions
		$this->conditions = [];
		$this->options = [];
		return $return;
	}

	/**
	 * Handle message that has been fired
	 * @param Message $message
	 */
	public function handle( Message $message ): void {
		$event = $message->event();
		$event->setTimeOfRecording( $message->timeOfRecording() );
		$this->processEvent( $event, $message->aggregateRootId() );
	}

	/**
	 * Only use to rebuild state data, not called in normal operation
	 *
	 * @param Event $event
	 * @param WorkflowId $id
	 *
	 * @return mixed|void
	 * @throws Exception
	 */
	public function handleReplayEvent( $event, WorkflowId $id ) {
		// Replaying re-applies events that have already happened, so no state actually
		// changes now - consumers of `WorkflowsStateChanged` must not be notified again
		$this->processEvent( $event, $id, false );
	}

	/**
	 * @param array $ids
	 *
	 * @return array
	 */
	public function modelsFromIds( array $ids ): array {
		if ( empty( $ids ) ) {
			return [];
		}
		$this->conditions = [
			'wfs_workflow_id' => array_map( static function ( WorkflowId $id ) {
				return $id->toString();
			}, $ids )
		];
		return $this->query( true );
	}

	/**
	 * @param Event $event
	 * @param WorkflowId $id
	 * @param bool $fireStateChangedHook Whether to fire `WorkflowsStateChanged` on an actual
	 *   state transition. Must be `false` while replaying events, since those transitions
	 *   already happened and their consumers must not be notified again.
	 * @throws Exception
	 */
	private function processEvent( $event, WorkflowId $id, bool $fireStateChangedHook = true ) {
		$model = $this->getModel( $id );
		$stateBefore = $model->getState();
		$model->handleEvent( $event );
		$this->persistModel( $model );

		if ( $fireStateChangedHook && $stateBefore !== $model->getState() ) {
			$this->hookContainer->run( 'WorkflowsStateChanged', [ $model, $stateBefore ] );
		}
	}

	/**
	 * @param WorkflowId $id
	 * @return DBStateModel|WorkflowStateModel
	 * @throws Exception
	 */
	private function getModel( WorkflowId $id ) {
		if ( !isset( $this->models[$id->toString()] ) ) {
			$this->models[$id->toString()] = $this->loadModel( $id );
		}
		return $this->models[$id->toString()];
	}

	/**
	 * @param WorkflowId $id
	 * @return DBStateModel
	 * @throws Exception
	 */
	private function loadModel( WorkflowId $id ): DBStateModel {
		$res = $this->lb->getConnection( DB_REPLICA )->selectRow(
			static::TABLE,
			'*',
			[ 'wfs_workflow_id' => $id->toString() ],
			__METHOD__
		);

		if ( !$res ) {
			return new DBStateModel( $id, Workflow::STATE_NOT_STARTED, null, '' );
		}

		$this->inserted[] = $id;
		return DBStateModel::newFromRow( $res );
	}

	/**
	 * @param DBStateModel $model
	 * @throws Exception
	 */
	private function persistModel( DBStateModel $model ) {
		if ( in_array( $model->getWorkflowId(), $this->inserted ) ) {
			$this->updateModel( $model );
		} else {
			$this->insertModel( $model );
		}
	}

	/**
	 * @param DBStateModel $model
	 * @throws Exception
	 */
	private function updateModel( DBStateModel $model ) {
		$db = $this->lb->getConnection( DB_PRIMARY );
		$model->resolveInitiatorActor( $this->actorNormalization, $db );
		$res = $db->update(
			static::TABLE,
			$model->serialize(),
			[ 'wfs_workflow_id' => $model->getWorkflowId()->toString() ],
			__METHOD__
		);

		if ( !$res ) {
			throw new Exception(
				'Could not update state model for workflow id ' . $model->getWorkflowId()->toString()
			);
		}
	}

	/**
	 * @param DBStateModel $model
	 * @throws Exception
	 */
	private function insertModel( DBStateModel $model ) {
		$db = $this->lb->getConnection( DB_PRIMARY );
		$model->resolveInitiatorActor( $this->actorNormalization, $db );
		$res = $db->insert(
			static::TABLE,
			$model->serialize(),
			__METHOD__
		);

		$this->inserted[] = $model->getWorkflowId();
		if ( !$res ) {
			throw new Exception(
				'Could not insert state model for workflow id ' . $model->getWorkflowId()->toString()
			);
		}
	}

	/**
	 * @param WorkflowStateModel $model
	 * @param array $filter
	 * @return bool
	 */
	private function matchesFilter( $model, $filter ) {
		foreach ( $filter as $field => $filterData ) {
			switch ( $field ) {
				case 'context':
					if ( !$this->matchContextFilter( $model->getPayload(), $filterData ) ) {
						return false;
					}
					break;
				case 'definition':
					$definition = $model->getPayload()['definition'];
					if (
						$definition['repositoryKey'] !== $filterData['repositoryKey'] ||
						$definition['name'] !== $filterData['name']
					) {
						return false;
					}
					break;
				case 'state':
					if ( !$this->matchState( $model->getState(), $filterData ) ) {
						return false;
					}
					break;
			}
		}

		return true;
	}

	/**
	 * @param array $payload
	 * @param array $filterData
	 * @return bool
	 */
	private function matchContextFilter( array $payload, array $filterData ) {
		// All fields in the filter that exist in context must match
		// If context has fields that are not in the filter, they are ignored, and vice versa
		$matches = false;
		foreach ( array_intersect( array_keys( $payload['context'] ?? [] ), array_keys( $filterData ) ) as $key ) {
			$matches = true;
			if ( $payload['context'][$key] !== $filterData[$key] ) {
				return false;
			}
		}

		return $matches;
	}

	/**
	 * @param string $state
	 * @param array $filterData
	 * @return bool
	 */
	private function matchState( string $state, array $filterData ) {
		switch ( $filterData['type'] ) {
			case 'string':
				$value = mb_strtolower( $state );
				$test = mb_strtolower( $filterData['value'] );
				switch ( $filterData['operator'] ) {
					case 'ct':
						return strpos( $value, $test ) !== false;
					case 'eq':
					default:
						return $value === $test;
				}
			case 'list':
				return in_array( $state, $filterData['value'] );
		}

		return false;
	}
}
