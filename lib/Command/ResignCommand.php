<?php

declare(strict_types=1);

namespace OCA\Olvid\Command;

use OCA\Olvid\Models\JsonGroupDeletionData;
use OCA\Olvid\Models\JsonGroupMemberKickedData;
use OCA\Olvid\Utils\Context\OlvidContext;
use OCA\Olvid\Utils\Context\SignatureType;
use OCP\DB\Exception;
use Psr\Log\LogLevel;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Logger\ConsoleLogger;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

// usage: occ olvid:resign
class ResignCommand extends Command {
	public function __construct(
		private readonly OlvidContext $context,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this
			->setName('olvid:resign')
			->setDescription('Replace all signatures (user details, group blobs, group deletion, group kick) by fresh one.');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		// forward task logs to the console (info and above shown by default, debug with -v)
		$logger = new ConsoleLogger($output, [
			LogLevel::INFO => OutputInterface::VERBOSITY_NORMAL,
			LogLevel::DEBUG => OutputInterface::VERBOSITY_VERBOSE,
		]);

		$failed = false;
		$failed |= !$this->runStep($output, 'User details signatures refresh', fn () => $this->refreshUserDetailsSignature($logger));
		$failed |= !$this->runStep($output, 'Group blob signatures refresh', fn () => $this->refreshGroupBlobSignature($logger));
		$failed |= !$this->runStep($output, 'Group deletion signatures refresh', fn () => $this->refreshGroupDeletionSignature($logger));
		$failed |= !$this->runStep($output, 'Group kick signatures refresh', fn () => $this->refreshGroupKickSignature($logger));

		return $failed ? self::FAILURE : self::SUCCESS;
	}

	private function refreshUserDetailsSignature(ConsoleLogger $logger): void {
		foreach ($this->context->db->user->getAll() as $olvidUser) {
			try {
				$userDetails = $olvidUser->computeJsonUserDetails();
				$olvidUser->setSignedDetails($this->context->signatory->sign($userDetails->jsonSerialize(), SignatureType::TYPE_USER_DETAILS));
				$this->context->db->user->update($olvidUser);
			} catch (Throwable $e) {
				$logger->error('refreshUserDetailsSignature: ' . $e->getMessage(), ['exception' => $e]);
			}
		}
	}

	/**
	 * @throws Exception
	 */
	private function refreshGroupBlobSignature(ConsoleLogger $logger): void {
		foreach ($this->context->db->group->getAll() as $olvidGroup) {
			try {
				$nextcloudGroup = $this->context->nextcloud->groupManager->get($olvidGroup->getGroupId());
				$jsonGroupBlob = $olvidGroup->computeBlob($this->context->nextcloud->groupManager->getNextcloudGroupMemberIds($nextcloudGroup), $this->context);
				$olvidGroup->setSignedGroupBlob($this->context->signatory->sign($jsonGroupBlob->jsonSerialize(), SignatureType::TYPE_GROUP_BLOB));
				$this->context->db->group->update($olvidGroup);
			} catch (Throwable $e) {
				$logger->error('refreshGroupBlobSignature: ' . $e->getMessage(), ['exception' => $e]);
			}
		}
	}

	/**
	 * @throws Exception
	 */
	private function refreshGroupDeletionSignature(ConsoleLogger $logger): void {
		foreach ($this->context->db->groupDeletion->getAll() as $olvidGroupDeletion) {
			try {
				$deletionData = new JsonGroupDeletionData();
				$deletionData->bytesGroupUid = $olvidGroupDeletion->getBytesGroupUid();
				$deletionData->timestamp = $olvidGroupDeletion->getTimestamp();
				$olvidGroupDeletion->setSignedDeletion($this->context->signatory->sign($deletionData->jsonSerialize(), SignatureType::TYPE_GROUP_DELETION));
				$this->context->db->groupDeletion->update($olvidGroupDeletion);
			} catch (Throwable $e) {
				$logger->error('refreshGroupDeletionSignature: ' . $e->getMessage(), ['exception' => $e]);
			}
		}
	}

	/**
	 * @throws Exception
	 */
	private function refreshGroupKickSignature(ConsoleLogger $logger): void {
		foreach ($this->context->db->groupKicked->getAll() as $olvidGroupKick) {
			try {
				$previousKickData = $this->context->signatory->verifyIgnoreTyp($olvidGroupKick->getSignedKick());
				$kickData = new JsonGroupMemberKickedData();
				$kickData->bytesGroupUid = $olvidGroupKick->getBytesGroupUid();
				$kickData->base64Identity = $previousKickData->base64Identity;
				$kickData->timestamp = $olvidGroupKick->getTimestamp();
				$olvidGroupKick->setSignedKick($this->context->signatory->sign($kickData->jsonSerialize(), SignatureType::TYPE_GROUP_KICK));
				$this->context->db->groupKicked->update($olvidGroupKick);
			} catch (Throwable $e) {
				$logger->error('refreshGroupKickSignature: ' . $e->getMessage(), ['exception' => $e]);
			}
		}
	}

	private function runStep(OutputInterface $output, string $name, callable $step): bool {
		$output->writeln(sprintf('<info>%s...</info>', $name));
		try {
			$step();
			$output->writeln(sprintf('<info>%s: done</info>', $name));
			return true;
		} catch (Throwable $throwable) {
			$output->writeln(sprintf('<error>%s: failed: %s</error>', $name, $throwable->getMessage()));
			if ($output->isVerbose()) {
				$output->writeln($throwable->getTraceAsString());
			}

			return false;
		}
	}
}
