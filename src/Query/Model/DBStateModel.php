<?php

namespace MediaWiki\Extension\Workflows\Query\Model;

use DateTimeImmutable;
use MediaWiki\Extension\Workflows\Query\WorkflowStateModel;
use MediaWiki\Extension\Workflows\Storage\AggregateRoot\Id\WorkflowId;
use MediaWiki\Extension\Workflows\Storage\Event\Event;
use MediaWiki\Extension\Workflows\Storage\Event\TaskCompleted;
use MediaWiki\Extension\Workflows\Storage\Event\TaskLoopCompleted;
use MediaWiki\Extension\Workflows\Storage\Event\TaskStarted;
use MediaWiki\Extension\Workflows\Storage\Event\WorkflowAborted;
use MediaWiki\Extension\Workflows\Storage\Event\WorkflowEnded;
use MediaWiki\Extension\Workflows\Storage\Event\WorkflowInitialized;
use MediaWiki\Extension\Workflows\Storage\Event\WorkflowStarted;
use MediaWiki\Extension\Workflows\Storage\Event\WorkflowUnAborted;
use MediaWiki\Extension\Workflows\Storage\WorkflowEventClassInflector;
use MediaWiki\Extension\Workflows\Workflow;
use MediaWiki\User\ActorNormalization;
use MediaWiki\User\UserIdentity;
use stdClass;
use Wikimedia\Rdbms\IDatabase;

final class DBStateModel implements WorkflowStateModel {

	/** @var WorkflowEventClassInflector */
	private $inflector;
	/** @var WorkflowId */
	private $workflowId;
	/** @var string */
	private $state;
	/** @var string */
	private $lastEvent;
	/** @var int|null */
	private $initiator;
	/** @var int */
	private $initiatorActor;
	/** @var UserIdentity|null Initiator whose actor ID is not resolved yet */
	private $unresolvedInitiator = null;
	/** @var string */
	private $started;
	/** @var string */
	private $touched;
	/** @var array */
	private $assignees = [];
	/** @var array */
	private $payload;

	/**
	 * @param stdClass $row
	 * @return static
	 */
	public static function newFromRow( $row ) {
		return new static(
			WorkflowId::fromString( $row->wfs_workflow_id ),
			$row->wfs_state,
			$row->wfs_last_event,
			$row->wfs_started,
			(int)$row->wfs_initiator,
			explode( '|', $row->wfs_assignees ),
			$row->wfs_touched,
			$row->wfs_payload,
			(int)$row->wfs_initiator_actor
		);
	}

	/**
	 * @param WorkflowId $workflowId
	 * @param string $state
	 * @param string $lastEvent
	 * @param string $started
	 * @param null $initiator
	 * @param array $assignees
	 * @param string|null $touched
	 * @param string|array|null $payload
	 * @param int $initiatorActor
	 */
	public function __construct(
		WorkflowId $workflowId, $state, $lastEvent, $started,
		$initiator = null, $assignees = [], $touched = null, $payload = [], $initiatorActor = 0
	) {
		$this->inflector = new WorkflowEventClassInflector();

		$this->workflowId = $workflowId;
		$this->state = $state;
		$this->lastEvent = $lastEvent !== null ? $this->inflector->typeToClassName( $lastEvent ) : null;
		$this->initiator = $initiator;
		$this->initiatorActor = $initiatorActor;
		$this->assignees = $assignees;
		$this->started = $started;
		$this->touched = $touched;
		if ( is_string( $payload ) ) {
			$payload = json_decode( $payload, 1 );
		}
		if ( is_array( $payload ) ) {
			$this->payload = $payload;
		}
	}

	/**
	 * @return WorkflowId
	 */
	public function getWorkflowId(): WorkflowId {
		return $this->workflowId;
	}

	/**
	 * @return string
	 */
	public function getState(): string {
		return $this->state;
	}

	/**
	 * @return array
	 */
	public function getPayload(): array {
		return is_array( $this->payload ) ? $this->payload : [];
	}

