<?php

namespace MediaWiki\Extension\Workflows\Data;

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Workflows\Storage\AggregateRoot\Id\WorkflowId;
use MediaWiki\Extension\Workflows\WorkflowFactory;
use MediaWiki\Linker\LinkRenderer;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use MWStake\MediaWiki\Component\DataStore\ISecondaryDataProvider;
use Throwable;

class SecondaryDataProvider implements ISecondaryDataProvider {

	/** @var WorkflowFactory */
	private $workflowFactory;
	/** @var LinkRenderer */
	private $linkRenderer;
	/** @var UserFactory */
	private $userFactory;
	/** @var RequestContext|null */
	private $context;

	/**
	 * @param WorkflowFactory $workflowFactory
	 * @param LinkRenderer $linkRenderer
	 * @param UserFactory $userFactory
	 */
	public function __construct(
		WorkflowFactory $workflowFactory, LinkRenderer $linkRenderer, UserFactory $userFactory
	) {
		$this->workflowFactory = $workflowFactory;
		$this->linkRenderer = $linkRenderer;
		$this->userFactory = $userFactory;
		$this->context = RequestContext::getMain();
	}

	/**
	 * @param \MWStake\MediaWiki\Component\DataStore\Record[] $dataSets
	 * @return \MWStake\MediaWiki\Component\DataStore\Record[]
	 */
	public function extend( $dataSets ) {
		foreach ( $dataSets as &$dataSet ) {
			$title = $dataSet->get( 'page_title_object' );
			if ( $title instanceof Title ) {
				$dataSet->set( Record::PAGE_LINK, $title->getLocalURL() );
			}

			$dataSet->set( Record::INITIATOR, $this->formatInitiator( $dataSet->get( Record::INITIATOR ) ) );

			/** @var WorkflowId $id */
			$id = $dataSet->get( Record::ID );
			try {
				$workflow = $this->workflowFactory->getWorkflowForBot( $id );
			} catch ( Throwable $e ) {
				// If the workflow is not found, we skip it
				continue;
			}

			$dataSet->set( Record::ID, $id->toString() );
			$dataSet->set( Record::ASSIGNEE, $this->formatAssignee( $dataSet->get( Record::ASSIGNEE ) ) );
			$dataSet->set( Record::STATE_LABEL, $this->getStateLabel( $workflow->getCurrentState() ) );

			$startedTs = $dataSet->get( Record::START_TS );
			if ( $startedTs ) {
				$dataSet->set(
					Record::START_FORMATTED,
					$this->context->getLanguage()->userTimeAndDate( $startedTs, $this->context->getUser(), [
						'timecorrection' => true
					] )
				);
			}

			$touchedTs = $dataSet->get( Record::LAST_TS );
			if ( $touchedTs ) {
				$dataSet->set(
					Record::LAST_FORMATTED,
					$this->context->getLanguage()->userTimeAndDate( $touchedTs, $this->context->getUser(), [
						'timecorrection' => true
					] )
				);
			}

			$dataSet->set( Record::HAS_NOTICE, $workflow->getStateMessage() !== '' );
		}

		return $dataSets;
	}

	/**
	 * @param array $assignees
	 * @return array
	 */
	private function formatAssignee( $assignees ) {
		$res = [];
		foreach ( $assignees as $assignee ) {
			$bits = explode( '#', $assignee );
			$username = array_shift( $bits );
			$user = $this->userFactory->newFromName( $username );
			if ( $user instanceof User ) {
				$res[] = $this->linkRenderer->makeLink(
					$user->getUserPage(), $user->getRealName() ?: $user->getName()
				);
			}
		}
		return $res;
	}

	/**
	 * @param int|null $initiatorActorId
	 * @return string
	 */
	private function formatInitiator( $initiatorActorId ): string {
		if ( !$initiatorActorId ) {
			return '';
		}

		$user = $this->userFactory->newFromActorId( (int)$initiatorActorId );
		if ( !$user instanceof User || !$user->isRegistered() ) {
			return '';
		}

		return $user->getName();
	}

	/**
	 * @param string $state
	 * @return string
	 */
	private function getStateLabel( string $state ): string {
		return $this->context->msg( 'workflows-ui-overview-details-state-' . $state )->text();
	}
}