	/**
	 * @return string
	 */
	public function getTouched(): string {
		return $this->touched;
	}

	public function getAssignees(): array {
		return $this->assignees;
	}

	/**
	 * @return string
	 */
	public function getStarted(): string {
		return $this->started;
	}

	/**
	 * @return int|null
	 */
	public function getInitiator(): ?int {
		return $this->initiator;
	}

	/**
	 * @return int
	 */
	public function getInitiatorActor(): int {
		return $this->initiatorActor;
	}

	/**
	 * Resolve the actor ID of an initiator set by an event, must be called before serializing
	 *
	 * @param ActorNormalization $actorNormalization
	 * @param IDatabase $dbw
	 */
	public function resolveInitiatorActor( ActorNormalization $actorNormalization, IDatabase $dbw ) {
		if ( !$this->unresolvedInitiator ) {
			return;
		}
		$this->initiatorActor = $this->unresolvedInitiator->isRegistered() ?
			$actorNormalization->acquireActorId( $this->unresolvedInitiator, $dbw ) : 0;
		$this->unresolvedInitiator = null;
	}

	/**
	 * @inheritDoc
	 */
	public function serialize(): array {
		return [
			'wfs_workflow_id' => $this->workflowId->toString(),
			'wfs_state' => $this->state,
			'wfs_last_event' => $this->inflector->classNameToType( $this->lastEvent ),
			'wfs_initiator' => $this->initiator ?? null,
			'wfs_initiator_actor' => $this->initiatorActor,
			'wfs_assignees' => implode( '|', $this->assignees ),
			'wfs_started' => $this->started,
			'wfs_touched' => $this->touched,
			'wfs_payload' => json_encode( $this->payload ),
		];
	}

	/**
	 * @param Event $event
	 */
	public function handleEvent( Event $event ) {
		$this->lastEvent = get_class( $event );
		if ( $event instanceof WorkflowInitialized ) {
			$this->payload['definition'] = $event->getDefinitionSource();
			if ( $event->getTimeOfRecording() instanceof DateTimeImmutable ) {
				$this->started = $event->getTimeOfRecording()->format( 'YmdHis' );
			}
		}
		if ( $event instanceof WorkflowStarted ) {
			$this->state = Workflow::STATE_RUNNING;
			$this->initiator = $event->getActor()->getId();
			$this->unresolvedInitiator = $event->getActor();
			$context = $event->getContextData();
			$this->payload['context'] = $context;
		}
		if ( $event instanceof TaskStarted || $event instanceof TaskLoopCompleted ) {
			// Automatic activities (e.g. a non-interactive step in a loop) record these events
			// with no assignees. Only overwrite when there actually are some, so the assignees
			// of the last user interactive activity survive - they are kept even after the
			// workflow finishes, see below, so the user dashboard can still show who a
			// finished workflow was assigned to.
			if ( $event->getAssignees() ) {
				$this->assignees = $event->getAssignees();
			}
		}
		if ( $event instanceof WorkflowAborted ) {
			// TODO: this is not very nice, as may lead to invalid filter results, look into it
			// not resetting assignees here, as they will could be used again if un-aborted
			$this->state = Workflow::STATE_ABORTED;
		}
		if ( $event instanceof WorkflowUnAborted ) {
			$this->state = Workflow::STATE_RUNNING;
		}
		if ( $event instanceof WorkflowEnded ) {
			$this->state = Workflow::STATE_FINISHED;
		}
		if ( $event instanceof TaskCompleted ) {
			// Assignees are intentionally not reset here (or on WorkflowEnded above), so the
			// user dashboard can still show who a task, or the workflow as a whole, was last
			// assigned to once it is finished.
			$this->payload[$event->getElementId()] = $event->getData();
		}

		if ( $event->getTimeOfRecording() instanceof DateTimeImmutable ) {
			$this->touched = $event->getTimeOfRecording()->format( 'YmdHis' );
		}
	}
}
